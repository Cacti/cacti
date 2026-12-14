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

namespace CactiUserPasswordRevocationFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['revocation'] = array();

function csrf_require_post() {
}

function isset_request_var($name) {
	return isset($GLOBALS['revocation']['request'][$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return isset($GLOBALS['revocation']['request'][$name]) ? $GLOBALS['revocation']['request'][$name] : $default;
}

function get_filter_request_var($name) {
	return get_nfilter_request_var($name);
}

function get_request_var($name, $default = '') {
	return get_nfilter_request_var($name, $default);
}

function db_fetch_row_prepared($sql, $params = array()) {
	if (strpos($sql, 'username, enabled, locked') !== false) {
		return array('username' => 'u1', 'enabled' => 'on', 'locked' => '');
	}

	// the duplicate username check
	return isset($GLOBALS['revocation']['duplicate']) ? $GLOBALS['revocation']['duplicate'] : array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	if (strpos($sql, 'SELECT password_history') !== false) {
		return '-1';
	}

	return strpos($sql, 'SELECT password') !== false ? 'stored-hash' : 'u1';
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['revocation']['sql'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return true;
}

function secpass_check_pass($password) {
	return $password === 'weak' ? 'Password is too weak' : 'ok';
}

function compat_password_hash($password, $algo, $options = array()) {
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

function api_plugin_hook_function($name, $data = array()) {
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

function reset_user_perms($user_id) {
}

function header($header) {
}

function session_id() {
	return 'current-session';
}

if (!function_exists(__NAMESPACE__ . '\\form_save')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/user_admin.php', 'form_save', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'auth_revoke_user_sessions', __NAMESPACE__);
}

/** Statements that remove sessions, as array(sql, params) pairs. */
function session_deletes() {
	return array_values(array_filter($GLOBALS['revocation']['sql'], function ($statement) {
		return strpos($statement[0], 'DELETE FROM sessions') === 0;
	}));
}

function save_user(array $request, $signed_in_as = 1) {
	$GLOBALS['revocation']['request'] = $request + array(
		'save_component_user' => '1', 'id' => '4', 'realm' => '0', 'username' => 'u1', 'full_name' => 'User One',
		'password' => '', 'password_confirm' => '', 'enabled' => 'on', 'login_opts' => '1', 'password_change' => 'on',
	);
	$GLOBALS['revocation']['sql']      = array();
	$GLOBALS['revocation']['messages'] = array();
	unset($GLOBALS['revocation']['saved']);
	$_SESSION['sess_user_id']          = $signed_in_as;
	$_SESSION['sess_error_fields']     = array();

	form_save();
}

beforeEach(function () {
	$GLOBALS['revocation'] = array('save_result' => 4, 'sql' => array(), 'messages' => array());
});

afterEach(function () {
	unset($_SESSION['sess_user_id'], $_SESSION['sess_error_fields'], $_SESSION['sess_auth_time'], $_SESSION['sess_user_perms_key']);
});

test('a stored password change removes the account\'s sessions and tokens', function () {
	save_user(array('password' => 'New-pw-1', 'password_confirm' => 'New-pw-1'));

	$statements = array_column($GLOBALS['revocation']['sql'], 1, 0);

	expect(session_deletes())->toBe(array(array('DELETE FROM sessions WHERE user_id = ? AND id != ?', array(4, ''))))
		->and($statements)->toHaveKey('REPLACE INTO settings_user (user_id, name, value) VALUES (?, ?, ?)')
		->and($statements)->toHaveKey('DELETE FROM user_auth_cache WHERE user_id = ?');
});

test('a save that leaves the password alone removes no session', function () {
	save_user(array());

	expect($GLOBALS['revocation']['saved']['password'])->toBe('stored-hash')
		->and(session_deletes())->toBe(array());
});

test('a password change that is not stored removes nothing', function () {
	save_user(array('password' => 'New-pw-1', 'password_confirm' => 'different'));

	expect($GLOBALS['revocation']['sql'])->toBe(array());

	$GLOBALS['revocation']['save_result'] = 0;
	save_user(array('password' => 'New-pw-1', 'password_confirm' => 'New-pw-1'));

	expect($GLOBALS['revocation']['sql'])->toBe(array());
});

test('an administrator changing their own password keeps the current session', function () {
	save_user(array('password' => 'New-pw-1', 'password_confirm' => 'New-pw-1'), 4);

	expect(session_deletes())->toBe(array(array('DELETE FROM sessions WHERE user_id = ? AND id != ?', array(4, 'current-session'))));
});

test('a refused save neither stores the account nor removes a session', function ($request) {
	$GLOBALS['revocation']['duplicate'] = isset($request['duplicate']) ? array('id' => 9) : array();

	save_user($request + array('must_change_password' => 'on', 'enabled' => ''));

	expect($GLOBALS['revocation'])->not->toHaveKey('saved')
		->and($GLOBALS['revocation']['sql'])->toBe(array());
})->with(array(
	'passwords differ'       => array(array('password' => 'New-pw-1', 'password_confirm' => 'different')),
	'only confirm is filled' => array(array('password' => '', 'password_confirm' => 'New-pw-1')),
	'password policy'        => array(array('password' => 'weak', 'password_confirm' => 'weak')),
	'duplicate username'     => array(array('duplicate' => true)),
));

test('a stored forced change or disabled account removes the sessions and tokens', function ($request) {
	save_user($request);

	expect(session_deletes())->toContain(array('DELETE FROM sessions WHERE user_id = ?', array(4)))
		->and(array_column($GLOBALS['revocation']['sql'], 1, 0))->toHaveKey('DELETE FROM user_auth_cache WHERE user_id = ?');
})->with(array(
	'must change password' => array(array('must_change_password' => 'on')),
	'disabled'             => array(array('enabled' => '')),
));

test('a user of another realm can be saved without the disabled Change Password box', function () {
	save_user(array('realm' => '3', 'must_change_password' => 'on', 'password_change' => ''));

	expect($GLOBALS['revocation']['messages'])->toBe(array(1))
		->and($GLOBALS['revocation']['saved']['realm'])->toBe('3')
		->and($GLOBALS['revocation']['saved']['must_change_password'])->toBe('')
		->and(session_deletes())->toBe(array());
});

test('a refused save keeps the chosen realm for the form', function () {
	$GLOBALS['revocation']['duplicate'] = array('id' => 9);

	save_user(array('realm' => '3'));

	expect($_SESSION['sess_field_values']['realm'])->toBe('3');
});
