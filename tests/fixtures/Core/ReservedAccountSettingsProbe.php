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
 * Runs the unchanged account exclusion block of include/global_settings.php
 * (mode "list") or the Authentication settings save loop of settings.php
 * (mode "save") for signed in user 5, and prints the accounts excluded from
 * the Guest User and User Template lists, or the statements the save sent
 * and the fields it marked in error.
 *
 *   php ReservedAccountSettingsProbe.php '{"mode":"list","admin_user":""}'
 *   php ReservedAccountSettingsProbe.php '{"mode":"save","request":{"guest_user":"1"}}'
 */

namespace CactiReservedAccountSettingsProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array('scenario' => $scenario, 'queries' => array());

function db_fetch_cell($sql) {
	return $GLOBALS['probe']['scenario']['admin_user'] ?? '';
}

function read_config_option($name) {
	return $name == 'admin_user' ? '1' : '';
}

function get_request_var($name) {
	return $name == 'tab' ? 'authentication' : '';
}

function isset_request_var($name) {
	return array_key_exists($name, $GLOBALS['probe']['scenario']['request'] ?? array());
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['scenario']['request'][$name] ?? $default;
}

function db_qstr($value) {
	return "'" . $value . "'";
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe']['queries'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return true;
}

$_SESSION = array('sess_user_id' => 5);

if ($scenario['mode'] == 'list') {
	$vars = \cacti_fixture_source_block(
		$root . '/include/global_settings.php',
		__NAMESPACE__,
		'~^(\$admin_account = \'0\';\n.*?^\})~ms'
	);

	print json_encode(array('excluded' => $vars['admin_account']));
} else {
	$settings = array(
		'authentication' => array(
			'guest_user'    => array('method' => 'drop_sql'),
			'user_template' => array('method' => 'drop_sql'),
		),
	);

	$vars = \cacti_fixture_source_block(
		$root . '/settings.php',
		__NAMESPACE__,
		'~^(\t\$errors = array\(\);\n.*?// Disable template user from being able to login\n.*?\n\t\}\n)~ms',
		array('settings' => $settings)
	);

	print json_encode(array(
		'queries' => $GLOBALS['probe']['queries'],
		'errors'  => array_values($_SESSION['sess_error_fields'] ?? array()),
	));
}
