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
 * user_copy() writes the account row and then rebuilds the account's
 * permissions, realms, settings and group memberships from the template.
 * When the account row cannot be saved there is no account to attach them
 * to, so nothing may be removed from an existing user or written for a
 * missing one.
 */

namespace UserCopySaveFailureTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'user_copy', __NAMESPACE__);

function input_validate_input_number($value, $variable = '') : void {
}

function cacti_sizeof($value) : int {
	return is_countable($value) ? count($value) : 0;
}

function raise_message($id) : void {
}

function compat_password_hash(string $password, string|int $algo, array $options = []) : string {
	return 'hash';
}

function db_fetch_row_prepared($sql, $params = []) {
	return $GLOBALS['user_copy_failure_users'][$params[0]] ?? [];
}

function db_fetch_assoc_prepared($sql, $params = []) : array {
	// the template has one row in every table that is copied
	return [['user_id' => 3, 'item_id' => 1, 'type' => 1, 'realm_id' => 1, 'name' => 'n', 'value' => 'v', 'graph_tree_item_id' => 1, 'status' => 0, 'group_id' => 4]];
}

function db_execute_prepared($sql, $params = []) : bool {
	$GLOBALS['user_copy_failure_writes'][] = $sql;

	return true;
}

function db_execute($sql) : bool {
	$GLOBALS['user_copy_failure_writes'][] = $sql;

	return true;
}

function sql_save($row, $table, $keys = 'id', $autoinc = true) {
	if ($table == 'user_auth') {
		return $GLOBALS['user_copy_failure_result'];
	}

	$GLOBALS['user_copy_failure_writes'][] = 'save ' . $table;

	return 1;
}

function api_plugin_hook_function($name, $data = []) {
	$GLOBALS['user_copy_failure_writes'][] = 'hook ' . $name;

	return $data;
}

function reset_user_perms($id) : void {
	$GLOBALS['user_copy_failure_writes'][] = 'reset';
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('user_copy_failure_result', 'user_copy_failure_users', 'user_copy_failure_writes');
});

beforeEach(function () : void {
	$GLOBALS['user_copy_failure_users'] = [
		'template' => ['id' => 3, 'username' => 'template', 'realm' => 0, 'password' => 't', 'enabled' => 'on', 'email_address' => ''],
		'existing' => [
			'id'                   => 7,
			'username'             => 'existing',
			'password'             => 'x',
			'realm'                => 0,
			'full_name'            => '',
			'email_address'        => '',
			'must_change_password' => '',
			'enabled'              => 'on',
		],
	];
	$GLOBALS['user_copy_failure_writes'] = [];
});

// sql_save() answers false, or the '0' it was given when no id was assigned
test('an existing user keeps its permissions when its row cannot be saved', function (mixed $result) : void {
	$GLOBALS['user_copy_failure_result'] = $result;

	expect(user_copy('template', 'existing', 0, 0, true))->toBeFalse()
		->and($GLOBALS['user_copy_failure_writes'])->toBe([]);
})->with([false, '0']);

test('nothing is written for a new user whose row cannot be saved', function (mixed $result) : void {
	$GLOBALS['user_copy_failure_result'] = $result;

	expect(user_copy('template', 'fresh', 0, 0, false))->toBeFalse()
		->and($GLOBALS['user_copy_failure_writes'])->toBe([]);
})->with([false, '0']);

afterEach(function () : void {
	$this->restoreGlobals();
});
