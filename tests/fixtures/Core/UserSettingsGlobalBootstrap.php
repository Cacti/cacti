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
 * Shared isolated-process bootstrap for loading real include/global_constants.php,
 * include/global_arrays.php, and include/global_settings.php ($settings_user)
 * without a MariaDB connection. Intended only for child CLI/cli-server processes.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
	http_response_code(404);
	exit;
}

$root   = dirname(__DIR__, 3);
$is_web = isset($GLOBALS['cacti_test_is_web']) ? (bool) $GLOBALS['cacti_test_is_web'] : false;

$config = array(
	'is_web'               => $is_web,
	'base_path'            => $root,
	'url_path'             => '/',
	'cacti_server_os'      => 'unix',
	'poller_id'            => 1,
	'connection'           => 'online',
	'config_options_array' => array(
		'storage_location'             => 0,
		'selected_theme'               => 'modern',
		'default_date_format'          => '1',
		'default_datechar'             => '1',
		'tree_site_includes_templates' => '',
		'min_tree_width'               => '100',
		'max_tree_width'               => '300',
		'auth_method'                  => '1',
		'auth_cache_enabled'           => '',
		'rrdtool_version'              => '1.7.0',
	),
);
$GLOBALS['config']    = &$config;
$no_http_header_files = array();

function __($text) {
	return $text;
}

function __x($context, $text) {
	return $text;
}

function __n($singular, $plural, $number) {
	return $number == 1 ? $singular : $plural;
}

function __esc($text) {
	return $text;
}

function db_table_exists($table) {
	return false;
}

function db_fetch_assoc($sql) {
	return array();
}

function db_fetch_cell($sql) {
	return '';
}

function db_qstr($value) {
	if (isset($GLOBALS['cacti_e2e_pdo']) && $GLOBALS['cacti_e2e_pdo'] instanceof PDO) {
		return $GLOBALS['cacti_e2e_pdo']->quote((string) $value);
	}

	return "'" . str_replace("'", "''", (string) $value) . "'";
}

function read_config_option($name, $force = false) {
	if (isset($GLOBALS['config']['config_options_array'][$name])) {
		return $GLOBALS['config']['config_options_array'][$name];
	}

	return '';
}

function get_installed_locales() {
	return array('en-US' => 'English (United States)');
}

function get_new_user_default_language() {
	return 'en-US';
}

function api_plugin_hook($name) {
	return null;
}

function api_plugin_hook_function($name, $param = '') {
	return $param;
}

function is_realm_allowed($realm) {
	return true;
}

function get_cacti_version() {
	return '1.2.30';
}

function get_rrdtool_version() {
	return '1.7.0';
}

function get_auth_realms() {
	return array();
}

function cacti_version_compare($a, $b, $op = null) {
	return $op === null ? version_compare($a, $b) : version_compare($a, $b, $op);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function array_rekey($array, $key, $value) {
	return array();
}

function get_daysfromtime($time) {
	return '';
}

require $root . '/include/global_constants.php';
require $root . '/include/global_arrays.php';

if (!function_exists('settings_filter')) {
	require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
	cacti_fixture_source_function($root . '/lib/functions.php', 'settings_filter', '');
}

require $root . '/include/global_settings.php';
