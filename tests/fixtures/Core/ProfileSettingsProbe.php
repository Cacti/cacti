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
 * Runs the unchanged Edit Profile setting functions of auth_profile.php and
 * prints the response code, the page output and the statements sent.
 *
 *   php ProfileSettingsProbe.php '{"mode":"update","name":"...","value":"..."}'
 */

namespace CactiProfileSettingsProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array('scenario' => $scenario, 'queries' => array(), 'code' => 200);

require $root . '/lib/user_setting_validation.php';

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_user_setting_value_allowed', __NAMESPACE__);

foreach (array('api_auth_user_setting_allowed', 'api_auth_update_user_setting', 'api_auth_clear_user_setting', 'auth_profile_hide_disabled_settings') as $function) {
	\cacti_fixture_source_function($root . '/auth_profile.php', $function, __NAMESPACE__);
}

/* a subset of the $settings_user definitions of include/global_settings.php */
$GLOBALS['settings_user'] = array(
	'general' => array(
		'client_timezone_support' => array('method' => 'drop_array', 'array' => array('0' => 'Server', '1' => 'Browser'), 'default' => '0'),
		'user_language' => array('method' => 'drop_language', 'array' => array('en-US' => 'English'), 'default' => 'en-US'),
	),
	'thumbnail' => array(
		'thumbnail_sections' => array(
			'method' => 'checkbox_group',
			'items'  => array(
				'thumbnail_section_preview' => array('friendly_name' => 'Preview Mode', 'default' => 'on'),
				'thumbnail_section_tree_2'  => array('friendly_name' => 'Tree View', 'default' => ''),
			),
		),
		'num_columns' => array('method' => 'drop_array', 'array' => array('1' => '1', '2' => '2'), 'default' => '2'),
	),
);

function http_response_code($code) {
	$GLOBALS['probe']['code'] = $code;
}

function read_config_option($name) {
	return $GLOBALS['probe']['scenario']['config'][$name] ?? '';
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe']['queries'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return true;
}

function get_guest_account() {
	return 0;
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

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function api_plugin_hook_function($name, $data = array()) {
	return $data;
}

$_SESSION = array('sess_user_id' => 7, 'sess_user_config_array' => array());

ob_start();

register_shutdown_function(static function () : void {
	$output = ob_get_clean();

	print json_encode(array(
		'code'    => $GLOBALS['probe']['code'],
		'output'  => $output,
		'queries' => $GLOBALS['probe']['queries'],
		'cache'   => isset($_SESSION['sess_user_config_array']),
		'general' => array_keys($GLOBALS['settings_user']['general']),
	));
});

switch ($scenario['mode']) {
	case 'update':
		api_auth_update_user_setting($scenario['name'], $scenario['value']);

		break;
	case 'reset':
		api_auth_clear_user_setting($scenario['name']);

		break;
	case 'hide':
		auth_profile_hide_disabled_settings();

		break;
}
