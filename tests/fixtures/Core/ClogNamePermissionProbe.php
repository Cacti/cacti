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
 * Loads the unchanged Log Viewer name and search functions into a namespace with a
 * fixture inventory: devices 1 'router-a' (allowed) and 2 'secret-b' (denied), graphs
 * 10 (allowed) and 20 (denied), graph templates 5 (allowed) and 6 (denied), data sources
 * 100 on device 1 and 200 on device 2. Runs the calls in the JSON argument as user 4,
 * each as [function, arguments, admin], and prints their results.
 *
 *   php ClogNamePermissionProbe.php '[["clog_regex_device", [[" Device[1]", " Device[", "1", "]"]], false]]'
 */

namespace CactiClogNamePermission;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$_SESSION['sess_user_id'] = 4;

$GLOBALS['clog_probe_admin'] = false;
$GLOBALS['config']           = array('url_path' => '/cacti/');

function clog_admin() {
	return $GLOBALS['clog_probe_admin'];
}

function is_device_allowed($id) {
	return $id == 1;
}

function is_graph_allowed($id) {
	return $id == 10;
}

function is_graph_template_allowed($id) {
	return $id == 5;
}

function get_allowed_devices($sql_where, $sql_order, $sql_limit, &$total_rows) {
	return array(array('id' => 1, 'description' => 'router-a'));
}

function db_fetch_assoc($sql) {
	if (strpos($sql, 'graph_templates') !== false) {
		return array(array('id' => 5, 'name' => 'Open Template'), array('id' => 6, 'name' => 'Secret Template'));
	}

	return array(array('id' => 1, 'description' => 'router-a'), array('id' => 2, 'description' => 'secret-b'));
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	if (strpos($sql, 'graph_templates_item') !== false) {
		return array(array('id' => $params[0] == 100 ? 10 : 20));
	}

	return array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$id = $params[0];

	if (strpos($sql, 'FROM host') !== false) {
		return array(1 => 'router-a', 2 => 'secret-b')[$id] ?? false;
	}

	if (strpos($sql, 'graph_templates_graph') !== false) {
		return array(10 => 'router-a - Traffic', 20 => 'secret-b - Traffic')[$id] ?? false;
	}

	if (strpos($sql, 'FROM data_local') !== false) {
		return array(100 => 1, 200 => 2)[$id] ?? false;
	}

	return false;
}

function get_data_source_title($id) {
	return array(100 => 'router-a - Traffic', 200 => 'secret-b - Traffic')[$id] ?? '';
}

function array_rekey($array, $key, $value) {
	$out = array();

	foreach ($array as $row) {
		$out[$row[$key]] = $row[$value];
	}

	return $out;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __($text, ...$args) {
	return cacti_sizeof($args) ? vsprintf($text, $args) : $text;
}

function api_plugin_is_enabled($plugin) {
	return false;
}

function read_config_option($name) {
	return '';
}

function clog_search_matches($filter, $line, $include) {
	return stripos($line, $filter) !== false;
}

function force_session_data() {}
function set_request_var($name, $value) {}

$root = dirname(__DIR__, 3);

foreach (array('clog_name_allowed', 'clog_get_datasource_titles', 'clog_regex_device', 'clog_regex_datasource', 'clog_regex_graphs', 'clog_regex_graphtemplates') as $function) {
	\cacti_fixture_source_function($root . '/lib/clog_webapi.php', $function, __NAMESPACE__);
}

foreach (array('tail_file', 'determine_display_log_entry') as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

$results = array();

foreach (json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR) as [$function, $args, $admin]) {
	$GLOBALS['clog_probe_admin'] = $admin;

	/* tail_file() takes the page and the row count by reference */
	$params = array();

	foreach (array_keys($args) as $key) {
		$params[$key] = &$args[$key];
	}

	$results[] = call_user_func_array(__NAMESPACE__ . '\\' . $function, $params);
}

print json_encode($results);
