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
 * "Log out everywhere" removes the user's stored login tokens, ends the
 * user's other database-backed sessions, and marks the time so sessions kept
 * in files end once their reset permissions are checked. The session making
 * the request is kept so its reply can be sent.
 *
 * The probe runs the unchanged api_auth_logout_everywhere() from
 * auth_profile.php and records the statements it sends to the database.
 * tests/fixtures/Core/SessionRevokeProbe.php runs the checks that end the
 * other sessions.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function logout_everywhere(...$arguments) {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/LogoutEverywhereProbe.php', array(json_encode($arguments)));
}

function session_revoke_probe(array $scenario) {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/SessionRevokeProbe.php', array(json_encode($scenario)));
}

test('the login tokens and the other sessions of the user are removed', function () {
	expect(logout_everywhere(7))->toBe(array(
		'queries' => array(
			array('REPLACE INTO settings_user (user_id, name, value) VALUES (?, ?, ?)', array(7, 'logout_everywhere', 1700000000500000)),
			array('reset_user_perms', array(7)),
			array('DELETE FROM sessions WHERE user_id = ? AND id != ?', array(7, 'current-session-id')),
		),
		'session' => array('sess_user_id' => 7, 'sess_auth_time' => 1700000000500000, 'sess_user_perms_key' => 'new-perms-key'),
	));
});

test('the shared guest account cannot remove sessions', function () {
	expect(logout_everywhere(7, '7')['queries'])->toBe(array());
});

test('nothing is removed without a logged in user', function () {
	expect(logout_everywhere(0)['queries'])->toBe(array());
});

test('a session that signed in before Logout Everywhere ends when its permissions are reset', function () {
	$before = session_revoke_probe(array('mode' => 'realm', 'revoked' => '1700000000500000', 'auth_time' => 1600000000000000));
	$legacy = session_revoke_probe(array('mode' => 'realm', 'revoked' => '1700000000500000'));
	$after  = session_revoke_probe(array('mode' => 'realm', 'revoked' => '1700000000500000', 'auth_time' => 1700000000500000));
	$never  = session_revoke_probe(array('mode' => 'realm', 'revoked' => ''));

	expect($before['output'])->toContain('cactiRedirect')
		->and($before['session'])->not->toHaveKey('sess_user_id')
		->and($legacy['output'])->toContain('cactiRedirect')
		->and($legacy['session'])->not->toHaveKey('sess_user_id')
		->and($after['output'])->toContain('cactiRedirect')
		->and($after['session']['sess_user_id'])->toBe(7)
		->and($never['output'])->toContain('cactiRedirect');
});

test('a page load after the session ended is sent to the login or logout page, not left blank', function () {
	$revoked  = session_revoke_probe(array('mode' => 'realm', 'ajax' => false, 'revoked' => '1700000000500000', 'auth_time' => 1600000000000000));
	$disabled = session_revoke_probe(array('mode' => 'realm', 'ajax' => false, 'enabled' => ''));
	$ajax     = session_revoke_probe(array('mode' => 'realm', 'enabled' => ''));

	expect($revoked)->toMatchArray(array('output' => '', 'headers' => array('Location: /cacti/index.php')))
		->and($revoked['session'])->not->toHaveKey('sess_user_id')
		->and($disabled)->toMatchArray(array('output' => '', 'headers' => array('Location: /cacti/logout.php?action=disabled')))
		->and($disabled['session'])->not->toHaveKey('sess_user_id')
		->and($ajax['output'])->toContain('cactiLoginSuspend')
		->and($ajax['session'])->not->toHaveKey('sess_user_id');
});

test('a page load after an admin changed the permissions renders with the permissions read again', function () {
	$result = session_revoke_probe(array('mode' => 'realm', 'ajax' => false, 'revoked' => ''));

	expect($result)->toMatchArray(array('output' => '', 'headers' => array(), 'result' => true))
		->and($result['session']['sess_user_id'])->toBe(7);
});

test('ending the sessions of another user keeps the current session and its sign in time', function () {
	$result = session_revoke_probe(array('mode' => 'revoke', 'user' => 9, 'auth_time' => 1600000000000000));

	expect($result['queries'][0][0])->toBe('REPLACE INTO settings_user (user_id, name, value) VALUES (?, ?, ?)')
		->and($result['queries'][0][1][0])->toBe(9)
		->and(array_slice($result['queries'], 1))->toBe(array(
			array('reset_user_perms', array(9)),
			array('DELETE FROM sessions WHERE user_id = ? AND id != ?', array(9, '')),
		))
		->and($result['session'])->toBe(array('sess_user_id' => 7, 'sess_auth_time' => 1600000000000000));
});

test('every request ends a session that signed in before Logout Everywhere, whatever its cached permissions', function () {
	$before = session_revoke_probe(array('mode' => 'bootstrap', 'revoked' => '1700000000500000', 'auth_time' => 1600000000000000));
	$after  = session_revoke_probe(array('mode' => 'bootstrap', 'revoked' => '1700000000500000', 'auth_time' => 1700000000500000));
	$never  = session_revoke_probe(array('mode' => 'bootstrap', 'revoked' => ''));

	expect($before['session'])->not->toHaveKey('sess_user_id')
		->and($after['session']['sess_user_id'])->toBe(7)
		->and($never['session']['sess_user_id'])->toBe(7);
});

test('the change password page ends a revoked session before it changes anything', function () {
	$before = session_revoke_probe(array('mode' => 'changepassword', 'revoked' => '1700000000500000', 'auth_time' => 1600000000000000));
	$after  = session_revoke_probe(array('mode' => 'changepassword', 'revoked' => '1700000000500000', 'auth_time' => 1700000000500000));

	expect($before['session'])->not->toHaveKey('sess_user_id')
		->and($after['session']['sess_user_id'])->toBe(7);
});

test('the guest account is never revoked by a mark kept from before it became the guest', function () {
	$guest = session_revoke_probe(array('mode' => 'bootstrap', 'revoked' => '1700000000500000', 'guest' => 7));

	expect($guest['session']['sess_user_id'])->toBe(7);
});

test('resetting a single setting can not remove the Logout Everywhere mark', function () {
	expect(session_revoke_probe(array('mode' => 'reset_one', 'name' => 'logout_everywhere'))['queries'])->toBe(array());
});

test('copying a user over an existing one keeps its Logout Everywhere mark and copies none from the template', function () {
	$queries = session_revoke_probe(array('mode' => 'copy'))['queries'];

	expect($queries)->toContain(array('DELETE FROM settings_user WHERE user_id = ? AND name != ?', array(9, 'logout_everywhere')))
		->and($queries)->toContain(array('sql_save settings_user', array(9, 'selected_theme')))
		->and($queries)->not->toContain(array('sql_save settings_user', array(9, 'logout_everywhere')));
});

test('a copied user keeps its own lockout, login and password history, a new one starts without any', function () {
	$existing = session_revoke_probe(array('mode' => 'copy'));
	$fresh    = session_revoke_probe(array('mode' => 'copy', 'to' => 'fresh'));

	expect($existing['user_auth'])->toMatchArray(array('id' => 9, 'locked' => '', 'failed_attempts' => 1, 'lastfail' => 200,
		'lastlogin' => 200, 'lastchange' => 200, 'password_history' => 'own-hashes'))
		->and($existing['queries'])->toContain(array('reset_user_perms', array(9)))
		->and($fresh['user_auth'])->toMatchArray(array('id' => 0, 'username' => 'fresh', 'locked' => '', 'failed_attempts' => 0,
		'lastfail' => 0, 'lastlogin' => -1, 'lastchange' => -1, 'password_history' => '-1'))
		->and(array_column($fresh['queries'], 0))->not->toContain('reset_user_perms');
});

test('a sign in records the time Logout Everywhere is compared with', function () {
	$result = session_revoke_probe(array('mode' => 'transition'));

	expect($result['session']['sess_auth_time'])->toBeInt()->toBeGreaterThan(1700000000000000);
});

test('clearing the user settings keeps the Logout Everywhere mark', function () {
	expect(session_revoke_probe(array('mode' => 'clear'))['queries'])->toBe(array(
		array('DELETE FROM settings_user WHERE user_id = ? AND name != ?', array(7, 'logout_everywhere')),
	));
});

test('the sessions table has the columns the query uses', function () {
	$schema = file_get_contents(dirname(__DIR__, 4) . '/cacti.sql');
	$start  = strpos($schema, 'CREATE TABLE `sessions`');
	$table  = substr($schema, $start, strpos($schema, ';', $start) - $start);

	expect($table)->toContain('`id` varchar(32) NOT NULL')
		->and($table)->toContain('`user_id` int(10) unsigned NOT NULL');
});
