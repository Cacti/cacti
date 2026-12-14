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
 * A pending forced password change is kept in user_auth and holds every
 * session to the change password form, including one restored from a
 * remember-me cookie. tests/fixtures/Core/ForcedPasswordChangeProbe.php runs
 * the unchanged code in its own process.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/**
 * Runs one scenario of the forced password change probe.
 *
 * @param array $scenario The probe scenario.
 *
 * @return array The probe result.
 */
function forced_password_change_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ForcedPasswordChangeProbe.php', array(json_encode($scenario)));
}

/**
 * Builds a request scenario for user 7, with the given user_auth row values.
 *
 * @param string $must_change     The must_change_password value.
 * @param string $password_change The password_change value.
 * @param array  $extra           Further scenario values.
 *
 * @return array The scenario.
 */
function forced_password_change_request(string $must_change, string $password_change, array $extra = array()) : array {
	return $extra + array(
		'mode'  => 'request',
		'users' => array(
			array('id' => 7, 'realm' => 0, 'must_change_password' => $must_change, 'password_change' => $password_change),
			array('id' => 8, 'realm' => 3, 'must_change_password' => 'on', 'password_change' => 'on'),
		),
	);
}

$changeForm = 'Location: /cacti/auth_changepassword.php?ref=index.php';

test('a session restored from a remember-me cookie is sent to the change password form while a change is pending', function () use ($changeForm) {
	$result = forced_password_change_probe(forced_password_change_request('on', 'on', array('cookie_user' => 7)));

	expect($result['location'])->toBe($changeForm)
		->and($result['session'])->toBe(array('sess_user_id' => 7, 'sess_change_password' => true));
});

test('a signed in session without the change flag is still sent to the change password form', function () use ($changeForm) {
	$result = forced_password_change_probe(forced_password_change_request('on', 'on', array('session' => array('sess_user_id' => 7))));

	expect($result['location'])->toBe($changeForm)
		->and($result['session']['sess_change_password'])->toBeTrue();
});

test('a change flag the database no longer holds is cleared and the session continues to the page', function () {
	$result = forced_password_change_probe(forced_password_change_request('', 'on', array('session' => array('sess_user_id' => 7, 'sess_change_password' => true))));

	expect($result['location'])->toBe('')
		->and($result['session'])->toBe(array('sess_user_id' => 7));
});

test('a restored session without a pending change continues to the page', function () {
	$result = forced_password_change_probe(forced_password_change_request('', 'on', array('cookie_user' => 7)));

	expect($result['location'])->toBe('')
		->and($result['session'])->toBe(array('sess_user_id' => 7));
});

test('only a local account that may change its password is sent to the change password form', function () {
	$no_change = forced_password_change_probe(forced_password_change_request('on', '', array('cookie_user' => 7)));
	$ldap      = forced_password_change_probe(forced_password_change_request('', 'on', array('session' => array('sess_user_id' => 8))));
	$guest     = forced_password_change_probe(forced_password_change_request('on', 'on', array('session' => array('sess_user_id' => 7), 'guest' => 7)));
	$nobody    = forced_password_change_probe(forced_password_change_request('on', 'on'));

	expect($no_change['location'])->toBe('')
		->and($ldap['location'])->toBe('')
		->and($guest['location'])->toBe('')
		->and($nobody['location'])->toBe('')
		->and($nobody['session'])->toBe(array());
});

test('the sign in does not issue a remember-me cookie while the change password form is pending', function () {
	$cookie = function (int $id, string $must_change, string $password_change) : bool {
		$scenario = forced_password_change_request($must_change, $password_change, array('mode' => 'cookie', 'user' => array('id' => $id), 'options' => array('auth_cache_enabled' => 'on')));

		return forced_password_change_probe($scenario)['cookie'];
	};

	expect($cookie(7, 'on', 'on'))->toBeFalse()
		->and($cookie(7, '', 'on'))->toBeTrue()
		/* a flag that never sends the user to the change password form does not cost the cookie */
		->and($cookie(7, 'on', ''))->toBeTrue()
		->and($cookie(8, 'on', 'on'))->toBeTrue();
});

test('a password below the forced rules is refused when the account may not change it', function () {
	foreach (array(true, false) as $lastfail) {
		$result = forced_password_change_probe(array(
			'mode'     => 'login',
			'lastfail' => $lastfail,
			'password' => 'Passw0rd!',
			'user'     => array('id' => 7, 'username' => 'probe', 'enabled' => 'on', 'password' => 'hash:Passw0rd!', 'password_change' => ''),
			'options'  => array('secpass_forceold' => 'on', 'secpass_minlen' => '12'),
		));

		expect($result['user'])->toBe(array())
			->and($result['error'])->toBeTrue()
			->and($result['messages'])->toBe(array())
			->and($result['queries'])->toContain('DELETE FROM user_auth_cache WHERE user_id = ?');
	}
});

test('a password below the forced rules completes the sign in with a pending change when the account may change it', function () {
	$result = forced_password_change_probe(array(
		'mode'     => 'login',
		'password' => 'Passw0rd!',
		'user'     => array('id' => 7, 'username' => 'probe', 'enabled' => 'on', 'password' => 'hash:Passw0rd!', 'password_change' => 'on'),
		'options'  => array('secpass_forceold' => 'on', 'secpass_minlen' => '12'),
	));

	expect($result['user']['id'])->toBe(7)
		->and($result['error'])->toBeFalse()
		->and($result['messages'])->toBe(array(array('forced_password', 2)))
		->and($result['queries'])->toBe(array("UPDATE user_auth SET must_change_password = 'on' WHERE username = ? AND realm = 0 AND enabled = 'on'"));
});

test('a data request gets a refusal in its own format while a change is pending', function (array $request, int $code, string $body) {
	$result = forced_password_change_probe(forced_password_change_request('on', 'on', $request + array('cookie_user' => 7)));

	expect($result['location'])->toBe('')
		->and($result['session']['sess_change_password'])->toBeTrue()
		->and($result['code'])->toBe($code)
		->and($result['body'])->toContain($body);

	if ($code == 403 || isset($request['auth_json'])) {
		expect(array_keys(json_decode($result['body'], true, 8, JSON_THROW_ON_ERROR)))->toBe(array('status', 'statusText', 'responseText'));
	}
})->with(array(
	'graph_json.php'    => array(array('auth_json' => true), 200, 'You must change your password'),
	'graph_image.php'   => array(array('auth_text' => true), 200, 'You must change your password'),
	'AJAX JSON request' => array(array('ajax' => 'application/json, text/javascript, */*; q=0.01'), 403, 'You must change your password'),
	'AJAX page load'    => array(array('ajax' => 'text/html, */*; q=0.01'), 200, 'cactiRedirect'),
));
