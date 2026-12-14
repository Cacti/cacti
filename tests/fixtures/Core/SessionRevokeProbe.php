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
 * Runs the unchanged functions that end a session after Logout Everywhere:
 * the reset permissions check of is_realm_allowed() (mode "realm"), the sign
 * in transition (mode "transition") and Clear User Settings (mode "clear").
 * Prints the page output, the session and the statements sent.
 *
 *   php SessionRevokeProbe.php '{"mode":"realm","revoked":"...","auth_time":...}'
 */

namespace CactiSessionRevokeProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('POLLER_VERBOSITY_MEDIUM', 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe']  = array('scenario' => $scenario, 'queries' => array(), 'headers' => array(), 'user_auth' => null, 'result' => null);
$GLOBALS['config'] = array('url_path' => '/cacti/', 'cacti_db_version' => '1.2.30');

foreach (array('auth_session_revoked', 'is_realm_allowed', 'cacti_auth_transition', 'user_copy', 'auth_revoke_user_sessions') as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/lib/user_setting_validation.php', 'cacti_user_is_guest_account', __NAMESPACE__);
\cacti_fixture_source_function($root . '/auth_profile.php', 'api_auth_clear_user_settings', __NAMESPACE__);
\cacti_fixture_source_function($root . '/auth_profile.php', 'api_auth_clear_user_setting', __NAMESPACE__);

/* runs the unchanged revocation block that starts with $anchor in $file, as that page would */
function run_revocation_block($file, $anchor) {
	$source = file_get_contents($file);
	$start  = strpos($source, $anchor);
	$indent = str_repeat("\t", strlen($anchor) - strlen(ltrim($anchor, "\t")));
	$end    = strpos($source, "\n" . $indent . "}\n", $start) + strlen($indent) + 2;

	$slice = tempnam(sys_get_temp_dir(), 'cacti-session-revoke-');

	file_put_contents($slice, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($source, 0, $start), "\n")) . substr($source, $start, $end - $start) . "\n");
	$GLOBALS['cacti_fixture_source_map'][$slice] = realpath($file);

	include $slice;
	unlink($slice);
}

function read_config_option($name) {
	return $name == 'auth_method' ? '1' : '';
}

function is_user_perms_valid($user_id) {
	return false;
}

function db_table_exists($table) {
	return true;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	if (strpos($sql, 'settings_user') !== false) {
		return $GLOBALS['probe']['scenario']['revoked'] ?? '';
	}

	if (strpos($sql, 'SELECT enabled') !== false) {
		return $GLOBALS['probe']['scenario']['enabled'] ?? 'on';
	}

	if (strpos($sql, 'SELECT reset_perms') !== false) {
		return 'new-perms-key';
	}

	return strpos($sql, 'SELECT realm_id') !== false ? 8 : '';
}

function is_page_ajax() {
	return $GLOBALS['probe']['scenario']['ajax'] ?? true;
}

function header($header) {
	$GLOBALS['probe']['headers'][] = $header;
}

function cacti_version_compare($a, $b, $operator) {
	return true;
}

function reset_user_perms($user_id) {
	$GLOBALS['probe']['queries'][] = array('reset_user_perms', array($user_id));
}

function session_id() {
	return 'current-session-id';
}

function compat_password_hash($password, $algo) {
	return 'hash';
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe']['queries'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return true;
}

function get_guest_account() {
	return $GLOBALS['probe']['scenario']['guest'] ?? 0;
}

function is_view_allowed($realm) {
	return true;
}

function isset_request_var($name) {
	return $name == 'tab';
}

function get_nfilter_request_var($name, $default = '') {
	return $name == 'tab' ? 'general' : $default;
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function input_validate_input_number($value) {
}

/* user_copy(): user 3 is the template, user 9 the existing destination */
function db_fetch_row_prepared($sql, $params = array()) {
	/* cacti_auth_transition(): user 7 is enabled and not locked */
	if (strpos($sql, 'SELECT locked, enabled') !== false) {
		return array('locked' => '', 'enabled' => 'on');
	}

	$state = array('locked' => 'on', 'failed_attempts' => 5, 'lastfail' => 100, 'lastlogin' => 100, 'lastchange' => 100, 'password_history' => 'template-hashes');
	$users = array('template' => array('id' => 3, 'username' => 'template') + $state, 'existing' => array('id' => 9, 'username' => 'existing',
		'password' => 'x', 'realm' => 0, 'full_name' => '', 'email_address' => '', 'must_change_password' => '', 'enabled' => 'on',
		'locked' => '', 'failed_attempts' => 1, 'lastfail' => 200, 'lastlogin' => 200, 'lastchange' => 200, 'password_history' => 'own-hashes'));

	return $users[$params[0]] ?? array();
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	if (strpos($sql, 'FROM settings_user') === false) {
		return array();
	}

	$rows = array(
		array('user_id' => 3, 'name' => 'selected_theme', 'value' => 'dark'),
		array('user_id' => 3, 'name' => 'logout_everywhere', 'value' => '1700000000500000'),
	);

	return array_values(array_filter($rows, function ($row) use ($sql, $params) {
		return strpos($sql, 'name != ?') === false || $row['name'] != $params[1];
	}));
}

function sql_save($row, $table, $key = 'id', $autoinc = true) {
	if ($table == 'user_auth') {
		$GLOBALS['probe']['user_auth'] = $row;
	}

	if ($table == 'settings_user') {
		$GLOBALS['probe']['queries'][] = array('sql_save settings_user', array($row['user_id'], $row['name']));
	}

	return $table == 'user_auth' ? $row['id'] : 1;
}

function db_execute($sql) {
}

function api_plugin_hook_function($name, $data = array()) {
	return $data;
}

function auth_clear_session_caches() {
}

function cacti_log($message) {
}

function raise_message($id) {
}

$_SESSION = array('sess_user_id' => 7);

if (isset($scenario['auth_time'])) {
	$_SESSION['sess_auth_time'] = $scenario['auth_time'];
}

ob_start();

register_shutdown_function(static function () : void {
	$output = ob_get_clean();

	print json_encode(array(
		'output'    => $output,
		'session'   => $_SESSION,
		'queries'   => $GLOBALS['probe']['queries'],
		'headers'   => $GLOBALS['probe']['headers'],
		'user_auth' => $GLOBALS['probe']['user_auth'],
		'result'    => $GLOBALS['probe']['result'],
	));
});

switch ($scenario['mode']) {
	case 'realm':
		$GLOBALS['probe']['result'] = is_realm_allowed(8);

		break;
	case 'transition':
		cacti_auth_transition(7);

		break;
	case 'clear':
		api_auth_clear_user_settings();

		break;
	case 'bootstrap':
		/* the revocation check include/auth.php runs on every request, unchanged */
		run_revocation_block($root . '/include/auth.php', "\tif (!empty(\$_SESSION['sess_user_id']) && auth_session_revoked(");

		break;
	case 'changepassword':
		/* the same check auth_changepassword.php runs before its actions */
		run_revocation_block($root . '/auth_changepassword.php', "\t\tif (isset(\$_SESSION['sess_user_id']) && auth_session_revoked(");

		break;
	case 'reset_one':
		$GLOBALS['settings_user'] = array('general' => array('logout_everywhere' => array('default' => '')));

		api_auth_clear_user_setting($scenario['name']);

		break;
	case 'copy':
		user_copy('template', $scenario['to'] ?? 'existing', 0, 0, true);

		break;
	case 'revoke':
		auth_revoke_user_sessions($scenario['user']);

		break;
}
