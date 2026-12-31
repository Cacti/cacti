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
 * The login form posts the user name and password with the request token,
 * which is checked on a POST only. auth_get_username() reads the form fields
 * from a POST only, and auth_login.php then treats any other request that
 * names the login action as a request for the form: it attempts no sign-in,
 * records no failed attempt and writes no log line. Web Basic
 * Authentication, which the web server checks, is not a form sign-in.
 *
 * auth_get_username(), get_basic_auth_username() and the sign-in block of
 * auth_login.php run unchanged, with stubs that keep the real signatures.
 */

namespace FormSignInMethodTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_config_option($config_name, $force = false) {
	return $GLOBALS['form_sign_in']['options'][$config_name] ?? '';
}

function get_nfilter_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function set_request_var($variable, $value) {
	$_REQUEST[$variable] = $value;
}

function get_cacti_version() {
	return '1.2.x';
}

function get_client_addr() {
	return '192.0.2.10';
}

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['form_sign_in']['log'][] = $string;
}

function local_auth_login_process($username) {
	$GLOBALS['form_sign_in']['attempts'][] = ['local', $username];

	return [];
}

function basic_auth_login_process($username) {
	$GLOBALS['form_sign_in']['attempts'][] = ['basic', $username];

	return [];
}

function ldap_login_process($username) {
	$GLOBALS['form_sign_in']['attempts'][] = ['ldap', $username];

	return [];
}

function domains_login_process($username) {
	$GLOBALS['form_sign_in']['attempts'][] = ['domains', $username];

	return [];
}

function auth_login_is_valid_domain_realm($realm) {
	return true;
}

function get_template_account($user = '') {
	return 0;
}

function get_guest_account() {
	return 0;
}

function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true, $db_conn = false) {
	return false;
}

function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
	if (strpos($sql, 'INSERT IGNORE INTO user_log') !== false) {
		$GLOBALS['form_sign_in']['user_log'][] = $params;
	}

	return true;
}

foreach (['auth_get_username', 'get_basic_auth_username'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

/**
 * Sets up a request that names an action and carries the fields of the login form.
 */
function form_sign_in_request(?string $method, string $action = 'login', int $auth_method = 1, ?string $realm = null) : void {
	$GLOBALS['form_sign_in'] = [
		'options'  => ['auth_method' => $auth_method, 'path_basic_mapfile' => ''],
		'attempts' => [],
		'user_log' => [],
		'log'      => [],
	];

	if ($method === null) {
		unset($_SERVER['REQUEST_METHOD']);
	} else {
		$_SERVER['REQUEST_METHOD'] = $method;
	}

	$_REQUEST = ['action' => $action, 'login_username' => 'admin', 'login_password' => 'not-the-password', 'realm' => $realm ?? ($auth_method > 2 ? '2' : '0')];
}

/**
 * Runs the part of auth_login.php that decides whether the request is a sign-in attempt.
 *
 * @return array The sign-in functions called, the user log rows, the log lines, the user name
 *               shown in the form, the action the page goes on with, and the error flag.
 */
function form_sign_in_page() : array {
	$GLOBALS['error']     = false;
	$GLOBALS['error_msg'] = '';

	$page = \cacti_fixture_source_block(dirname(__DIR__, 4) . '/auth_login.php', __NAMESPACE__, '/^(\$username = auth_get_username\(\);.*?)^if \(api_plugin_hook_function\(\'custom_login\'/ms');

	return [
		'attempts' => $GLOBALS['form_sign_in']['attempts'],
		'user_log' => $GLOBALS['form_sign_in']['user_log'],
		'log'      => $GLOBALS['form_sign_in']['log'],
		'username' => $page['username'],
		'action'   => get_nfilter_request_var('action'),
		'error'    => (bool) $page['error'],
	];
}

beforeEach(function () : void {
	$this->savedRequest = $_REQUEST;
	$this->savedServer  = $_SERVER;
});

afterEach(function () : void {
	unset($GLOBALS['form_sign_in'], $GLOBALS['error'], $GLOBALS['error_msg']);

	$_REQUEST = $this->savedRequest;
	$_SERVER  = $this->savedServer;
});

describe('the user name of a form sign-in', function () : void {
	test('is read from a POST', function (int $auth_method) : void {
		form_sign_in_request('POST', 'login', $auth_method);

		expect(auth_get_username())->toBe('admin')
			->and(get_nfilter_request_var('action'))->toBe('login');
	})->with(['local' => 1, 'LDAP' => 3, 'multiple domains' => 4]);

	test('is not read from any other method, which only shows the form', function (?string $method, int $auth_method) : void {
		form_sign_in_request($method, 'login', $auth_method);

		expect(auth_get_username())->toBe('')
			->and(get_nfilter_request_var('action'))->toBe('');
	})->with(['GET' => 'GET', 'HEAD' => 'HEAD', 'PUT' => 'PUT', 'lower case' => 'post', 'no method' => null])
		->with(['local' => 1, 'LDAP' => 3, 'multiple domains' => 4]);

	test('is empty when a list is posted in its place', function () : void {
		form_sign_in_request('POST');
		$_REQUEST['login_username'] = ['admin'];

		expect(auth_get_username())->toBe('');
	});

	test('is empty for a posted request that names another action, which keeps its action', function () : void {
		form_sign_in_request('POST', 'logout');

		expect(auth_get_username())->toBe('')
			->and(get_nfilter_request_var('action'))->toBe('logout');
	});
});

describe('the login page', function () : void {
	test('attempts a sign-in from the posted form and records its failure', function (int $auth_method, string $process, ?string $realm = null) : void {
		form_sign_in_request('POST', 'login', $auth_method, $realm);

		$page = form_sign_in_page();

		expect($page['attempts'])->toBe([[$process, 'admin']])
			->and($page['user_log'])->toBe([['admin', 0, '192.0.2.10']])
			->and(implode("\n", $page['log']))->toContain("Login Failed for user 'admin'")
			->and($page['username'])->toBe('admin');
	})->with([
		'local'                         => [1, 'local'],
		'LDAP'                          => [3, 'ldap'],
		'LDAP with the Local realm'     => [3, 'local', '1'],
		'multiple domains'              => [4, 'domains'],
		'multiple domains, Local realm' => [4, 'local', '0'],
	]);

	test('attempts no sign-in, records no failure and logs nothing for a request that is not posted', function (?string $method, int $auth_method) : void {
		form_sign_in_request($method, 'login', $auth_method);

		$page = form_sign_in_page();

		expect($page['attempts'])->toBe([])
			->and($page['user_log'])->toBe([])
			->and($page['log'])->toBe([])
			->and($page['username'])->toBe('')
			->and($page['action'])->toBe('')
			->and($page['error'])->toBeFalse();
	})->with(['GET' => 'GET', 'HEAD' => 'HEAD', 'no method' => null])
		->with(['local' => 1, 'LDAP' => 3, 'multiple domains' => 4]);

	test('attempts no sign-in for a posted request that names another action', function () : void {
		form_sign_in_request('POST', 'logout');

		$page = form_sign_in_page();

		expect($page['attempts'])->toBe([])
			->and($page['user_log'])->toBe([])
			->and($page['log'])->toBe([])
			->and($page['action'])->toBe('logout');
	});
});

describe('Web Basic Authentication', function () : void {
	test('still names its user on a GET', function (string $variable) : void {
		form_sign_in_request('GET', '', 2);
		unset($_REQUEST['login_username'], $_SERVER['REMOTE_USER'], $_SERVER['REDIRECT_REMOTE_USER'], $_SERVER['PHP_AUTH_USER']);

		$_SERVER[$variable] = 'webuser';

		expect(auth_get_username())->toBe('webuser')
			->and(get_nfilter_request_var('action'))->toBe('login');
	})->with(['REMOTE_USER', 'REDIRECT_REMOTE_USER', 'PHP_AUTH_USER']);

	test('still signs in on a GET', function () : void {
		form_sign_in_request('GET', '', 2);
		unset($_SERVER['REDIRECT_REMOTE_USER'], $_SERVER['PHP_AUTH_USER']);

		$_SERVER['REMOTE_USER'] = 'webuser';

		expect(form_sign_in_page()['attempts'])->toBe([['basic', 'webuser']]);
	});

	test('does not take its user from the fields of the login form', function () : void {
		form_sign_in_request('POST', 'login', 2);
		unset($_SERVER['REMOTE_USER'], $_SERVER['REDIRECT_REMOTE_USER'], $_SERVER['PHP_AUTH_USER']);

		expect(auth_get_username())->toBe('');
	});
});
