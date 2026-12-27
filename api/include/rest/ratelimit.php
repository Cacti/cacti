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
 * Token bucket rate limiting at two levels: per user and system wide. A
 * third bucket per client IP limits failed authentication attempts. Buckets
 * live in the database so every web server shares them, and each take is a
 * single atomic UPDATE.
 */

/**
 * Pure token bucket step, shared by the SQL implementation and the tests.
 *
 * @param float $tokens   Tokens at $updated.
 * @param float $updated  Time of the last update (seconds).
 * @param float $now      Current time (seconds).
 * @param float $rate     Refill rate (tokens per second).
 * @param float $capacity Bucket size (burst).
 * @param float $cost     Tokens this request needs.
 *
 * @return array{0:bool,1:float} Allowed, tokens left afterwards.
 */
function rest_api_bucket_step(float $tokens, float $updated, float $now, float $rate, float $capacity, float $cost) : array {
	$available = min($capacity, $tokens + max(0.0, $now - $updated) * $rate);

	if ($available >= $cost) {
		return [true, $available - $cost];
	}

	return [false, $available];
}

/**
 * Take tokens from a bucket atomically.
 *
 * @param string $scope    Bucket name: system, user:<id>, authfail:<ip>.
 * @param float  $rate     Refill rate per second.
 * @param float  $capacity Burst size.
 * @param float  $cost     Tokens to take.
 *
 * @return array{allowed:bool,remaining:int,reset:int,limit:int}
 */
function rest_api_bucket_take(string $scope, float $rate, float $capacity, float $cost) : array {
	$now = microtime(true);

	db_execute_prepared('INSERT IGNORE INTO rest_api_buckets
		(scope, tokens, updated)
		VALUES (?, ?, ?)',
		[$scope, $capacity, $now]);

	// tokens is assigned before updated, so it sees the old timestamp
	db_execute_prepared('UPDATE rest_api_buckets
		SET tokens = LEAST(?, tokens + GREATEST(0, ? - updated) * ?) - ?, updated = ?
		WHERE scope = ?
		AND LEAST(?, tokens + GREATEST(0, ? - updated) * ?) >= ?',
		[$capacity, $now, $rate, $cost, $now, $scope, $capacity, $now, $rate, $cost]);

	$allowed = db_affected_rows() > 0;

	$tokens = rest_api_float(db_fetch_cell_prepared('SELECT LEAST(?, tokens + GREATEST(0, ? - updated) * ?)
		FROM rest_api_buckets
		WHERE scope = ?',
		[$capacity, $now, $rate, $scope]));

	$needed = $allowed ? ($capacity - $tokens) : ($cost - $tokens);

	return [
		'allowed'   => $allowed,
		'remaining' => max(0, (int) floor($tokens)),
		'reset'     => $rate > 0 ? max(0, (int) ceil($needed / $rate)) : 60,
		'limit'     => (int) $capacity,
	];
}

/**
 * Current level of a bucket without taking anything.
 *
 * @param string $scope    Bucket name.
 * @param float  $rate     Refill rate per second.
 * @param float  $capacity Burst size.
 *
 * @return float
 */
function rest_api_bucket_level(string $scope, float $rate, float $capacity) : float {
	$level = db_fetch_cell_prepared('SELECT LEAST(?, tokens + GREATEST(0, ? - updated) * ?)
		FROM rest_api_buckets
		WHERE scope = ?',
		[$capacity, microtime(true), $rate, $scope]);

	return ($level === false || $level === null || $level === '') ? $capacity : rest_api_float($level);
}

/**
 * Effective per user limits: an administrator override or the defaults.
 *
 * @param int $user_id User id.
 *
 * @return array{rpm:int,burst:int,override:bool}
 */
function rest_api_user_limits(int $user_id) : array {
	$row = rest_api_row(db_fetch_row_prepared('SELECT rpm, burst
		FROM rest_api_user_limits
		WHERE user_id = ?',
		[$user_id]));

	$rpm   = rest_api_setting_int('rest_api_rate_user_rpm', 1, 1000000);
	$burst = rest_api_setting_int('rest_api_rate_user_burst', 1, 1000000);

	if (cacti_sizeof($row) && (int) $row['rpm'] > 0) {
		return ['rpm' => (int) $row['rpm'], 'burst' => max(1, (int) $row['burst'] ?: (int) $row['rpm']), 'override' => true];
	}

	return ['rpm' => $rpm, 'burst' => $burst, 'override' => false];
}

/**
 * System wide limits.
 *
 * @return array{rpm:int,burst:int}
 */
function rest_api_system_limits() : array {
	return [
		'rpm'   => rest_api_setting_int('rest_api_rate_system_rpm', 1, 10000000),
		'burst' => rest_api_setting_int('rest_api_rate_system_burst', 1, 10000000),
	];
}

/**
 * Apply the user and then the system limit. A user hitting their own limit
 * does not drain the shared system bucket.
 *
 * @param int   $user_id User id.
 * @param float $cost    Request cost.
 *
 * @return array{allowed:bool,level:string,headers:array<string,string>}
 */
function rest_api_rate_check(int $user_id, float $cost) : array {
	$user   = rest_api_user_limits($user_id);
	$result = rest_api_bucket_take('user:' . $user_id, $user['rpm'] / 60, $user['burst'], $cost);

	$headers = [
		'RateLimit-Policy'    => $user['burst'] . ';w=60;rpm=' . $user['rpm'],
		'RateLimit-Limit'     => (string) $result['limit'],
		'RateLimit-Remaining' => (string) $result['remaining'],
		'RateLimit-Reset'     => (string) $result['reset'],
	];

	if (!$result['allowed']) {
		$headers['Retry-After'] = (string) max(1, $result['reset']);

		return ['allowed' => false, 'level' => 'user', 'headers' => $headers];
	}

	$system = rest_api_system_limits();
	$sys    = rest_api_bucket_take('system', $system['rpm'] / 60, $system['burst'], $cost);

	if (!$sys['allowed']) {
		// the request is not served, so the caller gets its cost back
		$result = rest_api_bucket_take('user:' . $user_id, $user['rpm'] / 60, $user['burst'], -$cost);

		$headers['RateLimit-Remaining'] = (string) min($user['burst'], $result['remaining']);
		$headers['RateLimit-Reset']     = (string) $result['reset'];

		$headers['Retry-After'] = (string) max(1, $sys['reset']);

		return ['allowed' => false, 'level' => 'system', 'headers' => $headers];
	}

	return ['allowed' => true, 'level' => '', 'headers' => $headers];
}

/**
 * True when the client IP has exhausted its failed authentication budget.
 *
 * @param string $ip Client address.
 *
 * @return bool
 */
function rest_api_authfail_blocked(string $ip) : bool {
	$limit = rest_api_setting_int('rest_api_auth_fail_limit', 1, 100000);

	return rest_api_bucket_level('authfail:' . $ip, $limit / 300, $limit) < 1;
}

/**
 * Charge one failed authentication to the client IP.
 *
 * @param string $ip Client address.
 *
 * @return void
 */
function rest_api_authfail_record(string $ip) : void {
	$limit = rest_api_setting_int('rest_api_auth_fail_limit', 1, 100000);

	rest_api_bucket_take('authfail:' . $ip, $limit / 300, $limit, 1);
}

/**
 * Add a request to the per minute usage table.
 *
 * @param int    $key_id   Key id (0 when unauthenticated).
 * @param int    $user_id  User id (0 when unauthenticated).
 * @param string $resource Resource path or route label.
 * @param string $ip       Client address.
 * @param int    $status   HTTP status.
 * @param int    $bytes    Bytes sent.
 * @param int    $msecs    Time taken.
 *
 * @return void
 */
function rest_api_usage_record(int $key_id, int $user_id, string $resource, string $ip, int $status, int $bytes, int $msecs) : void {
	$throttled = $status === 429 ? 1 : 0;
	$errors    = ($status >= 400 && $status !== 429) ? 1 : 0;

	db_execute_prepared('INSERT INTO rest_api_usage
		(ts_minute, key_id, user_id, resource, ip, requests, throttled, errors, bytes, msecs)
		VALUES (DATE_FORMAT(NOW(), "%Y-%m-%d %H:%i:00"), ?, ?, ?, ?, 1, ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE
		requests = requests + 1,
		throttled = throttled + VALUES(throttled),
		errors = errors + VALUES(errors),
		bytes = bytes + VALUES(bytes),
		msecs = msecs + VALUES(msecs),
		user_id = VALUES(user_id)',
		[$key_id, $user_id, mb_substr($resource, 0, 96), mb_substr($ip, 0, 45), $throttled, $errors, $bytes, $msecs]);
}
