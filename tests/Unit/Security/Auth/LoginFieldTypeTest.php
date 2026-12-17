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
 * page must treat it as an empty credential and answer with its usual failure.
 */

namespace LoginFieldTypeTest;

require_once dirname(__DIR__, 4) . '/include/global_constants.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'auth_get_username', __NAMESPACE__);

function read_config_option(string $name) : mixed {
	return AUTH_METHOD_CACTI;
}

function gnrv(string $name, mixed $default = '') : mixed {
	return ['action' => 'login', 'login_username' => $GLOBALS['login_field_username']][$name] ?? $default;
}

function sanitize_search_string(string $string) : string {
	return $string;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('login_field_username');
});

test('a username posted as a list is read as empty', function () : void {
	$GLOBALS['login_field_username'] = ['alice'];

	expect(auth_get_username())->toBe('');
});

test('a username posted as text is unchanged', function () : void {
	$GLOBALS['login_field_username'] = 'alice';

	expect(auth_get_username())->toBe('alice');
});

test('a password posted as a list gets the normal login failure', function (string $mode) : void {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Fixtures/LoginThrottleProbe.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0);

	$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

	expect($result['error'])->toBeTrue()
		->and($result['redirected'])->toBeFalse()
		->and($result['session_user'])->toBeNull()
		->and($result['hash_checks'])->toBe([]);
})->with(['login-list-password', 'login-held-list-password']);

test('a realm posted as a list is read as the local realm', function (string $password, ?int $session_user) : void {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', dirname(__DIR__, 3) . '/Fixtures/LoginThrottleProbe.php', 'login-dropdown-list-realm', '192.0.2.10', $password], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);
	$errors  = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0)
		->and($errors)->toBe('');

	$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

	expect($result['session_user'])->toBe($session_user)
		->and($result['credential_checks'])->toBe(1);
})->with([['secret', 7], ['wrong', null]]);

afterEach(function () : void {
	$this->restoreGlobals();
});
