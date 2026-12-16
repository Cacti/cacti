<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';

/*
 * enable_2fa() and disable_2fa() change the account they are given, so the
 * status they return has to describe that account. An administrator turning
 * the second factor off for another user is the case where the two differ.
 */

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->previous_session = $_SESSION ?? null;
	$this->previous_host    = $_SERVER['HTTP_HOST'] ?? null;

	$this->conn = new FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, tfa_enabled TEXT, tfa_secret TEXT)');
	$this->conn->exec("INSERT INTO user_auth VALUES (1, 'operator', 'on', 'OPERATORSECRET')");
	$this->conn->exec("INSERT INTO user_auth VALUES (2, 'target', 'on', 'TARGETSECRET')");

	$this->previous_db = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;

	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->conn;

	$_SESSION[SESS_USER_ID] = 1;
	$_SERVER['HTTP_HOST']   = 'cacti.example';
});

afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	if ($this->previous_session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->previous_session;
	}

	if ($this->previous_host === null) {
		unset($_SERVER['HTTP_HOST']);
	} else {
		$_SERVER['HTTP_HOST'] = $this->previous_host;
	}

	if ($this->previous_db === null) {
		unset($database_sessions["$database_hostname:$database_port:$database_default"]);
	} else {
		$database_sessions["$database_hostname:$database_port:$database_default"] = $this->previous_db;
	}
});

/**
 * Return one user's second factor columns.
 *
 * @param int $user_id The user to read.
 *
 * @return array The tfa_enabled and tfa_secret values.
 */
function two_factor_row(int $user_id) : array {
	$query = test()->conn->prepare('SELECT tfa_enabled, tfa_secret FROM user_auth WHERE id = ?');
	$query->execute([$user_id]);

	return $query->fetch(PDO::FETCH_ASSOC);
}

test('disabling another account reports that account, not the signed-in one', function () {
	$result = json_decode(disable_2fa(2), true);

	expect($result['status'])->toBe(200)
		->and(two_factor_row(2))->toBe(['tfa_enabled' => '', 'tfa_secret' => ''])
		->and(two_factor_row(1))->toBe(['tfa_enabled' => 'on', 'tfa_secret' => 'OPERATORSECRET']);
});

test('enrolling another account reports that account and its new secret', function () {
	$result = json_decode(enable_2fa(2), true);
	$secret = two_factor_row(2)['tfa_secret'];

	parse_str((string) parse_url($result['link'] ?? '', PHP_URL_QUERY), $query);

	expect($result['status'])->toBe(200)
		->and($secret)->not->toBe('TARGETSECRET')
		->and($query['data'] ?? '')->toContain('target@cacti.example')
		->and($query['data'] ?? '')->toContain('secret=' . $secret)
		->and(two_factor_row(1)['tfa_secret'])->toBe('OPERATORSECRET');
});

test('the signed-in account still enrolls and disables itself', function () {
	expect(json_decode(enable_2fa(1), true)['status'])->toBe(200)
		->and(json_decode(disable_2fa(1), true)['status'])->toBe(200)
		->and(two_factor_row(1))->toBe(['tfa_enabled' => '', 'tfa_secret' => '']);
});
