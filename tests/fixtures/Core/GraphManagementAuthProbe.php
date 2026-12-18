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
 * Runs the Graph and Data Source management guards of graphs.php,
 * graphs_items.php, data_sources.php and lib/auth.php, unchanged, against
 * fixed permissions. The user may use graph 1 (on device 10) and data source
 * 5 (on device 10) and device 10; graph 2 and data source 6 are on device 20,
 * which the user may not use, and data source 7 has no device. A denied
 * request ends the process, so the result is printed on shutdown.
 *
 * Arguments: scenario, then the request variables as name=value pairs.
 */

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

$GLOBALS['request'] = array();
$GLOBALS['out']     = array('returned' => false, 'messages' => array(), 'writes' => array());

function get_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}
function get_filter_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}
function get_nfilter_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}
function isset_request_var($name) {
	return isset($GLOBALS['request'][$name]);
}
function isempty_request_var($name) {
	return empty($GLOBALS['request'][$name]);
}
function set_request_var($name, $value) {
	$GLOBALS['request'][$name] = $value;
}
function csrf_require_post() {
}
function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['out']['messages'][] = $id;
}
/* the management checks ignore Hide Disabled Devices; a check that honours it is refused here */
function is_graph_allowed($local_graph_id, $user_id = 0, $hide_disabled = true) {
	return $hide_disabled === false && (int) $local_graph_id === 1;
}
function is_device_allowed($host_id, $user_id = 0, $hide_disabled = true) {
	return $hide_disabled === false && (int) $host_id === 10;
}
function db_fetch_cell_prepared($sql, $params = array()) {
	$hosts = strpos($sql, 'graph_local') !== false ? array(1 => 10, 2 => 20) : array(5 => 10, 6 => 20, 7 => 0);

	return $hosts[(int) $params[0]] ?? false;
}
function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['out']['writes'][] = trim(preg_replace('/\s+/', ' ', $sql));

	return true;
}
function template_row_belongs_to($table, $id, $object_id, $live) {
	return true;
}
function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['out']);
});

$scenario = $argv[1] ?? '';

foreach (array_slice($argv, 2) as $pair) {
	[$name, $value] = explode('=', $pair, 2);
	$GLOBALS['request'][$name] = $value;
}

/* one statement of a controller block, run with the request above */
$blocks = array(
	'graphs_case_item'      => array('/graphs.php', "/\tcase 'item':\n(\t\tgraph_management_require_allowed\([^\n]*\n)/"),
	'graphs_case_lock'      => array('/graphs.php', "/\tcase 'unlock':\n(\t\tgraph_management_require_allowed\([^\n]*\n)/"),
	'graphs_case_edit'      => array('/graphs.php', "/\tcase 'graph_edit':\n(\t\tgraph_management_require_allowed\([^\n]*\n)/"),
	'graphs_change_device'  => array('/graphs.php', "/\n(\t\t\t\tgraph_management_require_allowed\(0, \\\$host_id\);\n)/"),
	'items_case_item_edit'  => array('/graphs_items.php', "/\tcase 'item_edit':\n(\t\tgraph_management_require_allowed\([^\n]*\n)/"),
	'ds_case_data_edit'     => array('/data_sources.php', "/\tcase 'data_edit':\n(\t\tdata_source_require_authorized\([^\n]*\n)/"),
	'ds_change_device'      => array('/data_sources.php', "/\n(\t\t\t\tdata_source_require_authorized\(0, [^\n]*\n)/"),
	'graphs_bulk_filter'    => array('/graphs.php', '/\n(\t\t\t\$allowed_items = array\(\);\n\t\t\tforeach \(\$selected_items as \$local_graph_id\).*?\t\t\t\$selected_items = \$allowed_items;\n)/s'),
	'ds_bulk_filter'        => array('/data_sources.php', '/\n(\t\t\t\$allowed_items = array\(\);\n\t\t\tforeach \(\$selected_items as \$local_data_id\).*?\t\t\t\$selected_items = \$allowed_items;\n)/s'),
);

cacti_fixture_source_function($root . '/lib/auth.php', 'graph_management_require_allowed', '');
cacti_fixture_source_function($root . '/data_sources.php', 'data_source_authorized', '');
cacti_fixture_source_function($root . '/data_sources.php', 'data_source_require_authorized', '');

switch ($scenario) {
	case 'graph_guard':
		graph_management_require_allowed((int) get_request_var('local_graph_id'), (int) get_request_var('host_id'));

		break;
	case 'ds_guard':
		data_source_require_authorized((int) get_request_var('local_data_id'), (int) get_request_var('host_id'));

		break;
	case 'graphs_form_save':
		cacti_fixture_source_function($root . '/graphs.php', 'form_save', '');

		/* an allowed request goes on to the template id; stop there */
		function parse_validate_graph_template_id($variable) {
			$GLOBALS['out']['returned'] = true;

			exit;
		}

		form_save();

		break;
	case 'ds_form_save':
		cacti_fixture_source_function($root . '/data_sources.php', 'form_save', '');

		form_save();

		break;
	case 'item_remove':
	case 'item_movedown':
	case 'item_moveup':
		cacti_fixture_source_function($root . '/graphs_items.php', $scenario, '');

		function get_graph_group($id) {
			return array();
		}
		function get_graph_parent($id, $direction) {
			return 0;
		}

		$scenario();

		break;
	case 'items_form_save':
		cacti_fixture_source_function($root . '/graphs_items.php', 'form_save', '');

		/* an allowed request goes on to read its source row; stop there */
		function db_fetch_row_prepared($sql, $params = array()) {
			$GLOBALS['out']['returned'] = true;

			exit;
		}

		form_save();

		break;
	default:
		if (!isset($blocks[$scenario])) {
			throw new RuntimeException('unknown scenario ' . $scenario);
		}

		$host_id        = (int) get_request_var('host_id');
		$selected_items = array_map('intval', array_filter(explode(',', get_request_var('selected_items')), 'strlen'));

		$vars = cacti_fixture_source_block($root . $blocks[$scenario][0], 'GraphManagementAuthBlock', $blocks[$scenario][1], array('host_id' => $host_id, 'selected_items' => $selected_items));

		if (isset($vars['allowed_items'])) {
			$GLOBALS['out']['selected'] = $vars['selected_items'];
		}
}

$GLOBALS['out']['returned'] = true;
