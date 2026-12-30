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

/*
 * Signing out deletes the remembered sign-in token the browser holds,
 * whatever the Keep me signed in setting is at that moment, and leaves the
 * tokens of other browsers and accounts in place.
 *
 * The checked-in clear_auth_cookie() runs in the unit runtime against an
 * in-memory database.
 */

require_once dirname(__DIR__, 4) . '/lib/auth.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';

/**
 * The remembered tokens the fixture database starts with.
 */
function remember_sign_out_fixture_tokens() : array {
	return [[0, 'token-value'], [1, 'token-value'], [42, 'kept-for-alice'], [42, 'token-value'], [43, 'kept-for-bob'], [43, 'token-value']];
}

/**
 * Signs out a browser that holds $cookie, with several accounts that each
 * have a remembered token, and returns the tokens left afterwards.
 */
function remember_sign_out(string $enabled, mixed $cookie) : array {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$session = "$database_hostname:$database_port:$database_default";
	$prior   = $database_sessions[$session] ?? null;
	$options = $GLOBALS['config']['config_options_array'] ?? [];
	$conn    = new FakeMySQLPDO();

	$conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT)');
	$conn->exec('CREATE TABLE user_auth_cache (user_id INTEGER, token TEXT)');

	$insert = $conn->prepare('INSERT INTO user_auth VALUES (?, ?)');

	foreach ([[1, 'admin'], [42, 'alice'], [43, 'bob']] as $user) {
		$insert->execute($user);
	}

	$insert = $conn->prepare('INSERT INTO user_auth_cache VALUES (?, ?)');

	// a row for user 0 shows that a cookie which names no account deletes nothing
	foreach (remember_sign_out_fixture_tokens() as [$user, $token]) {
		$insert->execute([$user, hash('sha512', $token, false)]);
	}

	$GLOBALS['config']['config_options_array']['auth_cache_enabled'] = $enabled;

	unset($_COOKIE['cacti_remembers']);

	if ($cookie !== null) {
		$_COOKIE['cacti_remembers'] = $cookie;
	}

	$database_sessions[$session] = $conn;

	try {
		// the cookie header cannot be sent once the runner has printed output
		@clear_auth_cookie();
	} finally {
		unset($_COOKIE['cacti_remembers']);

		$GLOBALS['config']['config_options_array'] = $options;

		if ($prior === null) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $prior;
		}
	}

	return $conn->query('SELECT user_id, token FROM user_auth_cache ORDER BY user_id, token')->fetchAll(PDO::FETCH_NUM);
}

/**
 * The remembered tokens of the fixture, less the ones named.
 */
function remember_sign_out_tokens_except(array $removed) : array {
	$rows = [];

	foreach (remember_sign_out_fixture_tokens() as [$user, $token]) {
		if (!in_array([$user, $token], $removed, true)) {
			$rows[] = [$user, hash('sha512', $token, false)];
		}
	}

	usort($rows, fn (array $a, array $b) : int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

	return $rows;
}

test('signing out deletes only the remembered token of the browser, whatever the setting is', function (string $enabled, string $cookie, int $user) : void {
	expect(remember_sign_out($enabled, $cookie))->toBe(remember_sign_out_tokens_except([[$user, 'token-value']]));
})->with([
	'allowed'                       => ['on', '42,2,token-value', 42],
	'turned off, first account'     => ['', '1,0,token-value', 1],
	'turned off'                    => ['', '42,2,token-value', 42],
	'turned off, no realm'          => ['', '43,token-value', 43],
	'turned off, legacy user name'  => ['', 'bob,token-value', 43],
	'turned off, legacy with realm' => ['', 'alice,0,token-value', 42],
]);

test('a cookie that names no account deletes nothing', function (string $enabled, mixed $cookie) : void {
	expect(remember_sign_out($enabled, $cookie))->toBe(remember_sign_out_tokens_except([]));
})->with(['allowed' => 'on', 'turned off' => ''])->with([
	'no cookie'          => [null],
	'one part'           => ['token-value'],
	'four parts'         => ['42,2,token-value,extra'],
	'unknown user name'  => ['carol,token-value'],
	'user zero'          => ['0,token-value'],
	'a list'             => [[42, 'token-value']],
]);
