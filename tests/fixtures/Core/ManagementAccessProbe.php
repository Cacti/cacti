<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in access checks of graphs.php and data_sources.php for one
 * scenario: the edit pages and saves of a graph or data source the user may not
 * change, and the bulk action confirmation lists. Prints what the request did
 * as JSON, also when the check ends the request.
 *
 *   php ManagementAccessProbe.php '{"case":"graph_check","id":5,"allowed":[4]}'
 */

namespace ManagementAccessProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 3);
}

$GLOBALS['probe'] = array('headers' => array(), 'messages' => array(), 'finished' => false);

$_REQUEST = $scenario['request'] ?? array();
$_POST    = $scenario['post'] ?? array();

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['probe']);
});

function header($line) {
	$GLOBALS['probe']['headers'][] = $line;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['probe']['messages'][] = $id;
}

function __($text, ...$args) {
	return $text;
}

function html_escape($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function csrf_require_post() {
}

function api_plugin_hook($name) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function input_validate_input_number($value) {
}

function isset_request_var($name) {
	return isset($_REQUEST[$name]);
}

function isempty_request_var($name) {
	return empty($_REQUEST[$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function get_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
	return isset($_REQUEST[$name]) ? (int) $_REQUEST[$name] : '';
}

function is_graph_allowed($local_graph_id, $user_id = 0) {
	return in_array((int) $local_graph_id, $GLOBALS['scenario']['allowed'] ?? array(), true);
}

function is_device_allowed($host_id, $user_id = 0) {
	return in_array((int) $host_id, $GLOBALS['scenario']['allowed_devices'] ?? array(), true);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	/* the device of each data source */
	return $GLOBALS['scenario']['ds_hosts'][$params[0]] ?? false;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('local_graph_id' => $params[0], 'graph_template_id' => 0);
}

function get_graph_title($local_graph_id) {
	return 'Graph ' . $local_graph_id;
}

function get_data_source_title($local_data_id) {
	return 'Data Source ' . $local_data_id;
}

$confirm_loop = "/^(\t\/\* loop through each of the graphs selected on the previous page and get more info about them \*\/\n\tforeach \(\\\$_POST as \\\$var => \\\$val\) \{\n.*?\n\t\}\n)/ms";

cacti_fixture_source_function($root . '/graphs.php', 'graph_access_check', __NAMESPACE__);
cacti_fixture_source_function($root . '/data_sources.php', 'data_source_authorized', __NAMESPACE__);
cacti_fixture_source_function($root . '/data_sources.php', 'data_source_denied_redirect', __NAMESPACE__);

switch ($scenario['case']) {
	case 'graph_check':
		graph_access_check($scenario['id']);

		break;
	case 'graph_save':
		cacti_fixture_source_function($root . '/graphs.php', 'form_save', __NAMESPACE__);

		/* an allowed graph goes on to the save, which this probe does not follow */
		if (is_graph_allowed($_REQUEST['local_graph_id'] ?? 0)) {
			break;
		}

		form_save();

		break;
	case 'ds_save':
		cacti_fixture_source_function($root . '/data_sources.php', 'form_save', __NAMESPACE__);
		form_save();

		break;
	case 'ds_edit':
		cacti_fixture_source_function($root . '/data_sources.php', 'ds_edit', __NAMESPACE__);
		ds_edit();

		break;
	case 'data_edit':
		cacti_fixture_source_block($root . '/data_sources.php', __NAMESPACE__, "/^\tcase 'data_edit':\n(\t\tif .*?\n\t\t\}\n)/ms");

		break;
	case 'graph_edit_case':
		cacti_fixture_source_block($root . '/graphs.php', __NAMESPACE__, "/^\tcase 'graph_edit':\n(\t\tgraph_access_check\(get_filter_request_var\('id'\)\);\n)/ms");

		break;
	case 'graph_confirm':
		$vars = cacti_fixture_source_block($root . '/graphs.php', __NAMESPACE__, $confirm_loop, array('i' => 0, 'graph_list' => '', 'graph' => array()));

		$GLOBALS['probe']['list']  = $vars['graph_list'];
		$GLOBALS['probe']['array'] = array_values($vars['graph_array'] ?? array());

		break;
	case 'ds_confirm':
		$vars = cacti_fixture_source_block($root . '/data_sources.php', __NAMESPACE__, $confirm_loop, array('i' => 0, 'ds_list' => ''));

		$GLOBALS['probe']['list']  = $vars['ds_list'];
		$GLOBALS['probe']['array'] = array_values($vars['ds_array'] ?? array());

		break;
}

$GLOBALS['probe']['finished'] = true;
