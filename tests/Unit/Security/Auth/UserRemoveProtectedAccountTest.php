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
 * The template and guest accounts are in use by the login process and cannot
 * be removed. Whether an account is protected depends on the account alone,
 * not on any other field in the request.
 */

namespace UserRemoveProtectedAccountTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

// a helper that is left out would be taken from the real library once another test has loaded it
preg_match_all('/^function (user_remove\w*)\(/m', (string) file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php'), $user_remove_functions);

foreach ($user_remove_functions[1] as $user_remove_function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $user_remove_function, __NAMESPACE__);
}

function input_validate_input_number(mixed $value, string $name = '') : void {
}

function gnrv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['user_remove_request'][$name] ?? $default;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return [3 => 'guest', 60 => 'template', 61 => 'plain'][$params[0]] ?? false;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['user_remove_writes'][] = $params;

	return true;
}

function is_template_account(null|int|string $user_id) : bool {
	return $user_id === 60;
}

function get_guest_account() : int {
	return 3;
}

function raise_message(mixed $id) : void {
	$GLOBALS['user_remove_messages'][] = $id;
}

function api_plugin_hook_function(string $name, mixed $parameter = null) : mixed {
	return $parameter;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('user_remove_messages', 'user_remove_request', 'user_remove_writes');
});

beforeEach(function () : void {
	$GLOBALS['user_remove_request']  = [];
	$GLOBALS['user_remove_writes']   = [];
	$GLOBALS['user_remove_messages'] = [];
});

test('a protected account is kept whatever the request contains', function (int $user_id, array $request) : void {
	$GLOBALS['user_remove_request'] = $request;

	user_remove($user_id);

	expect($GLOBALS['user_remove_writes'])->toBe([])
		->and($GLOBALS['user_remove_messages'])->toBe([21]);
})->with([
	'guest'                        => [3, []],
	'guest with its user name'     => [3, ['username' => 'guest']],
	'template'                     => [60, []],
	'template with its user name'  => [60, ['username' => 'template']],
]);

test('an ordinary account is removed', function () : void {
	user_remove(61);

	expect($GLOBALS['user_remove_messages'])->toBe([])
		->and($GLOBALS['user_remove_writes'])->not->toBe([])
		->and(array_unique(array_merge(...$GLOBALS['user_remove_writes'])))->toBe([61]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
