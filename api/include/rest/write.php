<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Request handling shared by every change made through the API: the body,
 * the writable fields and update masks (AIP-133, 134, 203), etags as update
 * guards (AIP-154), retry keys (AIP-155) and the permission checks.
 */

/**
 * Largest request body accepted, in bytes.
 */
const REST_API_WRITE_MAX_BODY = 1048576;

/**
 * Decode a request body: a JSON object, or nothing.
 *
 * @param string $raw          Body.
 * @param string $content_type Content-Type header.
 *
 * @return array<string,mixed>
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_parse_body(string $raw, string $content_type) : array {
	if (strlen($raw) > REST_API_WRITE_MAX_BODY) {
		throw new Rest_Api_Error(413, 'BODY_TOO_LARGE', 'The request body is larger than ' . REST_API_WRITE_MAX_BODY . ' bytes');
	}

	if (trim($raw) === '') {
		return [];
	}

	if (!preg_match('#^application/([a-z.+-]+\+)?json\b#i', trim($content_type))) {
		throw new Rest_Api_Error(415, 'UNSUPPORTED_MEDIA_TYPE', 'Send the request body as JSON with Content-Type: application/json');
	}

	$body = json_decode($raw, true, 16);

	if (!is_array($body) || array_is_list($body) && $body !== []) {
		throw new Rest_Api_Error(400, 'INVALID_BODY', 'The request body must be a JSON object', [], [], 'body');
	}

	return $body;
}

/**
 * Convert one value to the type of a writable field.
 *
 * @param mixed             $value Value from the body.
 * @param RestApiWriteField $field Writable field definition.
 * @param string            $name  JSON name, for errors.
 *
 * @return int|float|bool|string
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_cast(mixed $value, array $field, string $name) : int|float|bool|string {
	$type  = $field['type'];
	$error = function (string $what) use ($name): Rest_Api_Error {
		return new Rest_Api_Error(400, 'INVALID_VALUE', $name . ' must be ' . $what, ['field' => $name], [], $name);
	};

	switch ($type) {
		case 'int':
			if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d{1,18}$/', $value))) {
				throw $error('an integer');
			}

			$out = (int) $value;

			break;
		case 'float':
			if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
				throw $error('a number');
			}

			$out = (float) $value;

			break;
		case 'bool':
			if (!is_bool($value)) {
				throw $error('true or false');
			}

			$out = $value;

			break;
		default:
			if (!is_string($value)) {
				throw $error('a string');
			}

			$max = $field['max'] ?? 255;

			if (mb_strlen($value) > $max) {
				throw new Rest_Api_Error(400, 'VALUE_TOO_LONG', $name . ' may be at most ' . $max . ' characters', ['field' => $name, 'max' => $max], [], $name);
			}

			if (!empty($field['pattern']) && $value !== '' && !preg_match($field['pattern'], $value)) {
				throw $error('in the documented format');
			}

			$out = $value;
	}

	if (isset($field['enum']) && !in_array($out, $field['enum'], true)) {
		throw new Rest_Api_Error(400, 'INVALID_VALUE', $name . ' must be one of: ' . implode(', ', array_map('strval', $field['enum'])), ['field' => $name], [], $name);
	}

	if (isset($field['min']) && is_numeric($out) && $out < $field['min'] || isset($field['max_value']) && is_numeric($out) && $out > $field['max_value']) {
		throw new Rest_Api_Error(400, 'VALUE_OUT_OF_RANGE', $name . ' is out of range', ['field' => $name], [], $name);
	}

	return $out;
}

/**
 * Parse an AIP-134 update mask: field paths in either spelling, or *. The
 * * mask names a write-only field (an SNMP credential) only when the body
 * sends it: a client cannot read such a field back to resend it, so * must
 * not reset it.
 *
 * @param mixed                           $mask     Raw updateMask parameter.
 * @param array<string,RestApiWriteField> $writable Writable fields by protobuf name.
 * @param array<string,mixed>             $body     Request body.
 *
 * @return array<string>|null Protobuf names, or null for no mask.
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_mask(mixed $mask, array $writable, array $body = []) : ?array {
	if ($mask === null || $mask === '') {
		return null;
	}

	if (!is_string($mask)) {
		throw new Rest_Api_Error(400, 'INVALID_UPDATE_MASK', 'updateMask must be a comma separated list of fields', [], [], 'update_mask');
	}

	$out = [];

	foreach (array_filter(array_map('trim', explode(',', $mask)), 'rest_api_is_nonempty_string') as $path) {
		if ($path === '*') {
			$sent = [];

			foreach (array_keys($body) as $name) {
				$sent[] = rest_api_field_key((string) $name, $writable);
			}

			return array_keys(array_filter($writable, function (array $field, string $key) use ($sent): bool {
				return empty($field['input_only']) || in_array($key, $sent, true);
			}, ARRAY_FILTER_USE_BOTH));
		}

		$key = rest_api_field_key($path, $writable);

		if ($key === null) {
			throw new Rest_Api_Error(400, 'INVALID_UPDATE_MASK', 'updateMask names "' . substr($path, 0, 64) . '", which cannot be changed. Changeable fields: ' . implode(', ', rest_api_json_names(array_keys($writable))), ['field' => substr($path, 0, 64), 'changeable' => implode(', ', rest_api_json_names(array_keys($writable)))], [], 'update_mask');
		}

		$out[] = $key;
	}

	return array_values(array_unique($out));
}

/**
 * The values to write from a Create or Update body. Output only members
 * that the resource has (name, id, etag, computed fields) are ignored, as
 * AIP-203 requires, so a client can send back what it read. With an update
 * mask, a masked field missing from the body is reset to its default.
 *
 * @param array<string,mixed>             $body     Request body.
 * @param array<string,RestApiWriteField> $writable Writable fields by protobuf name.
 * @param array<string>                   $readable Every field of the resource, by protobuf name.
 * @param bool                            $create   Create (required fields apply) or Update.
 * @param array<string>|null              $mask     Fields to update, null for every field in the body.
 *
 * @return array<string,int|float|bool|string> By protobuf name.
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_values(array $body, array $writable, array $readable, bool $create, ?array $mask = null) : array {
	$given = [];

	foreach ($body as $name => $value) {
		$name = (string) $name;
		$key  = rest_api_field_key($name, $writable);

		if ($key !== null) {
			$given[$key] = $value;
		} elseif (!in_array($name, ['name', 'etag'], true) && rest_api_field_key($name, array_flip($readable)) === null) {
			throw new Rest_Api_Error(400, 'UNKNOWN_FIELD', 'Unknown field "' . substr($name, 0, 64) . '". Changeable fields: ' . implode(', ', rest_api_json_names(array_keys($writable))), ['field' => substr($name, 0, 64), 'changeable' => implode(', ', rest_api_json_names(array_keys($writable)))], [], substr($name, 0, 64));
		}
	}

	$wanted = $mask ?? array_keys($given);
	$out    = [];

	foreach ($wanted as $key) {
		$field = $writable[$key];
		$json  = rest_api_json_name($key);

		if (!array_key_exists($key, $given) || $given[$key] === null) {
			if (!empty($field['required']) && ($create || $mask !== null)) {
				throw new Rest_Api_Error(400, 'REQUIRED_FIELD', $json . ' is required', ['field' => $json], [], $json);
			}

			if ($mask !== null || array_key_exists($key, $given)) {
				$out[$key] = rest_api_write_reset($field, $json);
			}

			continue;
		}

		$out[$key] = rest_api_write_cast($given[$key], $field, $json);

		if (!empty($field['required']) && is_string($out[$key]) && trim($out[$key]) === '') {
			throw new Rest_Api_Error(400, 'REQUIRED_FIELD', $json . ' may not be blank', ['field' => $json], [], $json);
		}
	}

	if ($create) {
		foreach ($writable as $key => $field) {
			if (!empty($field['required']) && !array_key_exists($key, $out)) {
				throw new Rest_Api_Error(400, 'REQUIRED_FIELD', rest_api_json_name($key) . ' is required', ['field' => rest_api_json_name($key)], [], rest_api_json_name($key));
			}
		}
	}

	return $out;
}

/**
 * The value a field is reset to on Update: its declared default, which
 * must pass the field's own checks, as a value sent by the client would.
 * A field without a default (an SNMP version, where 0 turns SNMP off) is
 * never reset to the empty value of its type; it must be sent with a value.
 *
 * @param RestApiWriteField $field Writable field definition.
 * @param string            $name  JSON name, for errors.
 *
 * @return int|float|bool|string
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_reset(array $field, string $name) : int|float|bool|string {
	$refused = new Rest_Api_Error(400, 'INVALID_VALUE', $name . ' has no default it can be reset to; send a value', ['field' => $name], [], $name);

	if (!array_key_exists('default', $field)) {
		throw $refused;
	}

	try {
		return rest_api_write_cast($field['default'], $field, $name);
	} catch (Rest_Api_Error $e) {
		throw $refused;
	}
}

/**
 * Read back an object the caller has just created, for the Create answer.
 * The read keeps the caller's read filter. When that filter hides the new
 * object (a site with no devices yet, for a user without full device
 * access) the create has still succeeded, so the answer is built only from
 * the new id and the values the caller sent: never a write-only value,
 * never a field the caller may not read, and nothing joined from another
 * object.
 *
 * @param RestApiResource                 $res      Resource.
 * @param int                             $user_id  Caller.
 * @param int|string                      $id       Id of the new object.
 * @param array<string,mixed>             $values   Values written, by protobuf name.
 * @param array<string,RestApiWriteField> $writable Writable fields by protobuf name.
 *
 * @return array<string,mixed>
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_read_created(array $res, int $user_id, int|string $id, array $values, array $writable) : array {
	try {
		$data = rest_api_run_query($res, $user_id, [], [['id', 'eq', [$id]]], true)['data'];

		return is_array($data) ? $data : [];
	} catch (Rest_Api_Error $e) {
		if ($e->status !== 404) {
			throw $e;
		}
	}

	$readable = rest_api_resource_fields($res, $user_id);
	$row      = ['id' => is_numeric($id) ? (int) $id : $id];

	foreach ($values as $key => $value) {
		if (isset($readable[$key]) && empty($writable[$key]['input_only'])) {
			$row[$key] = $value;
		}
	}

	return rest_api_add_name($row, $res);
}

/**
 * The etag of a resource (AIP-154): a hash of everything it shows, so any
 * change to the object gives a new value.
 *
 * Fields that change without an edit, such as a key's use count, are
 * left out, or a guard read before a request would be stale after it.
 *
 * @param array<string,mixed> $resource Resource as returned by a Get.
 * @param array<string>       $ignore   Fields left out of the hash.
 *
 * @return string
 */
function rest_api_etag(array $resource, array $ignore = []) : string {
	unset($resource['etag']);

	foreach ($ignore as $field) {
		unset($resource[$field]);
	}

	ksort($resource);

	return substr(hash('sha256', (string) json_encode($resource)), 0, 32);
}

/**
 * The edit guard (AIP-154 etag) of a changeable object: what it shows, and
 * the settings the API can change but does not show, such as SNMP
 * credentials and timeouts, so a change to any of them gives a new etag.
 * Those settings enter only through a keyed HMAC, so the
 * etag cannot be used to guess them.
 *
 * @param RestApiWrite        $write Write definition.
 * @param int|string          $id    Object id.
 * @param array<string,mixed> $data  Object as returned by a Get.
 *
 * @return string
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_etag(array $write, int|string $id, array $data) : string {
	if (isset($write['guard_sql'])) {
		$settings = rest_api_row(db_fetch_row_prepared($write['guard_sql'], [$id]));

		$data['@settings'] = hash_hmac('sha256', (string) json_encode($settings), rest_api_write_guard_key());
	}

	return rest_api_etag($data, $write['etag_ignore'] ?? []);
}

/**
 * Key of the settings digest in edit guards.
 *
 * @return string Raw key bytes.
 */
function rest_api_write_guard_key() : string {
	return rest_api_secret('edit guards');
}

/**
 * True when an etag sent by the client matches the current one. Quotes,
 * a weak prefix and a list of values (If-Match) are accepted; * matches.
 *
 * @param string $given   Value sent.
 * @param string $current Current etag.
 *
 * @return bool
 */
function rest_api_etag_matches(string $given, string $current) : bool {
	foreach (explode(',', $given) as $value) {
		$value = trim($value);

		if ($value === '*') {
			return true;
		}

		if (trim((string) preg_replace('#^W/#', '', $value), '"') === $current) {
			return true;
		}
	}

	return false;
}

/**
 * Apply the update guards of a change: the If-Match header (HTTP, answered
 * with 412) and the etag member of the body (AIP-154, answered with 409).
 *
 * @param string              $if_match If-Match header, '' when absent.
 * @param array<string,mixed> $body     Request body.
 * @param string              $current  Current etag of the resource.
 * @param string              $name     Resource name, for the error.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_etag_check(string $if_match, array $body, string $current, string $name) : void {
	if ($if_match !== '' && !rest_api_etag_matches($if_match, $current)) {
		throw new Rest_Api_Error(412, 'ETAG_MISMATCH', $name . ' has changed since it was read; read it again and repeat the change', ['name' => $name, 'etag' => $current]);
	}

	if (isset($body['etag']) && (!is_string($body['etag']) || !rest_api_etag_matches($body['etag'], $current))) {
		throw new Rest_Api_Error(409, 'ETAG_MISMATCH', $name . ' has changed since it was read; read it again and repeat the change', ['name' => $name, 'etag' => $current], [], 'etag');
	}
}

/**
 * Take the write lock of an object, so that reading it, checking its
 * update guards and changing it happen as one step: a second change waits
 * here, then reads what the first one wrote and fails its guard. The lock
 * is a row keyed by the object name, so it holds across web servers and
 * database clusters; an expiry frees it if its holder dies.
 *
 * @param string $name Resource name, such as devices/12.
 * @param float  $wait Seconds to wait for another change to finish.
 * @param int    $ttl  Seconds after which a held lock is considered abandoned.
 *
 * @return string Token that releases the lock.
 *
 * @throws Rest_Api_Error When the object stays locked for $wait seconds.
 */
function rest_api_write_lock(string $name, float $wait = 5.0, int $ttl = 120) : string {
	$token    = bin2hex(random_bytes(16));
	$deadline = microtime(true) + $wait;

	while (true) {
		db_execute_prepared('DELETE FROM rest_api_locks
			WHERE name = ?
			AND expires < NOW()',
			[$name]);

		db_execute_prepared('INSERT IGNORE INTO rest_api_locks
			(name, token, expires)
			VALUES (?, ?, NOW() + INTERVAL ? SECOND)',
			[$name, $token, $ttl]);

		if (db_affected_rows() > 0) {
			return $token;
		}

		if (microtime(true) >= $deadline) {
			throw new Rest_Api_Error(409, 'CONCURRENT_UPDATE', $name . ' is being changed by another request; retry', ['name' => $name], ['Retry-After' => '1']);
		}

		usleep(50000);
	}
}

/**
 * Release a write lock taken by rest_api_write_lock(); a lock taken over by
 * another request after it expired is left alone.
 *
 * @param string $name  Resource name.
 * @param string $token Token rest_api_write_lock() returned.
 *
 * @return void
 */
function rest_api_write_unlock(string $name, string $token) : void {
	db_execute_prepared('DELETE FROM rest_api_locks
		WHERE name = ?
		AND token = ?',
		[$name, $token]);
}

/**
 * Issue a key within the user's limit. Keys of one user are issued one at a
 * time, so requests made at the same moment cannot pass the limit together.
 *
 * @param int                                           $user_id   Owner.
 * @param int                                           $replacing Key the new one replaces, 0 for none.
 * @param callable():(array{id:int,token:string}|false) $issue     Issues the key.
 *
 * @return array{id:int,token:string}|false|null Null when the limit is reached.
 *
 * @throws Rest_Api_Error When other requests keep the user's keys locked.
 */
function rest_api_key_issue(int $user_id, int $replacing, callable $issue) : array|false|null {
	$name = 'keyLimits/' . $user_id;
	$lock = rest_api_write_lock($name);

	try {
		return rest_api_key_limit_reached($user_id, $replacing) ? null : $issue();
	} finally {
		rest_api_write_unlock($name, $lock);
	}
}

/**
 * Renew a key: issue a replacement with the same name, scopes and CIDRs, and
 * let the old key keep working until the grace period ends. An expired key
 * is not revived, and the replacement counts towards the key limit.
 *
 * @param int $key_id Key to renew.
 * @param int $by     Acting user.
 *
 * @return array{id:int,token:string}|false
 */
function rest_api_key_rotate(int $key_id, int $by) : array|false {
	$old = rest_api_row(db_fetch_row_prepared('SELECT user_id
		FROM rest_api_keys
		WHERE id = ?',
		[$key_id]));

	if (!cacti_sizeof($old)) {
		return false;
	}

	try {
		return rest_api_key_issue(rest_api_int($old['user_id']), $key_id, function () use ($key_id, $by) : array|false {
			return rest_api_key_replace($key_id, $by);
		}) ?? false;
	} catch (Rest_Api_Error $e) {
		return false;
	}
}

/**
 * Issue the replacement of a key; the caller holds the lock of its owner.
 *
 * @param int $key_id Key to renew.
 * @param int $by     Acting user.
 *
 * @return array{id:int,token:string}|false
 */
function rest_api_key_replace(int $key_id, int $by) : array|false {
	$old = rest_api_row(db_fetch_row_prepared('SELECT *
		FROM rest_api_keys
		WHERE id = ?
		AND revoked = ""
		AND (expires IS NULL OR expires > NOW())',
		[$key_id]));

	if (!cacti_sizeof($old) || !empty($old['rotated_to'])) {
		return false;
	}

	$days = rest_api_setting_int('rest_api_key_default_days', 1, 3650);
	$new  = rest_api_key_create((int) $old['user_id'], (string) $old['name'], $days, (string) $old['scopes'], (string) $old['allowed_cidrs'], $by, $key_id);

	if ($new === false) {
		return false;
	}

	$grace = rest_api_setting_int('rest_api_key_grace_days', 0, 90);

	if ($grace > 0) {
		db_execute_prepared('UPDATE rest_api_keys
			SET rotated_to = ?, grace_until = LEAST(COALESCE(expires, DATE_ADD(NOW(), INTERVAL ? DAY)), DATE_ADD(NOW(), INTERVAL ? DAY))
			WHERE id = ?',
			[$new['id'], $grace, $grace, $key_id]);
	} else {
		db_execute_prepared('UPDATE rest_api_keys
			SET rotated_to = ?, revoked = "on", revoked_at = NOW(), revoked_by = ?, revoked_reason = ?
			WHERE id = ?',
			[$new['id'], $by, 'renewed', $key_id]);
	}

	rest_api_audit('key.renew', (int) $old['user_id'], $key_id, $by, ['new_key_id' => $new['id']]);

	return $new;
}

/**
 * The retry key of a request (AIP-155): the Idempotency-Key header, or the
 * requestId parameter in the query or a custom method's body. '' when the
 * client sent none. A request that sends it in more than one place must
 * send the same key in each, so a key is never silently ignored.
 *
 * @param string $header    Idempotency-Key header.
 * @param mixed  ...$params requestId parameters, null where absent.
 *
 * @return string
 *
 * @throws Rest_Api_Error
 */
function rest_api_request_id(string $header, mixed ...$params) : string {
	$ids = [];

	foreach (array_merge([$header], $params) as $value) {
		$value = is_string($value) ? trim($value) : '';

		if ($value !== '') {
			$ids[$value] = true;
		}
	}

	if (count($ids) > 1) {
		throw new Rest_Api_Error(400, 'REQUEST_ID_MISMATCH', 'The request sends different retry keys (Idempotency-Key header and requestId); send one key, or the same key in each place', [], [], 'request_id');
	}

	$id = (string) array_key_first($ids);

	if ($id !== '' && !preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $id)) {
		throw new Rest_Api_Error(400, 'INVALID_REQUEST_ID', 'A retry key (Idempotency-Key header or requestId) is 8 to 128 letters, digits, dots, colons, dashes or underscores; a UUID is ideal', [], [], 'request_id');
	}

	return $id;
}

/**
 * Take the retry key out of the body of a custom method. Generated clients
 * send the whole request message as the body (body: "*"), so its
 * request_id arrives there rather than in the query.
 *
 * @param array<string,mixed> $body Request body; the retry key is removed.
 *
 * @return array<mixed> The retry keys found, in either spelling; empty when the body has none.
 */
function rest_api_request_id_from_body(array &$body) : array {
	$ids = [];

	foreach (['request_id', 'requestId'] as $member) {
		if (array_key_exists($member, $body)) {
			$ids[] = $body[$member];

			unset($body[$member]);
		}
	}

	return $ids;
}

/**
 * Record that the request has changed something, or is about to: a Create
 * is marked just before its handler runs, since a Cacti function may write
 * rows and then exit. From then on its answer is kept for retries whatever
 * it is, so a retry never repeats the change; a Create that fails before
 * writing anything then needs a new retry key.
 *
 * @param bool $committed False when the handler finds that nothing was changed after all.
 *
 * @return void
 */
function rest_api_request_committed(bool $committed = true) : void {
	$state = &rest_api_request_state();

	// changes a batch made before this one stay made
	$state['committed'] = $committed || $state['changed'];
}

/**
 * What a retry must repeat exactly to be answered from the stored result.
 *
 * @param string              $method HTTP method.
 * @param string              $path   API path.
 * @param array<string,mixed> $params Query parameters.
 * @param array<string,mixed> $body   Decoded body.
 *
 * @return string
 */
function rest_api_request_fingerprint(string $method, string $path, array $params, array $body) : string {
	unset($params['request_id'], $params['pretty']);
	ksort($params);

	return hash('sha256', $method . "\n" . $path . "\n" . json_encode($params) . "\n" . json_encode($body));
}

/**
 * Start a request with a retry key. Returns the stored response of an
 * earlier, finished attempt, or null when this attempt should run.
 *
 * @param int    $key_id      API key.
 * @param string $request_id  Retry key.
 * @param string $fingerprint Request fingerprint.
 *
 * @return array{status:int,body:string}|null
 *
 * @throws Rest_Api_Error
 */
function rest_api_request_begin(int $key_id, string $request_id, string $fingerprint) : ?array {
	$row = rest_api_row(db_fetch_row_prepared('SELECT fingerprint, status, response
		FROM rest_api_requests
		WHERE key_id = ?
		AND request_id = ?',
		[$key_id, $request_id]));

	if ($row === []) {
		db_execute_prepared('INSERT IGNORE INTO rest_api_requests
			(key_id, request_id, fingerprint, status, created)
			VALUES (?, ?, ?, 0, NOW())',
			[$key_id, $request_id, $fingerprint]);

		if (db_affected_rows() > 0) {
			return null;
		}

		// another attempt with the same key won the insert
		throw new Rest_Api_Error(409, 'REQUEST_IN_PROGRESS', 'A request with this retry key is still running; retry later', [], ['Retry-After' => '2']);
	}

	if ($row['fingerprint'] !== $fingerprint) {
		throw new Rest_Api_Error(409, 'REQUEST_ID_REUSED', 'This retry key was used for a different request; use a new key for a new request', [], [], 'request_id');
	}

	if ((int) $row['status'] === 0) {
		throw new Rest_Api_Error(409, 'REQUEST_IN_PROGRESS', 'A request with this retry key is still running; retry later', [], ['Retry-After' => '2']);
	}

	return ['status' => (int) $row['status'], 'body' => (string) $row['response']];
}

/**
 * Record the response of a request with a retry key. Server errors and
 * throttling are forgotten so that a retry runs again, unless the request
 * had already made its change: then a retry must get this answer, not
 * make the change a second time.
 *
 * @param int    $key_id     API key.
 * @param string $request_id Retry key.
 * @param int    $status     HTTP status.
 * @param string $body       Response body.
 * @param bool   $committed  The request changed something.
 *
 * @return void
 */
function rest_api_request_finish(int $key_id, string $request_id, int $status, string $body, bool $committed = false) : void {
	if (!$committed && ($status >= 500 || $status === 429 || $status === 409 && (str_contains($body, 'REQUEST_IN_PROGRESS') || str_contains($body, 'CONCURRENT_UPDATE')))) {
		db_execute_prepared('DELETE FROM rest_api_requests
			WHERE key_id = ?
			AND request_id = ?
			AND status = 0',
			[$key_id, $request_id]);

		return;
	}

	db_execute_prepared('UPDATE rest_api_requests
		SET status = ?, response = ?
		WHERE key_id = ?
		AND request_id = ?',
		[$status, $body, $key_id, $request_id]);
}

/**
 * The id of the object a stored Create answered with, '' when it has none.
 *
 * @param string $body Stored response body.
 *
 * @return int|string
 */
function rest_api_request_replay_id(string $body) : int|string {
	$data = json_decode($body, true);
	$id   = is_array($data) ? ($data['id'] ?? '') : '';

	return is_int($id) || is_string($id) ? $id : '';
}

/**
 * A stored answer cut down to the members the caller may read now, plus
 * the resource name and, when asked, the etag. A body that is not an
 * object is kept.
 *
 * @param string        $body   Stored response body, with JSON names.
 * @param array<string> $fields Fields the caller may read, by protobuf name.
 * @param bool          $etag   Keep the etag.
 *
 * @return string
 */
function rest_api_request_replay_filter(string $body, array $fields, bool $etag = true) : string {
	$data = json_decode($body, true);

	if (!is_array($data) || $data === []) {
		return $body;
	}

	$allowed = array_flip(array_merge($etag ? ['name', 'etag'] : ['name'], rest_api_json_names($fields)));

	return rest_api_response_body(array_intersect_key($data, $allowed), false);
}

/**
 * Finish a retry key its request left in progress, from the shutdown
 * handler: a fatal error, the memory limit or a Cacti function that exits
 * ends the request before rest_api_send() records its answer, and every
 * retry would get REQUEST_IN_PROGRESS until the daily purge. A request
 * that changed nothing is released so a retry runs again; one that did is
 * answered with an error that a retry repeats, so the change is not made
 * twice.
 *
 * @return void
 */
function rest_api_request_abandoned() : void {
	$state = rest_api_request_state();

	if ($state['request_id'] === '') {
		return;
	}

	$status = rest_api_str(db_fetch_cell_prepared('SELECT status
		FROM rest_api_requests
		WHERE key_id = ?
		AND request_id = ?',
		[$state['key_id'], $state['request_id']]));

	// no row: the answer was forgotten for a retry; another status: it was recorded
	if ($status !== '0') {
		return;
	}

	$e = new Rest_Api_Error(500, 'INTERNAL_ERROR', $state['committed'] ? 'The request failed once it had started its change, which may have been made; read the object before changing it again' : 'The request failed. See the Cacti log for details.');

	rest_api_request_finish($state['key_id'], $state['request_id'], 500, rest_api_response_body(rest_api_error_body($e)), $state['committed']);
}

/**
 * The body of a successful Create. Members the create handler returns as
 * extra, such as a new key's secret, are shown in this response only: with
 * a retry key, the answer kept for retries is stored here without them, so
 * a secret never reaches rest_api_requests and a retry returns the
 * object without it.
 *
 * @param array<string,mixed> $data  The created object, as a Get returns it.
 * @param array<string,mixed> $extra Members shown once.
 *
 * @return array<string,mixed>
 */
function rest_api_request_created(array $data, array $extra) : array {
	$state = &rest_api_request_state();

	if ($extra !== [] && $state['request_id'] !== '') {
		rest_api_request_finish($state['key_id'], $state['request_id'], 200, rest_api_response_body($data));

		// already stored: rest_api_send() must not store the body again with the extra members
		$state['request_id'] = '';
	}

	return $data + $extra;
}

/**
 * Check that the caller may make a change: writes are enabled, the account
 * holds REST API Edit and the Cacti permission for the object.
 *
 * @param RestApiWrite $write   Write definition of the resource.
 * @param int          $user_id Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_allowed(array $write, int $user_id) : void {
	// it would be saved in this collector's own database, where the main server never sees it
	$offline = rest_api_change_blocked('revoke');

	if ($offline !== '') {
		throw new Rest_Api_Error(503, 'COLLECTOR_OFFLINE', $offline);
	}

	if (rest_api_setting('rest_api_writes_enabled') != 'on') {
		throw new Rest_Api_Error(403, 'API_WRITES_DISABLED', 'Changes through the API are disabled by the administrator');
	}

	if (!rest_api_user_has_realm($user_id, ['rest_api_edit.php'])) {
		throw new Rest_Api_Error(403, 'API_EDIT_REALM_MISSING', 'Your account needs the REST API Edit permission to make changes', ['realm' => 'REST API Edit']);
	}

	$realms = $write['realm'] ?? [];

	if (cacti_sizeof($realms) && !rest_api_user_has_realm($user_id, $realms)) {
		throw new Rest_Api_Error(403, 'EDIT_PERMISSION_MISSING', 'Your account does not have the Cacti permission to change these objects', ['realm' => implode(',', $realms)]);
	}
}

/**
 * Only advertise methods the same caller could dispatch. Row permissions
 * still depend on the specific object selected at request time.
 *
 * @param RestApiWrite $write   Resource write definition.
 * @param int          $user_id Caller.
 *
 * @return bool
 */
function rest_api_can_describe_writes(array $write, int $user_id) : bool {
	try {
		rest_api_write_allowed($write, $user_id);
	} catch (Rest_Api_Error $error) {
		return false;
	}

	return true;
}
