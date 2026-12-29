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

if (!defined('REST_API_API_VERSION')) {
	define('REST_API_API_VERSION', 'v1');
	define('REST_API_PLUGIN_CONTRACT', 1);

	// Permissions in $user_auth_realms: hold keys, administer the API, make changes.
	define('REST_API_REALM_USER', 30);
	define('REST_API_REALM_ADMIN', 31);
	define('REST_API_REALM_EDIT', 32);

	define('REST_API_KEY_REGEX', '/^cacti_([a-f0-9]{8})_([A-Za-z0-9_-]{43})$/');

	// Upper bound for the page size settings, and for skip and page token offsets.
	define('REST_API_PAGE_SIZE_CEILING', 10000);
	define('REST_API_OFFSET_CEILING', 1000000000);

	// ErrorInfo.domain of every error (AIP-193).
	define('REST_API_ERROR_DOMAIN', 'restapi.cacti.net');

	// Bounds on an AIP-160 filter string, so one request cannot build huge SQL.
	define('REST_API_FILTER_MAX_LENGTH', 2048);
	define('REST_API_FILTER_MAX_TERMS', 50);
	define('REST_API_FILTER_MAX_DEPTH', 8);

	/* Any public field name or SQL expression matching this is refused. It
	 * is a backstop to the per-resource allowlists, not a replacement. */
	define('REST_API_DENY_PATTERN', '/(pass(word|phrase|wd)?|secret|communit|priv_|_priv|token|cookie|salt|credential|api_?key|dbuser|dbpass|dbhost|dbssl|engine_id|snmp_context|snmp_username|auth_proto|[a-z]+_username)/i');
}

/**
 * Default values of the REST API settings, used when a numeric setting is
 * blank.
 *
 * @return array<string,string>
 */
function rest_api_defaults() : array {
	return [
		'rest_api_require_https'       => 'on',
		'rest_api_key_default_days'    => '90',
		'rest_api_key_max_days'        => '365',
		'rest_api_key_max_per_user'    => '5',
		'rest_api_key_grace_days'      => '7',
		'rest_api_key_reminder_days'   => '14',
		'rest_api_page_size_default'   => '50',
		'rest_api_page_size_max'       => '500',
		'rest_api_rate_user_rpm'       => '600',
		'rest_api_rate_user_burst'     => '120',
		'rest_api_rate_system_rpm'     => '6000',
		'rest_api_rate_system_burst'   => '1000',
		'rest_api_auth_fail_limit'     => '20',
		'rest_api_usage_retention'     => '14',
		'rest_api_plugin_auto_approve' => '',
		'rest_api_builtin_plugins'     => 'on',
		'rest_api_public_path'         => '',
		'rest_api_cors_origins'        => '',
		'rest_api_writes_enabled'      => 'on',
	];
}

/**
 * True for a non-empty string; used as an array_filter() callback for
 * split path segments and comma lists.
 *
 * @param string $value Value to test.
 *
 * @return bool
 */
function rest_api_is_nonempty_string(string $value) : bool {
	return $value !== '';
}

/**
 * Read a REST API setting, falling back to the default for blank numeric
 * values. Checkbox settings are returned verbatim because '' means off.
 *
 * @param string $name Setting name.
 *
 * @return string
 */
function rest_api_setting(string $name) : string {
	$defaults = rest_api_defaults();
	$value    = read_config_option($name);

	if (($value === '' || $value === null || $value === false) && isset($defaults[$name]) && is_numeric($defaults[$name])) {
		return $defaults[$name];
	}

	return rest_api_str($value);
}

/**
 * Integer setting clamped to a sane range.
 *
 * @param string $name Setting name.
 * @param int    $min  Lower bound.
 * @param int    $max  Upper bound.
 *
 * @return int
 */
function rest_api_setting_int(string $name, int $min, int $max) : int {
	$value = (int) rest_api_setting($name);

	return max($min, min($max, $value));
}

/**
 * Row limits for collection requests: the rows returned when a request does
 * not set page_size, and the most a client may ask for.
 *
 * @return array{default:int,max:int}
 */
function rest_api_page_size_limits() : array {
	$max = rest_api_setting_int('rest_api_page_size_max', 1, REST_API_PAGE_SIZE_CEILING);

	return [
		'default' => min($max, rest_api_setting_int('rest_api_page_size_default', 1, REST_API_PAGE_SIZE_CEILING)),
		'max'     => $max,
	];
}

/**
 * A whole number within bounds, as sent in a query string or form.
 *
 * @param mixed $value Raw value.
 * @param int   $min   Lower bound.
 * @param int   $max   Upper bound.
 *
 * @return int|null The number, or null when it is not a whole number within bounds.
 */
function rest_api_bounded_int(mixed $value, int $min, int $max) : ?int {
	if (!is_scalar($value) || !ctype_digit((string) $value) || strlen(ltrim((string) $value, '0')) > strlen((string) $max)) {
		return null;
	}

	$value = (int) $value;

	return $value >= $min && $value <= $max ? $value : null;
}

/**
 * Save the default and maximum page size from the Limits tab.
 *
 * @param mixed $default Rows returned when a request sets no page size.
 * @param mixed $max     Largest page size a client may request.
 *
 * @return bool False, and nothing saved, when a value is out of range or the default exceeds the maximum.
 */
function rest_api_page_size_save(mixed $default, mixed $max) : bool {
	$default = rest_api_bounded_int($default, 1, REST_API_PAGE_SIZE_CEILING);
	$max     = rest_api_bounded_int($max, 1, REST_API_PAGE_SIZE_CEILING);

	if ($default === null || $max === null || $default > $max) {
		return false;
	}

	set_config_option('rest_api_page_size_default', (string) $default);
	set_config_option('rest_api_page_size_max', (string) $max);

	return true;
}

/**
 * A key for one purpose, derived from this installation's secret key, so a
 * value made for one purpose is never valid for another.
 *
 * @param string $purpose What the key is for.
 *
 * @return string Raw key, 32 bytes.
 *
 * @throws RuntimeException When the installation's secret key is corrupt.
 */
function rest_api_secret(string $purpose) : string {
	return hash_hmac('sha256', 'Cacti REST API ' . $purpose, cacti_secret_key(), true);
}

/**
 * Resolve a realm file name (core or plugin) to its realm id.
 *
 * @param string $file Realm file name, e.g. host.php or upses.php.
 *
 * @return int|null
 */
function rest_api_realm_id(string $file) : ?int {
	global $user_auth_realm_filenames;

	static $cache = [
		'rest_api.php'       => REST_API_REALM_USER,
		'rest_api_admin.php' => REST_API_REALM_ADMIN,
		'rest_api_edit.php'  => REST_API_REALM_EDIT,
	];

	if (array_key_exists($file, $cache)) {
		return $cache[$file];
	}

	if (isset($user_auth_realm_filenames[$file])) {
		return $cache[$file] = (int) $user_auth_realm_filenames[$file];
	}

	$id = db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE FIND_IN_SET(?, REPLACE(file, " ", "")) > 0
		LIMIT 1',
		[$file]);

	return $cache[$file] = ($id === false || $id === null || $id === '' ? null : rest_api_int($id) + 100);
}

/**
 * True when the user holds at least one of the listed realms.
 *
 * @param int                  $user_id User id.
 * @param array<string>|string $files   Realm file name(s), any-of.
 *
 * @return bool
 */
function rest_api_user_has_realm(int $user_id, array|string $files) : bool {
	static $cache = [];

	foreach ((array) $files as $file) {
		$key = $user_id . ':' . $file;

		if (!isset($cache[$key])) {
			$realm_id    = rest_api_realm_id($file);
			$cache[$key] = ($realm_id !== null && is_realm_allowed($realm_id, $user_id));
		}

		if ($cache[$key]) {
			return true;
		}
	}

	return false;
}

/**
 * The user may hold API keys and call the API.
 *
 * @param int $user_id User id.
 *
 * @return bool
 */
function rest_api_user_can_use_api(int $user_id) : bool {
	return rest_api_user_has_realm($user_id, 'rest_api.php');
}

/**
 * The user may administer the API (all keys, usage, limits, approvals).
 *
 * @param int $user_id User id.
 *
 * @return bool
 */
function rest_api_user_is_admin(int $user_id) : bool {
	return rest_api_user_has_realm($user_id, 'rest_api_admin.php');
}

/**
 * Generate a new key. The token is only ever returned to the caller once.
 *
 * @return array{prefix:string,secret:string,token:string}
 */
function rest_api_key_generate() : array {
	$prefix = bin2hex(random_bytes(4));
	$secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

	return [
		'prefix' => $prefix,
		'secret' => $secret,
		'token'  => 'cacti_' . $prefix . '_' . $secret,
	];
}

/**
 * Split a presented token into prefix and secret.
 *
 * @param string $token Token from the Authorization header.
 *
 * @return array{0:string,1:string}|false
 */
function rest_api_key_parse(string $token) : array|false {
	if (!preg_match(REST_API_KEY_REGEX, $token, $matches)) {
		return false;
	}

	return [$matches[1], $matches[2]];
}

/**
 * HMAC-SHA256 of the secret, keyed from this installation's secret key.
 *
 * @param string $secret Key secret.
 *
 * @return string Lower case hex digest.
 */
function rest_api_key_hash(string $secret) : string {
	return hash_hmac('sha256', $secret, rest_api_secret('keys'));
}

/**
 * The scopes picked in the create form. Choosing nothing is refused rather
 * than read as every scope.
 *
 * @param mixed                $requested Posted scopes.
 * @param array<string,string> $choices   Scopes the user may pick, with their labels.
 *
 * @return string|false Comma separated scopes, or false when none is valid.
 */
function rest_api_requested_scopes(mixed $requested, array $choices) : string|false {
	$requested = array_map('rest_api_str', is_array($requested) ? $requested : []);

	return rest_api_scopes_normalize(in_array('*', $requested, true) ? ['*'] : array_values(array_intersect($requested, array_map('strval', array_keys($choices)))));
}

/**
 * Normalise a scope list. '*' means every resource the user may see. An empty
 * list or an entry that is no scope name is refused, not read as '*'.
 *
 * @param array<string>|string $scopes Scope names.
 *
 * @return string|false Comma separated list stored on the key.
 */
function rest_api_scopes_normalize(array|string $scopes) : string|false {
	if (is_string($scopes)) {
		$scopes = explode(',', $scopes);
	}

	$clean = [];

	foreach ($scopes as $scope) {
		$scope = trim((string) $scope);

		if ($scope === '*') {
			return '*';
		}

		if (!preg_match('/^(plugin:)?[a-z0-9][a-zA-Z0-9_-]{0,63}$/', $scope)) {
			return false;
		}

		$clean[$scope] = $scope;
	}

	return count($clean) ? implode(',', $clean) : false;
}

/**
 * True when a key's scope list grants a resource. A collection whose items
 * are parts of another object (a tree's items, a data source's items) is
 * granted with its parent's scope.
 *
 * @param string $scopes Stored scope list.
 * @param string $scope  Resource scope, e.g. devices or plugin:apcupsd.
 *
 * @return bool
 */
function rest_api_scope_allows(string $scopes, string $scope) : bool {
	if ($scopes === '' || $scopes === '*') {
		return true;
	}

	// keys created before collection ids became camelCase hold data-sources
	$granted = array_map(function (string $item): string {
		return (string) preg_replace_callback('/-(.)/', function (array $m): string {
			return strtoupper($m[1]);
		}, $item);
	}, explode(',', $scopes));

	$parents = ['treeItems' => 'trees', 'dataSourceItems' => 'dataSources'];

	return in_array($scope, $granted, true) || (isset($parents[$scope]) && in_array($parents[$scope], $granted, true));
}

/**
 * Validate a newline or comma separated CIDR allowlist.
 *
 * @param string $cidrs Raw input.
 *
 * @return string|false Normalised list, or false when an entry is invalid.
 */
function rest_api_cidrs_normalize(string $cidrs) : string|false {
	$out = [];

	foreach (preg_split('/[\s,]+/', trim($cidrs)) ?: [] as $cidr) {
		if ($cidr === '') {
			continue;
		}

		if (strpos($cidr, '/') === false) {
			$cidr .= (strpos($cidr, ':') !== false ? '/128' : '/32');
		}

		[$net, $bits] = explode('/', $cidr, 2);

		$packed = @inet_pton($net);

		if ($packed === false || !ctype_digit($bits) || (int) $bits > strlen($packed) * 8) {
			return false;
		}

		$out[] = $net . '/' . (int) $bits;
	}

	return implode(',', $out);
}

/**
 * True when the IP matches one of the CIDRs, or the list is empty.
 *
 * @param string $ip    Client address.
 * @param string $cidrs Normalised comma separated list.
 *
 * @return bool
 */
function rest_api_ip_allowed(string $ip, string $cidrs) : bool {
	if (trim($cidrs) === '') {
		return true;
	}

	$addr = @inet_pton($ip);

	if ($addr === false) {
		return false;
	}

	foreach (explode(',', $cidrs) as $cidr) {
		[$net, $bits] = array_pad(explode('/', trim($cidr), 2), 2, '');

		$net = @inet_pton($net);

		if ($net === false || strlen($net) !== strlen($addr)) {
			continue;
		}

		$bits  = (int) $bits;
		$bytes = intdiv($bits, 8);
		$rem   = $bits % 8;

		if ($bytes > 0 && substr($addr, 0, $bytes) !== substr($net, 0, $bytes)) {
			continue;
		}

		if ($rem > 0) {
			$mask = (0xff << (8 - $rem)) & 0xff;

			if ((ord($addr[$bytes]) & $mask) !== (ord($net[$bytes]) & $mask)) {
				continue;
			}
		}

		return true;
	}

	return false;
}

/**
 * True when every network of a list lies inside one of the networks of
 * another, so a key limited to the first list is never usable from more
 * places than one limited to the second. An empty outer list allows any
 * network.
 *
 * @param string $cidrs Normalised comma separated list to check; empty means any network.
 * @param string $outer Normalised comma separated list it must stay within.
 *
 * @return bool
 */
function rest_api_cidrs_within(string $cidrs, string $outer) : bool {
	if (trim($outer) === '') {
		return true;
	}

	if (trim($cidrs) === '') {
		return false;
	}

	foreach (explode(',', $cidrs) as $cidr) {
		[$net, $bits] = array_pad(explode('/', trim($cidr), 2), 2, '');

		$inside = false;

		foreach (explode(',', $outer) as $range) {
			$range_bits = (int) array_pad(explode('/', trim($range), 2), 2, '')[1];

			// a network at least as narrow whose address falls in the range lies wholly inside it
			if ((int) $bits >= $range_bits && rest_api_ip_allowed($net, $range)) {
				$inside = true;

				break;
			}
		}

		if (!$inside) {
			return false;
		}
	}

	return true;
}

/**
 * Create and store a new key for a user.
 *
 * @param int    $user_id      Owner.
 * @param string $name         Label.
 * @param int    $days         Lifetime in days.
 * @param string $scopes       Normalised scopes.
 * @param string $cidrs        Normalised CIDR allowlist.
 * @param int    $created_by   Acting user.
 * @param int    $rotated_from Previous key id when renewing.
 * @param string $expires_max  Latest expiry (Y-m-d H:i:s), '' for none.
 *
 * @return array{id:int,token:string}|false
 */
function rest_api_key_create(int $user_id, string $name, int $days, string $scopes, string $cidrs, int $created_by, int $rotated_from = 0, string $expires_max = '') : array|false {
	$max_days = rest_api_setting_int('rest_api_key_max_days', 1, 3650);
	$days     = max(1, min($max_days, $days));
	$key      = null;

	for ($attempt = 0; $attempt < 5; $attempt++) {
		$candidate = rest_api_key_generate();

		$exists = db_fetch_cell_prepared('SELECT id
			FROM rest_api_keys
			WHERE prefix = ?',
			[$candidate['prefix']]);

		if (empty($exists)) {
			$key = $candidate;

			break;
		}
	}

	if ($key === null) {
		return false;
	}

	$name = trim(mb_substr($name, 0, 64));

	if ($name === '') {
		$name = __('API Key');
	}

	$expires = 'DATE_ADD(NOW(), INTERVAL ? DAY)';
	$params  = [$user_id, $name, $key['prefix'], rest_api_key_hash($key['secret']), $scopes, $cidrs, $created_by, $days];

	if ($expires_max !== '') {
		$expires  = 'LEAST(' . $expires . ', CAST(? AS DATETIME))';
		$params[] = $expires_max;
	}

	$params[] = $rotated_from;

	db_execute_prepared('INSERT INTO rest_api_keys
		(user_id, name, prefix, secret_hash, scopes, allowed_cidrs, created, created_by, expires, rotated_from)
		VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ' . $expires . ', ?)',
		$params);

	$id = rest_api_int(db_fetch_insert_id());

	if ($id <= 0) {
		return false;
	}

	rest_api_audit('key.create', $user_id, $id, $created_by);

	return ['id' => $id, 'token' => $key['token']];
}

/**
 * Whether a user may hold no further key. A renewed key in its grace period
 * is not counted while its replacement works, since that one is. A limit of
 * 0 allows no keys at all.
 *
 * @param int $user_id   User.
 * @param int $replacing Key the new one replaces, 0 for none.
 *
 * @return bool
 */
function rest_api_key_limit_reached(int $user_id, int $replacing = 0) : bool {
	$active = rest_api_int(db_fetch_cell_prepared('SELECT COUNT(*)
		FROM rest_api_keys AS k
		LEFT JOIN rest_api_keys AS r
		ON r.id = k.rotated_to
		AND r.revoked = ""
		AND (COALESCE(r.grace_until, r.expires) IS NULL OR COALESCE(r.grace_until, r.expires) > NOW())
		WHERE k.user_id = ?
		AND k.id <> ?
		AND k.revoked = ""
		AND r.id IS NULL
		AND (COALESCE(k.grace_until, k.expires) IS NULL OR COALESCE(k.grace_until, k.expires) > NOW())',
		[$user_id, $replacing]));

	return $active >= rest_api_setting_int('rest_api_key_max_per_user', 0, 1000);
}

/**
 * Revoke a key immediately.
 *
 * @param int    $key_id Key id.
 * @param int    $by     Acting user.
 * @param string $reason Free text reason.
 *
 * @return bool
 */
function rest_api_key_revoke(int $key_id, int $by, string $reason = '') : bool {
	$owner = db_fetch_cell_prepared('SELECT user_id
		FROM rest_api_keys
		WHERE id = ?
		AND revoked = ""',
		[$key_id]);

	if (empty($owner)) {
		return false;
	}

	db_execute_prepared('UPDATE rest_api_keys
		SET revoked = "on", revoked_at = NOW(), revoked_by = ?, revoked_reason = ?
		WHERE id = ?',
		[$by, mb_substr($reason, 0, 255), $key_id]);

	rest_api_audit('key.revoke', rest_api_int($owner), $key_id, $by, ['reason' => $reason]);

	return true;
}

/**
 * The current time as strtotime() reads the database's clock.
 *
 * Expiry times are written with NOW().  PHP and the database can be set to
 * different time zones, and time() would then be hours off.
 *
 * @return int
 */
function rest_api_db_time() : int {
	static $offset = null;

	if ($offset === null) {
		$now    = rest_api_str(db_fetch_cell('SELECT NOW()'));
		$offset = preg_match('/^\d{4}-/', $now) ? (int) strtotime($now) - time() : 0;
	}

	return time() + $offset;
}

/**
 * Lifecycle status of a key row.
 *
 * @param RestApiRow $key Key row.
 * @param int|null   $now Unix time, for tests.
 *
 * @return string active|expiring|grace|expired|revoked
 */
function rest_api_key_status(array $key, ?int $now = null) : string {
	if (!empty($key['revoked'])) {
		return 'revoked';
	}

	$now = $now ?? (empty($key['grace_until']) && empty($key['expires']) ? time() : rest_api_db_time());

	if (!empty($key['grace_until'])) {
		return strtotime((string) $key['grace_until']) > $now ? 'grace' : 'expired';
	}

	if (!empty($key['expires']) && strtotime((string) $key['expires']) <= $now) {
		return 'expired';
	}

	$reminder = rest_api_setting_int('rest_api_key_reminder_days', 0, 365);

	if (!empty($key['expires']) && strtotime((string) $key['expires']) <= $now + $reminder * 86400) {
		return 'expiring';
	}

	return 'active';
}

/**
 * Status of a plugin_config row as text, after Cacti's plugins.php.
 *
 * @return array<int,string>
 */
function rest_api_plugin_status_names() : array {
	return [
		-5 => 'directory_missing',
		-4 => 'no_info_file',
		-3 => 'invalid_directory',
		-2 => 'naming_errors',
		-1 => 'not_compatible',
		0  => 'not_installed',
		1  => 'active',
		2  => 'configuration_issues',
		3  => 'awaiting_upgrade',
		4  => 'disabled',
		7  => 'disabled_by_error',
		8  => 'archived',
	];
}

/**
 * Name of the file a new key is downloaded as: cacti-api-key-<name>.env.
 *
 * @param string $name Key name.
 *
 * @return string
 */
function rest_api_key_filename(string $name) : string {
	$slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

	return 'cacti-api-key' . ($slug === '' ? '' : '-' . substr($slug, 0, 40)) . '.env';
}

/**
 * Contents of the file a new key is downloaded as, in .env form for
 * scripts and tools that read environment files.
 *
 * @param string $name  Key name.
 * @param string $token The key.
 * @param string $base  API base URL.
 *
 * @return string
 */
function rest_api_key_file(string $name, string $token, string $base) : string {
	$name = (string) preg_replace('/[\r\n]+/', ' ', $name);

	return '# Cacti REST API key "' . $name . '", created ' . date('Y-m-d H:i T') . "\n" .
		"# Cacti shows a key only once. Keep this file in a password manager or a secrets\n" .
		"# store, never in version control. If it is lost, renew or revoke the key under\n" .
		"# API > My API Keys.\n" .
		'CACTI_API_URL=' . $base . "\n" .
		'CACTI_API_KEY=' . $token . "\n";
}

/**
 * ACL of the keys collection: a caller only ever sees its own keys.
 *
 * @param int $user_id Caller.
 *
 * @return string SQL condition.
 */
function rest_api_acl_own_keys(int $user_id) : string {
	return 'k.user_id = ' . $user_id;
}

/**
 * ACL of the operations collection: REST API administrators see every
 * operation, others only their own.
 *
 * @param int $user_id Caller.
 *
 * @return string SQL condition.
 */
function rest_api_acl_own_operations(int $user_id) : string {
	return rest_api_user_has_realm($user_id, ['rest_api_admin.php']) ? '1 = 1' : 'o.user_id = ' . $user_id;
}

/**
 * Translated label for a key status.
 *
 * @param string $status Status from rest_api_key_status().
 *
 * @return string
 */
function rest_api_key_status_label(string $status) : string {
	return match ($status) {
		'active'   => __('Active'),
		'expiring' => __('Expiring Soon'),
		'grace'    => __('Renewed (Grace Period)'),
		'expired'  => __('Expired'),
		'revoked'  => __('Revoked'),
		default    => $status,
	};
}

/**
 * Whether a lock came from failed sign-ins and Cacti's Auto Unlock time for it has passed.
 *
 * Cacti lifts such a lock only at the next sign-in, which an account used only through the API never makes.
 * Nothing is written here: the account stays locked for sign-in until Cacti or an administrator unlocks it.
 *
 * Cacti does not record who locked an account. Failed sign-ins lock it when their count reaches Lock Accounts,
 * and sign-ins to a locked account are not counted, so the count stays equal to that setting. An administrator's
 * lock normally leaves the count below it. Any count but the exact one is treated as an administrator's lock.
 *
 * @param RestApiRow $user The failed_attempts and lastfail columns of the locked account.
 *
 * @return bool
 */
function rest_api_lock_expired(array $user) : bool {
	$limit   = (int) read_config_option('secpass_lockfailed');
	$minutes = min((int) read_config_option('secpass_unlocktime'), 1440);
	$failed  = (int) $user['lastfail'];

	return $limit > 0 && $minutes > 0 && $failed > 0
		&& (int) $user['failed_attempts'] === $limit
		&& time() - $failed > $minutes * 60;
}

/**
 * Authenticate a bearer token.
 *
 * @param string $token Presented token.
 * @param string $ip    Client address.
 *
 * @return array{key:RestApiRow,user:RestApiRow}|string Key and user rows, or a failure code.
 */
function rest_api_key_authenticate(string $token, string $ip) : array|string {
	$parts = rest_api_key_parse($token);

	if ($parts === false) {
		return 'malformed';
	}

	[$prefix, $secret] = $parts;

	$key = rest_api_row(db_fetch_row_prepared('SELECT *
		FROM rest_api_keys
		WHERE prefix = ?',
		[$prefix]));

	// hash even when the prefix is unknown so timing does not reveal it
	$calc = rest_api_key_hash($secret);

	if (!cacti_sizeof($key) || !hash_equals((string) $key['secret_hash'], $calc)) {
		return 'invalid';
	}

	$status = rest_api_key_status($key);

	if ($status === 'revoked' || $status === 'expired') {
		return $status;
	}

	if (!rest_api_ip_allowed($ip, (string) $key['allowed_cidrs'])) {
		return 'cidr';
	}

	$user = rest_api_row(db_fetch_row_prepared('SELECT id, username, full_name, email_address, enabled, locked, failed_attempts, lastfail
		FROM user_auth
		WHERE id = ?',
		[$key['user_id']]));

	// sign-in refuses a locked account too, until the unlock time of a lock from failed logins has passed
	if (!cacti_sizeof($user) || $user['enabled'] != 'on' || ($user['locked'] == 'on' && !rest_api_lock_expired($user))) {
		return 'user_disabled';
	}

	$blocked = db_fetch_cell_prepared('SELECT blocked
		FROM rest_api_user_limits
		WHERE user_id = ?',
		[$user['id']]);

	if ($blocked == 'on') {
		return 'blocked';
	}

	if (!rest_api_user_can_use_api((int) $user['id'])) {
		return 'no_realm';
	}

	return ['key' => $key, 'user' => $user];
}

/**
 * Record key usage, throttled to one write per key every 10 seconds.
 *
 * @param RestApiRow $key  Key row.
 * @param string     $ip   Client address.
 * @param string     $path Request path.
 *
 * @return void
 */
function rest_api_key_touch(array $key, string $ip, string $path) : void {
	if (!empty($key['last_used']) && strtotime((string) $key['last_used']) > rest_api_db_time() - 10 && $key['last_ip'] === $ip) {
		db_execute_prepared('UPDATE rest_api_keys
			SET use_count = use_count + 1
			WHERE id = ?',
			[$key['id']]);

		return;
	}

	db_execute_prepared('UPDATE rest_api_keys
		SET last_used = NOW(), last_ip = ?, last_path = ?, use_count = use_count + 1
		WHERE id = ?',
		[$ip, mb_substr($path, 0, 255), $key['id']]);
}

/**
 * Write a key lifecycle event to the Cacti log.
 *
 * @param string              $event   Event name.
 * @param int                 $user_id Key owner.
 * @param int                 $key_id  Key id.
 * @param int                 $by      Acting user.
 * @param array<string,mixed> $extra   Extra context.
 *
 * @return void
 */
function rest_api_audit(string $event, int $user_id, int $key_id, int $by, array $extra = []) : void {
	$parts = [
		'event=' . $event,
		'key_id=' . $key_id,
		'owner=' . $user_id,
		'by=' . $by,
	];

	foreach ($extra as $name => $value) {
		$parts[] = $name . '=' . str_replace(["\r", "\n"], ' ', rest_api_str($value));
	}

	cacti_log(implode(' ', $parts), false, 'RESTAPI');
}

/**
 * True when the current request arrived over TLS, honouring trusted proxy
 * headers the same way Cacti does.
 *
 * @return bool
 */
function rest_api_request_is_https() : bool {
	return cacti_is_https();
}

/**
 * Remember the public path prefix of the current API request, so links in
 * responses use the same short URL the client called (for example /cacti/api
 * when the web server rewrites it to api/public/index.php).
 *
 * @param string $path_info PATH_INFO of the request (/v1/...).
 *
 * @return void
 */
function rest_api_detect_request_base(string $path_info) : void {
	$uri  = rawurldecode((string) parse_url(rest_api_str($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
	$len  = strlen($path_info);

	if ($len === 0 || strlen($uri) < $len || substr($uri, -$len) !== $path_info) {
		return;
	}

	$prefix = rtrim(substr($uri, 0, -$len), '/');

	// '' is an API served from the root of its own host name
	if ($prefix === '' || rest_api_is_valid_path($prefix)) {
		rest_api_request_base($prefix);
	}
}

/**
 * Get or set the detected request prefix.
 *
 * @param string|null $prefix Prefix to store, null to read.
 *
 * @return string|null
 */
function rest_api_request_base(?string $prefix = null) : ?string {
	static $base = null;

	if ($prefix !== null) {
		$base = $prefix;
	}

	return $base;
}

/**
 * A URL path made of safe characters only, starting with /.
 *
 * @param string $path Path.
 *
 * @return bool
 */
function rest_api_is_valid_path(string $path) : bool {
	return (bool) preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $path) && strpos($path, '..') === false;
}

/**
 * Public API path without the version: the prefix of the current API
 * request, else the Short API Path setting, else the path of the entry point.
 *
 * @return string
 */
function rest_api_public_path() : string {
	global $config;

	$detected = rest_api_request_base();

	if ($detected !== null) {
		return $detected;
	}

	$setting = trim(rest_api_str(read_config_option('rest_api_public_path')));

	if ($setting === '/') {
		return '';
	}

	$setting = rtrim($setting, '/');

	if ($setting !== '' && rest_api_is_valid_path($setting)) {
		return $setting;
	}

	return rtrim($config['url_path'], '/') . '/api/public/index.php';
}

/**
 * Base URL of the API (ending in /v1) for links and the OpenAPI servers list.
 *
 * @return string
 */
function rest_api_base_url() : string {
	return rest_api_public_path() . '/' . REST_API_API_VERSION;
}

/**
 * Remove expired data, finish grace periods and send expiry reminders. Runs
 * from poller_bottom at most once an hour.
 *
 * @param bool $force Ignore the hourly guard.
 *
 * @return void
 */
function rest_api_maintenance(bool $force = false) : void {
	$last = rest_api_int(read_config_option('rest_api_last_maintenance', true));

	if (!$force && $last > time() - 3600) {
		return;
	}

	set_config_option('rest_api_last_maintenance', time());

	$retention = rest_api_setting_int('rest_api_usage_retention', 1, 365);

	db_execute_prepared('DELETE FROM rest_api_usage
		WHERE ts_minute < DATE_SUB(NOW(), INTERVAL ? DAY)',
		[$retention]);

	db_execute('DELETE FROM rest_api_buckets
		WHERE updated < UNIX_TIMESTAMP() - 86400');

	db_execute('UPDATE rest_api_keys
		SET revoked = "on", revoked_at = NOW(), revoked_reason = "renewed, grace period ended"
		WHERE revoked = ""
		AND grace_until IS NOT NULL
		AND grace_until < NOW()');

	// keep revoked and expired keys for 90 days for the audit trail
	db_execute('DELETE FROM rest_api_keys
		WHERE (revoked = "on" AND revoked_at < DATE_SUB(NOW(), INTERVAL 90 DAY))
		OR (expires IS NOT NULL AND expires < DATE_SUB(NOW(), INTERVAL 90 DAY))');

	// retry keys answer repeats for a day; finished operations stay a week
	db_execute('DELETE FROM rest_api_requests
		WHERE created < DATE_SUB(NOW(), INTERVAL 1 DAY)');

	db_execute("DELETE FROM rest_api_operations
		WHERE state IN ('succeeded', 'failed', 'cancelled')
		AND ended < DATE_SUB(NOW(), INTERVAL 7 DAY)");

	// write locks left by a request that died
	db_execute('DELETE FROM rest_api_locks
		WHERE expires < NOW()');

	rest_api_send_reminders();
}

/**
 * Email key owners once when a key enters the reminder window.
 *
 * @return void
 */
function rest_api_send_reminders() : void {
	$days = rest_api_setting_int('rest_api_key_reminder_days', 0, 365);

	if ($days <= 0 || !function_exists('send_mail')) {
		return;
	}

	$keys = rest_api_rows(db_fetch_assoc_prepared('SELECT k.id, k.name, k.prefix, k.expires, ua.email_address
		FROM rest_api_keys AS k
		INNER JOIN user_auth AS ua
		ON ua.id = k.user_id
		WHERE k.revoked = ""
		AND k.reminded = 0
		AND k.rotated_to = 0
		AND k.expires IS NOT NULL
		AND k.expires BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL ? DAY)
		AND ua.email_address != ""',
		[$days]));

	foreach ($keys as $key) {
		$subject = __('Cacti API key "%s" expires on %s', $key['name'], $key['expires']);
		$body    = __('Your Cacti API key "%s" (cacti_%s_...) expires on %s. Open your Cacti profile, API Keys tab, and choose Renew to issue a replacement.', $key['name'], $key['prefix'], $key['expires']);

		send_mail($key['email_address'], '', $subject, $body);

		db_execute_prepared('UPDATE rest_api_keys
			SET reminded = 1
			WHERE id = ?',
			[$key['id']]);
	}
}

/**
 * Rows of a db_fetch_assoc*() result. Cacti returns false when the query
 * fails, which is treated as no rows.
 *
 * @param mixed $result Return value of db_fetch_assoc() or db_fetch_assoc_prepared().
 *
 * @return array<int,RestApiRow>
 */
function rest_api_rows(mixed $result) : array {
	/** @var array<int,RestApiRow> */
	return is_array($result) ? $result : [];
}

/**
 * Row of a db_fetch_row*() result. Cacti returns false when the query
 * fails, which is treated as no row.
 *
 * @param mixed $result Return value of db_fetch_row() or db_fetch_row_prepared().
 *
 * @return RestApiRow
 */
function rest_api_row(mixed $result) : array {
	/** @var RestApiRow */
	return is_array($result) ? $result : [];
}

/**
 * A loosely typed value (database column, request variable, definition
 * entry) as an integer, the way an (int) cast converts a scalar or an array.
 *
 * @param mixed $value Value.
 *
 * @return int 0 for an object or resource.
 */
function rest_api_int(mixed $value) : int {
	if (is_array($value)) {
		return $value === [] ? 0 : 1;
	}

	return is_scalar($value) || $value === null ? (int) $value : 0;
}

/**
 * A loosely typed value as a float, the way a (float) cast converts a scalar.
 *
 * @param mixed $value Value.
 *
 * @return float 0.0 for an array, object or resource.
 */
function rest_api_float(mixed $value) : float {
	return is_scalar($value) || $value === null ? (float) $value : 0.0;
}

/**
 * A loosely typed value as a string, the way a (string) cast converts a scalar.
 *
 * @param mixed $value Value.
 *
 * @return string '' for an array, object or resource.
 */
function rest_api_str(mixed $value) : string {
	return is_scalar($value) || $value === null ? (string) $value : '';
}

/**
 * A list from a loosely typed definition entry (realm, field names) with
 * each value as a string, see rest_api_str(). A scalar becomes a one item list.
 *
 * @param mixed $value Array or scalar.
 *
 * @return array<string>
 */
function rest_api_str_list(mixed $value) : array {
	return array_map('rest_api_str', (array) $value);
}

/**
 * Why the web pages may not make a change to the API's keys and settings
 * now. A remote data collector that lost its connection would write to its
 * own database: the main server would never know the new key, and a revoked
 * key would keep working there.
 *
 * @param string $action create, renew, or another change.
 *
 * @return string Message for the user, '' when the change may be made.
 */
function rest_api_change_blocked(string $action) : string {
	global $config;

	if (rest_api_int($config['poller_id'] ?? 1) > 1 && ($config['connection'] ?? 'online') !== 'online') {
		return __('This data collector cannot reach the main Cacti server. Make the change there, or try again once it is connected.');
	}

	if (($action === 'create' || $action === 'renew') && rest_api_str(read_config_option('api_enabled')) !== 'on') {
		return __('The REST API is switched off, so no keys can be created.');
	}

	return '';
}
