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
 * The login form posts the user name and password with the session token.
 * auth_get_username() reads the form fields from a POST only; any other
 * request that names the login action is shown the form. Web Basic
 * Authentication, which the web server checks, is not a form sign-in.
 *
 * The checked-in function runs in the unit runtime.
 */

require_once dirname(__DIR__, 4) . '/lib/auth.php';

/**
 * Sets one option in the command line option cache read_config_option() uses.
 */
function form_sign_in_option(string $name, mixed $value) : void {
	$GLOBALS['config']['config_options_array'][$name] = $value;
}

function form_sign_in_request(?string $method, string $action = 'login', int $auth_method = AUTH_METHOD_CACTI) : void {
	form_sign_in_option('auth_method', $auth_method);

	if ($method === null) {
		unset($_SERVER['REQUEST_METHOD']);
	} else {
		$_SERVER['REQUEST_METHOD'] = $method;
	}

	srv('action', $action);
	srv('login_username', 'admin');
}

beforeEach(function () : void {
	$this->savedOptions = $GLOBALS['config']['config_options_array'] ?? [];
	$this->savedRequest = $_REQUEST;
	$this->savedServer  = $_SERVER;
});

afterEach(function () : void {
	unsrv('action');
	unsrv('login_username');

	$GLOBALS['config']['config_options_array'] = $this->savedOptions;
	$_REQUEST                                  = $this->savedRequest;
	$_SERVER                                   = $this->savedServer;
});

describe('a form sign-in', function () : void {
	test('is read from a POST', function (int $auth_method) : void {
		form_sign_in_request('POST', 'login', $auth_method);

		expect(auth_get_username())->toBe('admin')
			->and(gnrv('action'))->toBe('login');
	})->with(['local' => AUTH_METHOD_CACTI, 'LDAP' => AUTH_METHOD_LDAP, 'sign-in providers' => AUTH_METHOD_PROVIDERS]);

	test('named by any other method names no user and only shows the form', function (?string $method) : void {
		form_sign_in_request($method);

		expect(auth_get_username())->toBe('')
			->and(gnrv('action'))->toBe('');
	})->with(['GET' => 'GET', 'HEAD' => 'HEAD', 'PUT' => 'PUT', 'lower case' => 'post', 'no method' => null]);

	test('posted with a list in place of the user name names no user', function () : void {
		form_sign_in_request('POST');
		srv('login_username', ['admin']);

		expect(auth_get_username())->toBe('');
	});
});

test('a posted request that names another action names no user and keeps its action', function () : void {
	form_sign_in_request('POST', 'logout');

	expect(auth_get_username())->toBe('')
		->and(gnrv('action'))->toBe('logout');
});

test('Web Basic Authentication still signs in on a GET', function () : void {
	form_sign_in_option('path_basic_mapfile', '');
	form_sign_in_request('GET', '', AUTH_METHOD_BASIC);

	$_SERVER['REMOTE_USER'] = 'webuser';

	expect(auth_get_username())->toBe('webuser')
		->and(gnrv('action'))->toBe('login');
});
