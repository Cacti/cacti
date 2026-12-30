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
 * Post-password checks of a local login. tests/fixtures/Core/LocalLoginProcessProbe.php
 * runs the unchanged secpass_login_process() in its own process.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function local_login_probe(string $password, array $user = array(), array $options = array()) : array {
	$user += array('id' => 7, 'username' => 'probe', 'lastfail' => 0, 'failed_attempts' => 0, 'locked' => '', 'enabled' => 'on', 'password' => 'hash:Passw0rd!', 'password_change' => 'on');

	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/LocalLoginProcessProbe.php', array(json_encode(array(
		'password' => $password,
		'user'     => $user,
		'options'  => $options,
	))));
}

test('a successful login clears the failed login count', function () {
	$result = local_login_probe('Passw0rd!', array('failed_attempts' => 2, 'lastfail' => 1700000000));

	expect($result['user']['id'])->toBe(7)
		->and($result['queries'])->toBe(array(
			array("UPDATE user_auth SET failed_attempts = 0, lastfail = 0 WHERE id = ? AND `locked` != 'on'", array(7)),
		))
		->and(local_login_probe('wrong', array('failed_attempts' => 2))['queries'])->toBe(array('auth_process_lockout'))
		->and(local_login_probe('Passw0rd!')['queries'])->toBe(array());
});

test('a password below forced complexity completes the login with a forced change', function () {
	$result = local_login_probe('Passw0rd!', array(), array('secpass_forceold' => 'on', 'secpass_minlen' => '12'));

	expect($result['user']['id'])->toBe(7)
		->and($result['location'])->toBe('')
		->and($result['messages'])->toBe(array(array('forced_password', 2)))
		->and($result['queries'])->toBe(array(
			array("UPDATE user_auth SET must_change_password = 'on' WHERE username = ? AND realm = 0 AND enabled = 'on'", array('probe')),
		));
});
