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
 * The user log of auth_login.php records a sign in as successful only when
 * the account may be used, and a failed sign in under the account of the
 * realm it was made in. The block of auth_login.php after the login methods
 * runs unchanged with stubs that keep the real signatures.
 */

namespace LoginUserLogResultTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

final class ErrorPageShown extends \RuntimeException {
}

function __(string $text) : string {
	return $text;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function get_client_addr() : string {
	return '192.0.2.10';
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
	$GLOBALS['userlog_messages'][] = $message;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	if (strpos($sql, 'INSERT IGNORE INTO user_log') !== false) {
		$GLOBALS['userlog_rows'][] = $params;
	}

	return true;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['userlog_lookups'][] = $params;

	return $params == ['ldapuser', 3] ? 12 : false;
}

function auth_user_has_access(array $user) : bool {
	return $GLOBALS['userlog_access'];
}

function auth_display_custom_error_message(string $message) : void {
	throw new ErrorPageShown($message);
}

function cacti_session_start(bool $regenerate = false) : void {
}

function cacti_auth_transition(int $user_id, string $reason = 'login') : bool {
	return $GLOBALS['userlog_transition'];
}

function get_basic_auth_username() : string {
	return 'user';
}

function cacti_session_destroy() : void {
}

function cacti_session_regenerate() : array {
	return [];
}

function get_guest_account() : int {
	return 0;
}

function auth_password_change_pending(int $user_id) : bool {
	return false;
}

function isset_request_var(string $name) : bool {
	return false;
}

function read_config_option(string $name) : string {
	return '';
}

function auth_apply_group_login_opts(array $user) : array {
	return $user;
}

function user_setting_exists(string $name, int $user_id) : bool {
	return false;
}

function auth_login_redirect(mixed $login_opts = '') : void {
	$GLOBALS['userlog_redirected'] = true;
}

function userlog_login(array $locals) : array {
	try {
		$result = \cacti_fixture_source_block(
			dirname(__DIR__, 4) . '/auth_login.php',
			__NAMESPACE__,
			'~\n\t(/\* We have a valid user, do final checks.*?\n\t\})\n\}\n~s',
			$locals + ['guest_user' => false, 'auth_method' => 1, 'realm' => 0, 'frv_realm' => 0, 'error' => false, 'error_msg' => '', 'username' => 'user']
		);

		$outcome = $result['error'] ? $result['error_msg'] : 'redirected';
	} catch (ErrorPageShown $e) {
		$outcome = 'error page: ' . $e->getMessage();
	}

	return [$outcome, $GLOBALS['userlog_rows']];
}

beforeEach(function () : void {
	$GLOBALS['userlog_rows']       = [];
	$GLOBALS['userlog_lookups']    = [];
	$GLOBALS['userlog_messages']   = [];
	$GLOBALS['userlog_access']     = true;
	$GLOBALS['userlog_transition'] = true;
	$GLOBALS['userlog_redirected'] = false;
	$_SESSION                      = [];
});

test('a sign in to an account that may be used is logged as successful', function () : void {
	$user = ['id' => 7, 'username' => 'user', 'enabled' => 'on', 'must_change_password' => '', 'password_change' => '', 'login_opts' => 1];

	expect(userlog_login(['user' => $user]))->toBe(['redirected', [['user', 7, 1, '192.0.2.10']]]);
});

test('a sign in to a disabled account or one without access is logged as failed', function (array $user, bool $access, int $method, string $outcome) : void {
	$GLOBALS['userlog_access'] = $access;

	expect(userlog_login(['user' => $user, 'auth_method' => $method]))->toBe([$outcome, [['user', 7, 0, '192.0.2.10']]])
		->and($GLOBALS['userlog_redirected'])->toBeFalse();
})->with([
	'disabled'             => [['id' => 7, 'username' => 'user', 'enabled' => ''], true, 1, 'Access Denied!  User account disabled.'],
	'no access'            => [['id' => 7, 'username' => 'user', 'enabled' => 'on'], false, 1, 'You do not have access to any area of Cacti.  Contact your administrator.'],
	'disabled, basic auth' => [['id' => 7, 'username' => 'user', 'enabled' => ''], true, 2, 'error page: Access Denied!  User account disabled.'],
]);

test('a sign in the session transition refuses is logged as failed', function (int $method, string $outcome) : void {
	$GLOBALS['userlog_transition'] = false;

	$user = ['id' => 7, 'username' => 'user', 'enabled' => 'on', 'must_change_password' => '', 'password_change' => '', 'login_opts' => 1];

	expect(userlog_login(['user' => $user, 'auth_method' => $method]))->toBe([$outcome, [['user', 7, 0, '192.0.2.10']]])
		->and($GLOBALS['userlog_redirected'])->toBeFalse();
})->with([
	'sign-in form' => [1, 'Access Denied! User account locked.'],
	'basic auth'   => [2, 'error page: Access Denied! User account locked.'],
]);

test('no access under Web Basic Authentication shows the error page and is logged as failed', function () : void {
	$GLOBALS['userlog_access'] = false;

	expect(userlog_login(['user' => ['id' => 7, 'username' => 'user', 'enabled' => 'on'], 'auth_method' => 2]))
		->toBe(['error page: You do not have access to any area of Cacti.  Contact your administrator.', [['user', 7, 0, '192.0.2.10']]]);
});

test('a failed sign in is logged under the account of its realm', function (int $frv_realm, int $realm, string $name, int $user_id) : void {
	userlog_login(['user' => [], 'error' => true, 'username' => 'ldapuser', 'frv_realm' => $frv_realm, 'realm' => $realm]);

	expect($GLOBALS['userlog_lookups'])->toBe([['ldapuser', $realm]])
		->and($GLOBALS['userlog_rows'])->toBe([['ldapuser', $user_id, '192.0.2.10']])
		->and($GLOBALS['userlog_messages'][0])->toStartWith('LOGIN FAILED: ' . $name . " Login Failed for user 'ldapuser'");
})->with([
	'local'                      => [0, 0, 'Local', 0],
	'LDAP from the older value'  => [2, 3, 'LDAP', 12],
	'LDAP'                       => [3, 3, 'LDAP', 12],
	'Web Basic'                  => [0, 2, 'Web Basic', 0],
	'domain'                     => [1001, 1001, 'Domains LDAP', 0],
]);
