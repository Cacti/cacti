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
 * A login field can be posted as a list instead of a text value. The login
 * page must treat it as an empty credential, or as the local realm, and
 * answer with its usual failure.
 */

namespace LoginFieldTypeTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'auth_get_username', __NAMESPACE__);

beforeEach(function () : void {
	// the login form is posted
	$this->savedMethod         = $_SERVER['REQUEST_METHOD'] ?? null;
	$_SERVER['REQUEST_METHOD'] = 'POST';
});

afterEach(function () : void {
	if ($this->savedMethod === null) {
		unset($_SERVER['REQUEST_METHOD']);
	} else {
		$_SERVER['REQUEST_METHOD'] = $this->savedMethod;
	}
});

function read_config_option(string $name) : mixed {
	return 1;
}

function get_nfilter_request_var(string $name, mixed $default = '') : mixed {
	return $GLOBALS['login_fields'][$name] ?? $default;
}

function set_request_var(string $name, mixed $value) : void {
	$GLOBALS['login_fields'][$name] = $value;
}

function get_cacti_version() : string {
	return '1.2.x';
}

/**
 * Run the start of auth_login.php, which reads the login fields.
 *
 * @param array<string, mixed> $fields The fields of the request.
 *
 * @return array The user name, password and realm the page goes on with.
 */
function login_fields_read(array $fields) : array {
	$GLOBALS['login_fields'] = ['action' => 'login'] + $fields;

	$page = cacti_fixture_source_block(dirname(__DIR__, 4) . '/auth_login.php', __NAMESPACE__, '/^(\$username = auth_get_username\(\);.*?)^\/\* global variables for exception handling/ms');

	return [$page['username'], get_nfilter_request_var('login_password'), $page['frv_realm']];
}

test('fields posted as a list are read as empty', function () : void {
	expect(login_fields_read(['login_username' => ['alice'], 'login_password' => ['secret'], 'realm' => ['2']]))->toBe(['', '', 0]);
});

test('fields posted as text are unchanged', function () : void {
	expect(login_fields_read(['login_username' => 'alice', 'login_password' => ' secret ', 'realm' => '2']))->toBe(['alice', ' secret ', '2'])
		->and(login_fields_read([]))->toBe(['', '', 0]);
});
