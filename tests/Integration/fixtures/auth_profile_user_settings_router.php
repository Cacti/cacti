<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Built-in PHP server router for end-to-end HTTP testing of auth_profile.php's
 * update_data flow against the real include/global_settings.php definitions,
 * lib/user_setting_validation.php validators, and a SQLite PDO database.
 */

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);
	exit;
}

$request_path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);

if ($request_path !== '/auth_profile.php') {
	http_response_code(404);
	exit;
}

$root    = dirname(__DIR__, 3);
$db_path = getenv('CACTI_USER_SETTINGS_E2E_DB');
$docroot = getenv('CACTI_USER_SETTINGS_E2E_DOCROOT');

if (!is_string($db_path) || $db_path === '' || !is_string($docroot) || !is_dir($docroot)) {
	http_response_code(500);
	print 'Missing E2E harness environment';
	exit;
}

$pdo = new PDO('sqlite:' . $db_path);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['cacti_e2e_pdo']                  = $pdo;
$GLOBALS['cacti_test_is_web']              = true;
$GLOBALS['cacti_e2e_guest_account']        = isset($_SERVER['HTTP_X_TEST_GUEST_ACCOUNT']) ? (int) $_SERVER['HTTP_X_TEST_GUEST_ACCOUNT'] : 0;
$GLOBALS['cacti_e2e_allow_graph_settings'] = !isset($_SERVER['HTTP_X_TEST_ALLOW_GRAPH_SETTINGS']) || $_SERVER['HTTP_X_TEST_ALLOW_GRAPH_SETTINGS'] !== '0';

$_SESSION = array(
	'sess_user_id'           => isset($_SERVER['HTTP_X_TEST_USER_ID']) ? (int) $_SERVER['HTTP_X_TEST_USER_ID'] : 0,
	'sess_user_config_array' => array('cached' => true),
	'selected_theme'         => 'modern',
	'sess_user_language'     => 'en-US',
);

function db_execute_prepared($sql, $params = array()) {
	$stmt = $GLOBALS['cacti_e2e_pdo']->prepare($sql);
	$stmt->execute(array_values($params));

	return true;
}

function is_view_allowed($realm) {
	if ($realm === 'graph_settings') {
		return (bool) $GLOBALS['cacti_e2e_allow_graph_settings'];
	}

	return true;
}

function get_guest_account() {
	return $GLOBALS['cacti_e2e_guest_account'];
}

function set_default_action($default = '') {
	if (!isset($_REQUEST['action'])) {
		$_REQUEST['action'] = $default;
	}
}

function isset_request_var($name) {
	return isset($_POST[$name]) || isset($_GET[$name]) || isset($_REQUEST[$name]);
}

function get_request_var($name, $default = '') {
	if (isset($_POST[$name])) {
		return $_POST[$name];
	}

	if (isset($_GET[$name])) {
		return $_GET[$name];
	}

	return isset($_REQUEST[$name]) ? $_REQUEST[$name] : $default;
}

function get_nfilter_request_var($name, $default = '') {
	return get_request_var($name, $default);
}

function kill_session_var($var_name) {
	unset($_SESSION[$var_name]);
}

require_once $root . '/tests/Helpers/SourceSlice.php';
cacti_fixture_source_function($root . '/include/csrf.php', 'csrf_require_post', '');
cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_user_setting_value_allowed', '');

require $root . '/tests/fixtures/Core/UserSettingsGlobalBootstrap.php';

chdir($docroot);
require $root . '/auth_profile.php';
