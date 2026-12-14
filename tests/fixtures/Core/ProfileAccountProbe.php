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
 * Runs the unchanged User Profile code of auth_profile.php for user 5 and
 * prints what it stores, the status and messages it sets, and the fields and
 * graph views it offers.
 *
 *   update - api_auth_update_user_setting() for "name" and "value"
 *   save   - form_save() with the "request"
 *   fields - the User Account Details fields, with Authentication Cookies off
 *   views  - the graph views offered when "views" are allowed
 *
 *   php ProfileAccountProbe.php '{"mode":"...", ...}'
 */

namespace CactiProfileAccountProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array('scenario' => $scenario, 'queries' => array(), 'status' => 200, 'messages' => array(), 'warnings' => array());

$_SESSION = array('sess_user_id' => 5);

set_error_handler(static function ($severity, $message) {
	$GLOBALS['probe']['warnings'][] = $message;

	return true;
});

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function http_response_code($code) {
	$GLOBALS['probe']['status'] = $code;
}

function get_guest_account() {
	return 0;
}

function read_config_option($name) {
	return '';
}

function is_view_allowed($view) {
	return in_array($view, $GLOBALS['probe']['scenario']['views'] ?? array(), true);
}

function csrf_require_post() {
}

function isset_request_var($name) {
	return isset($GLOBALS['probe']['scenario']['request'][$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['scenario']['request'][$name] ?? $default;
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe']['queries'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return true;
}

function api_plugin_hook($name) {
}

function raise_message($id) {
	$GLOBALS['probe']['messages'][] = $id;
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

\cacti_fixture_source_function($root . '/lib/user_setting_validation.php', 'cacti_user_is_guest_account', __NAMESPACE__);

$result = null;

switch ($scenario['mode']) {
	case 'update':
		\cacti_fixture_source_function($root . '/lib/user_setting_validation.php', 'cacti_user_account_value_valid', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/auth_profile.php', 'api_auth_update_user_setting', __NAMESPACE__);

		api_auth_update_user_setting($scenario['name'], $scenario['value']);

		break;
	case 'save':
		\cacti_fixture_source_function($root . '/lib/user_setting_validation.php', 'cacti_user_account_value_valid', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/auth_profile.php', 'form_save', __NAMESPACE__);

		form_save();

		break;
	case 'fields':
		$vars   = \cacti_fixture_source_block($root . '/auth_profile.php', __NAMESPACE__, '/^(\t\$fields_user = array\(\n.*?^\t\);\n)/ms');
		$result = array_keys($vars['fields_user']);

		break;
	case 'views':
		$vars   = \cacti_fixture_source_block($root . '/auth_profile.php', __NAMESPACE__, '/^(\t\/\/ Set the graph views the user has permission to\n.*?default_view_mode\'\]\);\n\t\}\n)/ms',
			array('settings_user' => array('general' => array('default_view_mode' => array('array' => array())))));
		$result = array('graph_views' => $vars['graph_views'] ?? null, 'default_view_mode' => isset($vars['settings_user']['general']['default_view_mode']));

		break;
}

print json_encode(array(
	'result'   => $result,
	'status'   => $GLOBALS['probe']['status'],
	'queries'  => $GLOBALS['probe']['queries'],
	'messages' => $GLOBALS['probe']['messages'],
	'errors'   => array_values($_SESSION['sess_error_fields'] ?? array()),
	'warnings' => $GLOBALS['probe']['warnings'],
), JSON_THROW_ON_ERROR);
