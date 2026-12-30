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
 * Runs the unchanged form_save() of user_admin.php, the lockout functions of
 * lib/auth.php, secpass_login_process() included, against one user_auth row in SQLite,
 * whose password is 'right', and prints the outcome of each sign-in, the log of the
 * last one and the row left behind.
 *
 *   php AdministratorLockProbe.php '{"user":{...},"options":{...},"steps":[["lock"],["wait",3600],["signin","right"]]}'
 *
 * Steps: lock, unlock and save (an administrator saves the User Management form
 * with Locked set, cleared or as stored), wait (seconds pass), signin (password),
 * signin-during-lock and signin-during-lockout (an administrator, or two wrong
 * passwords, lock the account while the password is being checked),
 * directory-failure (an LDAP or domain sign-in fails), enable, save-during-unlock
 * (Auto Unlock clears the lock while the form is being saved), open and submit (an
 * administrator opens the form, and saves it later), clear-at-lock and
 * signin-at-lock (Auto Unlock, or a sign-in that succeeds, clears the failed
 * sign-ins just before or after the statement that locks the account).
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

foreach (['auth_checkclear_lockout', 'auth_process_lockout_check', 'auth_process_lockout', 'secpass_login_process'] as $function) {
	cacti_fixture_source_function($root . '/lib/auth.php', $function, '');
}

cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', '');
cacti_fixture_source_function($root . '/user_admin.php', 'form_save', '');

$scenario = json_decode($argv[1], true, 8, JSON_THROW_ON_ERROR);
$options  = $scenario['options'] + ['secpass_lockfailed' => '3', 'secpass_unlocktime' => '30'];
$user     = $scenario['user'] + ['id' => 7, 'username' => 'operator', 'password' => 'hash:right', 'realm' => 0, 'enabled' => 'on', 'password_change' => 'on', 'locked' => '', 'failed_attempts' => 0, 'lastfail' => 0];
$request  = [];
$during   = null;
$at_save  = null;
$at_lock  = [];
$opened   = [];
$log      = [];

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, password TEXT, realm INTEGER, full_name TEXT, email_address TEXT,
	must_change_password TEXT, password_change TEXT, show_tree TEXT, show_list TEXT, show_preview TEXT, graph_settings TEXT, login_opts INTEGER,
	password_history TEXT, enabled TEXT, lastlogin INTEGER, reset_perms INTEGER, locked TEXT NOT NULL DEFAULT '',
	failed_attempts INTEGER NOT NULL DEFAULT 0, lastfail INTEGER NOT NULL DEFAULT 0)");
$pdo->prepare('INSERT INTO user_auth (' . implode(', ', array_keys($user)) . ') VALUES (?' . str_repeat(', ?', count($user) - 1) . ')')->execute(array_values($user));

function probe_query(string $sql, array $params) : PDOStatement {
	$statement = $GLOBALS['pdo']->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function db_fetch_row_prepared($sql, $params = []) {
	return probe_query($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: [];
}

function db_fetch_cell_prepared($sql, $params = []) {
	return probe_query($sql, $params)->fetchColumn();
}

function db_execute_prepared($sql, $params = []) {
	// the session, token and log tables are not part of this fixture
	// a request run in a fiber waits just before it clears the failed sign-ins
	if (Fiber::getCurrent() !== null && str_contains($sql, 'failed_attempts = 0')) {
		Fiber::suspend();
	}

	$locks = str_contains($sql, "SET `locked` = 'on'");

	if ($locks && isset($GLOBALS['at_lock']['before'])) {
		$GLOBALS['at_lock']['before']->resume();
	}

	$result = str_starts_with($sql, 'DELETE FROM') || str_starts_with($sql, 'INSERT IGNORE INTO user_log') || probe_query($sql, $params) instanceof PDOStatement;

	if ($locks && isset($GLOBALS['at_lock']['after'])) {
		$GLOBALS['at_lock']['after']->resume();
	}

	return $result;
}

function db_column_exists($table, $column) {
	return true;
}

function sql_save($save, $table) {
	$id = $save['id'];
	unset($save['id']);
	probe_query("UPDATE $table SET `" . implode('` = ?, `', array_keys($save)) . '` = ? WHERE id = ?', [...array_values($save), $id]);

	return $id;
}

function read_config_option($name) {
	return $GLOBALS['options'][$name] ?? '';
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['request'][$name] ?? $default;
}

function get_filter_request_var($name) {
	return get_nfilter_request_var($name);
}

function csrf_require_post() {
}

function auth_revoke_user_sessions($user_id) {
	$GLOBALS['log'][] = 'sessions ended';
}

function isset_request_var($name) {
	return isset($GLOBALS['request'][$name]);
}

function form_input_validate($value, ...$args) {
	return $value;
}

function is_template_account($id) {
	return false;
}

function is_error_message() {
	return false;
}

function api_plugin_hook_function($name, $data = false) {
	// what another request does while the form is being saved
	if ($GLOBALS['at_save'] !== null) {
		$GLOBALS['at_save']();
		$GLOBALS['at_save'] = null;
	}

	return $data;
}

function raise_message(...$args) {
}

function log_user_action($username, $action) {
	$GLOBALS['log'][] = "$username: $action";
}

function reset_user_perms($id) {
}

function cacti_log($message, ...$args) {
	$GLOBALS['log'][] = $message;
}

function get_client_addr() {
	return '192.0.2.10';
}

function __($text, ...$args) {
	return $text;
}

function compat_password_verify($password, $hash) {
	// what another request does while this one checks the password
	if ($GLOBALS['during'] !== null) {
		$GLOBALS['during']();
		$GLOBALS['during'] = null;
	}

	return $hash === 'hash:' . $password;
}

/** The fields the User Management form shows for the account. */
function probe_admin_open() : array {
	$row = db_fetch_row_prepared('SELECT id, username, realm, enabled, locked FROM user_auth WHERE id = 7');

	return ['save_component_user' => '1', 'password' => '', 'password_confirm' => '', 'locked_shown' => $row['locked']] + $row;
}

/** An administrator saves the form with some fields changed; a field set to null is not submitted. */
function probe_admin_save(array $form, array $changes = []) : void {
	$GLOBALS['request'] = array_filter($changes + $form, static fn ($value) => $value !== null);
	form_save();
}

$signins = [];

foreach ($scenario['steps'] as $step) {
	switch ($step[0]) {
		case 'lock':
			probe_admin_save(probe_admin_open(), ['locked' => 'on']);

			break;
		case 'unlock':
			probe_admin_save(probe_admin_open(), ['locked' => '']);

			break;
		case 'save':
			probe_admin_save(probe_admin_open());

			break;
		case 'save-during-unlock':
			$at_save = static fn () => auth_checkclear_lockout('operator', 0);
			probe_admin_save(probe_admin_open());

			break;
		case 'open':
			$opened = probe_admin_open();

			break;
		case 'submit':
			$log = [];
			probe_admin_save($opened, $step[1]);

			break;
		case 'wait':
			$pdo->exec('UPDATE user_auth SET lastfail = lastfail - ' . (int) $step[1] . ' WHERE lastfail > 0');

			break;
		case 'enable':
			$pdo->exec("UPDATE user_auth SET enabled = 'on'");

			break;
		case 'directory-failure':
			auth_process_lockout('operator', 0);

			break;
		case 'signin':
		case 'signin-during-lock':
		case 'signin-during-lockout':
			if ($step[0] === 'signin-during-lock') {
				$during = static fn () => probe_admin_save(probe_admin_open(), ['locked' => 'on']);
			} elseif ($step[0] === 'signin-during-lockout') {
				$during = static function () {
					auth_process_lockout('operator', 0);
					auth_process_lockout('operator', 0);
				};
			}

			$log       = [];
			$error     = false;
			$error_msg = '';
			$request   = ['login_password' => $step[1]];
			$signins[] = secpass_login_process('operator') !== [];

			break;
		case 'clear-at-lock':
			$other = new Fiber(static fn () => auth_checkclear_lockout('operator', 0));
			$other->start();
			$log     = [];
			$at_lock = [$step[1] => $other];
			auth_process_lockout('operator', 0);
			$at_lock = [];

			break;
		case 'signin-at-lock':
			$request = ['login_password' => 'right'];
			$other   = new Fiber(static fn () => secpass_login_process('operator'));
			$other->start();
			$log     = [];
			$at_lock = [$step[1] => $other];
			auth_process_lockout('operator', 0);
			$at_lock = [];

			break;
		default:
			throw new InvalidArgumentException('Unknown step ' . $step[0]);
	}
}

print json_encode(['signins' => $signins, 'log' => implode("\n", $log)] + db_fetch_row_prepared('SELECT locked, failed_attempts, lastfail FROM user_auth WHERE id = 7'), JSON_THROW_ON_ERROR) . "\n";
