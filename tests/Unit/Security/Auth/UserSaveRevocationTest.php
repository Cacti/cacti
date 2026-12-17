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
 * When User Management stores a new password for an account, that account's
 * existing sessions and remember-me tokens are removed once the password is
 * saved.  An administrator changing their own password keeps the session the
 * change was made from.  The unchanged form_save() from user_admin.php runs
 * against stubs that record the statements it issues.
 */

namespace CactiUserSaveRevocationFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['revocation'] = [];

function csrf_require_post() {
}

function isrv($name) {
	return isset($GLOBALS['revocation']['request'][$name]);
}

function gnrv($name, $default = '') {
	return isset($GLOBALS['revocation']['request'][$name]) ? $GLOBALS['revocation']['request'][$name] : $default;
}

function gfrv($name) {
	return gnrv($name);
}

function grv($name, $default = '') {
	return gnrv($name, $default);
}

function get_nfilter_request_var($name, $default = '') {
	return gnrv($name, $default);
}

function db_fetch_row_prepared($sql, $params = []) {
	if (strpos($sql, 'username, enabled, locked') !== false) {
		return ['username' => 'u1', 'enabled' => 'on', 'locked' => ''];
	}

	// the duplicate username check
	return isset($GLOBALS['revocation']['duplicate']) ? $GLOBALS['revocation']['duplicate'] : [];
}

function db_fetch_cell_prepared($sql, $params = []) {
	if (strpos($sql, 'SELECT password_history') !== false) {
		return '-1';
	}

	return strpos($sql, 'SELECT password') !== false ? 'stored-hash' : 'u1';
}

function db_execute_prepared($sql, $params = []) {
	$GLOBALS['revocation']['sql'][] = [preg_replace('/\s+/', ' ', trim($sql)), $params];

	return true;
}

function secpass_check_pass($password) {
	return $password === 'weak' ? 'Password is too weak' : 'ok';
}

function compat_password_hash($password, $algo, $options = []) {
	return 'hash-of-' . $password;
}

function form_input_validate($value, $name, $regex, $allow_nulls, $error) {
	return $value;
}

function read_config_option($name) {
	return $name === 'admin_user' ? 1 : '';
}

function is_template_account($id) {
	return false;
}

function api_plugin_hook_function($name, $data = []) {
	return $data;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['revocation']['messages'][] = $id;
}

function is_error_message() {
	return !empty($_SESSION['sess_error_fields']);
}

function sql_save($save, $table) {
	$GLOBALS['revocation']['saved'] = $save;

	return $GLOBALS['revocation']['save_result'];
}

function log_user_action($username, $action) {
}

function header($header) {
}

function session_id() {
	return 'current-session';
}

beforeAll(function () : void {
	// Start request coverage before the source slice loads so its lines are credited to user_admin.php.
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/user_admin.php', 'form_save', __NAMESPACE__);
});

/** Statements that remove sessions, as [sql, params] pairs. */
function session_deletes() {
	return array_values(array_filter($GLOBALS['revocation']['sql'], function ($statement) {
		return strpos($statement[0], 'DELETE FROM sessions') === 0;
	}));
}

function save_user(array $request, $signed_in_as = 1) {
	$GLOBALS['revocation']['request'] = $request + [
		'save_component_user' => '1', 'id' => '4', 'realm' => '0', 'username' => 'u1', 'full_name' => 'User One',
		'password'            => '', 'password_confirm' => '', 'enabled' => 'on', 'login_opts' => '1', 'password_change' => 'on',
	];
	$GLOBALS['revocation']['sql']      = [];
	$GLOBALS['revocation']['messages'] = [];
	unset($GLOBALS['revocation']['saved']);
	$_SESSION['sess_user_id']          = $signed_in_as;
	$_SESSION['sess_error_fields']     = [];

	form_save();
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('revocation');
});

beforeEach(function () {
	$GLOBALS['revocation'] = ['save_result' => 4, 'sql' => [], 'messages' => []];
});

afterEach(function () {
	unset($_SESSION['sess_user_id'], $_SESSION['sess_error_fields']);
});

test('a stored password change removes the account\'s sessions and tokens', function () {
	save_user(['password' => 'New-pw-1', 'password_confirm' => 'New-pw-1']);

	$statements = array_column($GLOBALS['revocation']['sql'], 1, 0);

	expect(session_deletes())->toBe([['DELETE FROM sessions WHERE user_id = ?', [4]]])
		->and($statements)->toHaveKey('DELETE FROM user_auth_cache WHERE user_id = ?');
});

test('a save that leaves the password alone removes no session', function () {
	save_user([]);

	expect($GLOBALS['revocation']['saved']['password'])->toBe('stored-hash')
		->and(session_deletes())->toBe([]);
});

test('a password change that is not stored removes nothing', function () {
	save_user(['password' => 'New-pw-1', 'password_confirm' => 'different']);

	expect($GLOBALS['revocation']['sql'])->toBe([]);

	$GLOBALS['revocation']['save_result'] = 0;
	save_user(['password' => 'New-pw-1', 'password_confirm' => 'New-pw-1']);

	expect($GLOBALS['revocation']['sql'])->toBe([]);
});

test('an administrator changing their own password keeps the current session', function () {
	save_user(['password' => 'New-pw-1', 'password_confirm' => 'New-pw-1'], 4);

	expect(session_deletes())->toBe([['DELETE FROM sessions WHERE user_id = ? AND id != ?', [4, 'current-session']]]);
});

test('a refused save neither stores the account nor removes a session', function ($request) {
	$GLOBALS['revocation']['duplicate'] = isset($request['duplicate']) ? ['id' => 9] : [];

	save_user($request + ['must_change_password' => 'on', 'enabled' => '']);

	expect($GLOBALS['revocation'])->not->toHaveKey('saved')
		->and($GLOBALS['revocation']['sql'])->toBe([]);
})->with([
	'passwords differ'       => [['password' => 'New-pw-1', 'password_confirm' => 'different']],
	'only confirm is filled' => [['password' => '', 'password_confirm' => 'New-pw-1']],
	'password policy'        => [['password' => 'weak', 'password_confirm' => 'weak']],
	'duplicate username'     => [['duplicate' => true]],
	'change not permitted'   => [['password_change' => '']],
]);

test('a stored forced change or disabled account removes the sessions and tokens', function ($request) {
	save_user($request);

	expect(session_deletes())->toContain(['DELETE FROM sessions WHERE user_id = ?', [4]])
		->and(array_column($GLOBALS['revocation']['sql'], 1, 0))->toHaveKey('DELETE FROM user_auth_cache WHERE user_id = ?');
})->with([
	'must change password' => [['must_change_password' => 'on']],
	'disabled'             => [['enabled' => '']],
]);

test('a user of another realm can be saved without the disabled Change Password box', function () {
	save_user(['realm' => '3', 'must_change_password' => 'on', 'password_change' => '']);

	expect($GLOBALS['revocation']['messages'])->toBe([1])
		->and($GLOBALS['revocation']['saved']['realm'])->toBe('3')
		->and($GLOBALS['revocation']['saved']['must_change_password'])->toBe('')
		->and(session_deletes())->toBe([]);
});

test('a refused save keeps the chosen realm for the form', function () {
	$GLOBALS['revocation']['duplicate'] = ['id' => 9];

	save_user(['realm' => '3']);

	expect($_SESSION['sess_field_values']['realm'])->toBe('3');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
