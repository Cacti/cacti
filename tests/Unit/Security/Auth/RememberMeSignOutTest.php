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
 * Signing out deletes the remembered sign-in token the browser holds and
 * clears its cookie, whatever the Support Authentication Cookies setting is
 * at that moment, and leaves the tokens of other browsers and accounts in
 * place.
 *
 * clear_auth_cookie() runs unchanged in this namespace, whose db_*()
 * functions run its statements against SQLite.
 */

namespace RememberMeSignOutTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_config_option($config_name, $force = false) {
	return $GLOBALS['remember_sign_out']['options'][$config_name] ?? '';
}

function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true, $db_conn = false) {
	$statement = $GLOBALS['remember_sign_out']['db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchColumn();
}

function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['remember_sign_out']['statements'][] = preg_replace('/\s+/', ' ', trim($sql));

	return $GLOBALS['remember_sign_out']['db']->prepare($sql)->execute($params);
}

function cacti_cookie_session_logout() {
	$GLOBALS['remember_sign_out']['cookie_cleared']++;
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'clear_auth_cookie', __NAMESPACE__);

/**
 * The remembered tokens the fixture database starts with, as user id and token.
 */
function remember_sign_out_fixture_tokens() : array {
	return [[0, 'token-value'], [1, 'token-value'], [42, 'kept-for-alice'], [42, 'token-value'], [43, 'kept-for-bob'], [43, 'token-value'], [44, 'token-value']];
}

/**
 * Signs out a browser that holds $cookie, with several accounts that each
 * have a remembered token.
 *
 * @return array The tokens left afterwards, the statements that changed the
 *               database, and how often the cookie was cleared.
 */
function remember_sign_out(string $enabled, mixed $cookie) : array {
	$db = new \PDO('sqlite::memory:');
	$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER, enabled TEXT)');
	$db->exec('CREATE TABLE user_auth_cache (user_id INTEGER, token TEXT)');

	$insert = $db->prepare('INSERT INTO user_auth (id, username, realm, enabled) VALUES (?, ?, ?, ?)');

	foreach ([[1, 'admin', 0, 'on'], [42, 'alice', 0, 'on'], [43, 'bob', 0, 'on'], [44, 'carol', 3, 'on']] as $user) {
		$insert->execute($user);
	}

	$insert = $db->prepare('INSERT INTO user_auth_cache (user_id, token) VALUES (?, ?)');

	// a row for user 0 shows that a cookie which names no account deletes nothing
	foreach (remember_sign_out_fixture_tokens() as [$user, $token]) {
		$insert->execute([$user, hash('sha512', $token, false)]);
	}

	$GLOBALS['remember_sign_out'] = [
		'db'             => $db,
		'options'        => ['auth_cache_enabled' => $enabled],
		'statements'     => [],
		'cookie_cleared' => 0,
	];

	unset($_COOKIE['cacti_remembers']);

	if ($cookie !== null) {
		$_COOKIE['cacti_remembers'] = $cookie;
	}

	try {
		clear_auth_cookie();

		return [
			'tokens'         => $db->query('SELECT user_id, token FROM user_auth_cache ORDER BY user_id, token')->fetchAll(\PDO::FETCH_NUM),
			'statements'     => $GLOBALS['remember_sign_out']['statements'],
			'cookie_cleared' => $GLOBALS['remember_sign_out']['cookie_cleared'],
		];
	} finally {
		unset($_COOKIE['cacti_remembers'], $GLOBALS['remember_sign_out']);
	}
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

test('signing out deletes only the remembered token of the browser and clears its cookie, whatever the setting is', function (string $enabled, string $cookie, int $user) : void {
	$result = remember_sign_out($enabled, $cookie);

	expect($result['tokens'])->toBe(remember_sign_out_tokens_except([[$user, 'token-value']]))
		->and($result['statements'])->toBe(['DELETE FROM user_auth_cache WHERE user_id = ? AND token = ?'])
		->and($result['cookie_cleared'])->toBe(1);
})->with([
	'allowed'                            => ['on', '42,0,token-value', 42],
	'allowed, legacy user name'          => ['on', 'bob,token-value', 43],
	'turned off, first account'          => ['', '1,0,token-value', 1],
	'turned off'                         => ['', '42,0,token-value', 42],
	'turned off, no realm'               => ['', '43,token-value', 43],
	'turned off, LDAP account'           => ['', '44,3,token-value', 44],
	'turned off, legacy user name'       => ['', 'bob,token-value', 43],
	'turned off, legacy name with realm' => ['', 'carol,3,token-value', 44],
]);

test('a cookie that names no account or no stored token deletes nothing and is cleared', function (string $enabled, mixed $cookie) : void {
	$result = remember_sign_out($enabled, $cookie);

	expect($result['tokens'])->toBe(remember_sign_out_tokens_except([]))
		->and($result['cookie_cleared'])->toBe(1);
})->with(['allowed' => 'on', 'turned off' => ''])->with([
	'one part'                     => ['token-value'],
	'four parts'                   => ['42,0,token-value,extra'],
	'empty'                        => [''],
	'unknown user name'            => ['dave,token-value'],
	'user name of another realm'   => ['carol,0,token-value'],
	'user zero'                    => ['0,token-value'],
	'a token that is not stored'   => ['42,0,another-token'],
	'the token of another account' => ['43,0,kept-for-alice'],
	'text after the user id'       => ['42x,0,token-value'],
	'a quote in the user name'     => ["bo'b,token-value"],
	'a quote in the token'         => ["42,0,token'value"],
	'a list'                       => [['42', 'token-value']],
]);

test('a browser without the cookie is left alone', function (string $enabled) : void {
	$result = remember_sign_out($enabled, null);

	expect($result['tokens'])->toBe(remember_sign_out_tokens_except([]))
		->and($result['statements'])->toBe([])
		->and($result['cookie_cleared'])->toBe(0);
})->with(['allowed' => 'on', 'turned off' => '']);
