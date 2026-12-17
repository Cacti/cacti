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
 * remember-me cookie. tests/Fixtures/Core/ForcedPasswordChangeProbe.php runs
 * the unchanged code in its own process.
 */

use Cacti\Auth\RememberMePolicy;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function forced_password_change_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/ForcedPasswordChangeProbe.php', [json_encode($scenario, JSON_THROW_ON_ERROR)]);
}

const FORCED_PASSWORD_CHANGE_FORM = 'Location: /cacti/auth_changepassword.php?ref=index.php';

test('a pending change sends the session to the change password form', function (array $scenario) : void {
	$result = forced_password_change_probe($scenario + ['users' => [[7, 0, 'on', 'on']]]);

	expect($result)->toMatchArray(['location' => FORCED_PASSWORD_CHANGE_FORM, 'user' => 7, 'pending' => true, 'body' => '']);
})->with([
	'restored from a remember-me cookie' => [['cookie_user' => 7]],
	'signed in before the change'        => [['session' => ['sess_user_id' => 7]]],
	'signed in with the change pending'  => [['session' => ['sess_user_id' => 7, 'sess_change_password' => true]]],
]);

test('the session continues to the page when no change applies', function (array $scenario, array $row) : void {
	$result = forced_password_change_probe($scenario + ['users' => [$row]]);

	expect($result)->toMatchArray(['location' => '', 'user' => 7, 'pending' => false, 'body' => '']);
})->with([
	'restored, nothing pending'        => [['cookie_user' => 7], [7, 0, '', 'on']],
	'change withdrawn in the database' => [['session' => ['sess_user_id' => 7, 'sess_change_password' => true]], [7, 0, '', 'on']],
	'account may not change it'        => [['cookie_user' => 7], [7, 0, 'on', '']],
	'restored, right never set'        => [['cookie_user' => 7], [7, 0, 'on', null]],
	'open session, right never set'    => [['session' => ['sess_user_id' => 7, 'sess_change_password' => true]], [7, 0, 'on', null]],
	'LDAP account'                     => [['cookie_user' => 7, 'auth_method' => 3], [7, 3, 'on', 'on']],
	'domain or SSO account'            => [['cookie_user' => 7, 'auth_method' => 1], [7, 1001, 'on', 'on']],
	'guest account'                    => [['session' => ['sess_user_id' => 7], 'guest' => 7], [7, 0, 'on', 'on']],
]);

test('a visitor without a session is not sent to the change password form', function () : void {
	expect(forced_password_change_probe(['users' => [[7, 0, 'on', 'on']]]))->toMatchArray(['location' => '', 'user' => null, 'pending' => false, 'body' => '', 'events' => []]);
});

test('a data request gets a refusal in its own format while a change is pending', function (array $scenario, int $code) : void {
	$result = forced_password_change_probe($scenario + ['cookie_user' => 7, 'users' => [[7, 0, 'on', 'on']]]);

	expect($result['location'])->toBe('')
		->and($result['pending'])->toBeTrue()
		->and($result['code'])->toBe($code)
		->and($result['body'])->toContain('You must change your password');

	if (!isset($scenario['auth_text'])) {
		expect(json_decode($result['body'], true, 8, JSON_THROW_ON_ERROR))->toHaveKeys(['status', 'statusText', 'responseText']);
	}
})->with([
	'graph_json.php'    => [['auth_json' => true], 200],
	'graph_image.php'   => [['auth_text' => true], 200],
	'AJAX JSON request' => [['ajax' => 'application/json, text/javascript, */*; q=0.01'], 403],
]);

test('an AJAX page load is told to reload, so the browser reaches the change password form', function () : void {
	$result = forced_password_change_probe(['ajax' => 'text/html, */*; q=0.01', 'cookie_user' => 7, 'users' => [[7, 0, 'on', 'on']]]);

	expect($result['location'])->toBe('')
		->and($result['code'])->toBe(200)
		->and($result['body'])->toContain('cactiRedirect');
});

test('the remember-me token is rotated only after the session transition', function () : void {
	$scenario = ['cookie_user' => 7, 'users' => [[7, 0, '', 'on']]];

	expect(forced_password_change_probe($scenario)['events'])->toBe(['transition', 'rotate 7,0'])
		->and(forced_password_change_probe($scenario + ['blocked' => true]))->toMatchArray(['events' => ['transition', 'clear'], 'user' => null]);
});

test('the remember-me cookie follows the rule of the change password redirect', function (array $user, int $auth_method, bool $issued) : void {
	expect(RememberMePolicy::canIssueToken($user + ['id' => 7], $auth_method, 0, false, true, true, true))->toBe($issued);
})->with([
	'local account, change pending'       => [['realm' => 0, 'must_change_password' => 'on', 'password_change' => 'on'], 1, false],
	'local account that may not change'   => [['realm' => 0, 'must_change_password' => 'on', 'password_change' => ''], 1, true],
	'local account, right never set'      => [['realm' => 0, 'must_change_password' => 'on', 'password_change' => null], 1, true],
	'LDAP account made from a template'   => [['realm' => 3, 'must_change_password' => 'on', 'password_change' => 'on'], 3, true],
	'local account on an LDAP site'       => [['realm' => 0, 'must_change_password' => 'on', 'password_change' => 'on'], 3, false],
	'domain account made from a template' => [['realm' => 1001, 'must_change_password' => 'on', 'password_change' => 'on'], 4, true],
]);
