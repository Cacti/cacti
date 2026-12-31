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
 * Runs the Graph and Data Source management checks of lib/auth.php, graphs.php,
 * graphs_items.php and data_sources.php, unchanged, against fixed permissions.
 * The user may manage graph 1 (on device 10), data source 5 (on device 10) and
 * device 10; graph 2 and data source 6 are on device 20, which the user may not
 * use, and data source 7 has no device. A denied request ends the process, so
 * the result is printed on shutdown.
 *
 * Data source item 50 belongs to data source 5, item 60 to data source 6 and
 * item 70 to data source 7; the lookup of item 80 fails and there is no item
 * 90. Graph item 9 of graph 1 holds data source item 60. The session values
 * config_auth_method, simple_device_perms and no_devices change the user.
 *
 *   php ManagementAccessProbe.php <scenario> [name=value ...]
 */

namespace CactiManagementAccessProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 3);
}

$GLOBALS['request'] = array();
$GLOBALS['out']     = array('returned' => false, 'messages' => array(), 'headers' => array(), 'writes' => array());

$_SESSION = array('sess_user_id' => 3);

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

/* a variable the request leaves out comes from the session, as the page filters do */
function validate_store_request_vars($filters, $prefix) {
	foreach ($filters as $name => $filter) {
		if (!isset($GLOBALS['request'][$name]) && isset($_SESSION[$prefix . '_' . $name])) {
			$GLOBALS['request'][$name] = $_SESSION[$prefix . '_' . $name];
		} elseif (!isset($GLOBALS['request'][$name])) {
			$GLOBALS['request'][$name] = $filter['default'];
		}

		$_SESSION[$prefix . '_' . $name] = $GLOBALS['request'][$name];
	}
}

function api_plugin_hook($name) {
}

function input_validate_input_number($value) {
}

function __($text) {
	return $text;
}

function html_escape($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function header($line) {
	$GLOBALS['out']['headers'][] = $line;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['out']['messages'][] = $id;
}

/* the management checks ignore Hide Disabled Devices; a check that honours it is refused here */
function is_graph_allowed($local_graph_id, $user_id = 0, $hide_disabled = true) {
	return $hide_disabled === false && (int) $local_graph_id === 1;
}

/* without a Device the answer comes from a cached count of the Devices of the user */
function is_device_allowed($host_id, $user_id = 0, $hide_disabled = true) {
	if ((int) $host_id === 0) {
		return $hide_disabled === false && ($_SESSION['cached_device_count'] ?? (int) empty($_SESSION['no_devices'])) > 0;
	}

	return $hide_disabled === false && (int) $host_id === 10;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$hosts = strpos($sql, 'graph_local') !== false ? array(1 => 10, 2 => 20) : array(5 => 10, 6 => 20, 7 => 0);

	return $hosts[(int) $params[0]] ?? false;
}

/* the user has Device restrictions, unless the session says otherwise */
function read_config_option($name) {
	return $_SESSION['config_' . $name] ?? 1;
}

function get_simple_device_perms($user_id) {
	return !empty($_SESSION['simple_device_perms']);
}

function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0, $user_id = 0, $device_id = 0, $hide_disabled = true) {
	$GLOBALS['device_lookups'] = ($GLOBALS['device_lookups'] ?? 0) + 1;

	return $hide_disabled === false && empty($_SESSION['no_devices']) ? array(array('id' => '10', 'description' => 'device 10')) : array();
}

/* the Device of a data source item; a failed query returns false */
function db_fetch_assoc_prepared($sql, $params = array()) {
	$hosts = array(50 => 10, 60 => 20, 70 => 0);

	if ((int) $params[0] === 80) {
		return false;
	}

	return isset($hosts[(int) $params[0]]) ? array(array('host_id' => $hosts[(int) $params[0]])) : array();
}

/* an allowed edit page or save goes on to read its rows; stop there */
function db_fetch_row_prepared($sql, $params = array()) {
	if (!empty($GLOBALS['stop_at_row'])) {
		$GLOBALS['out']['returned'] = true;

		exit;
	}

	return array(
		'local_graph_id'               => $params[0],
		'graph_template_id'            => 0,
		'local_graph_template_item_id' => 0,
		'task_item_id'                 => strpos($sql, 'FROM graph_templates_item') !== false && (int) $params[0] === 9 ? 60 : 0,
	);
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

function get_graph_title($local_graph_id) {
	return 'Graph ' . $local_graph_id;
}

function get_data_source_title($local_data_id) {
	return 'Data Source ' . $local_data_id;
}

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['out']);
});

$scenario = $argv[1] ?? '';

foreach (array_slice($argv, 2) as $pair) {
	[$name, $value] = explode('=', $pair, 2);

	/* session:name=value keeps a value in the session instead of the request */
	if (strpos($name, 'session:') === 0) {
		$_SESSION[substr($name, 8)] = $value;
	} else {
		$GLOBALS['request'][$name] = $value;
	}
}

/* the bulk action confirmations read the checked rows from the POST */
$_POST = $GLOBALS['request'];

$confirm = "/^(\t\/\* loop through each of the graphs selected on the previous page and get more info about them \*\/\n\tforeach \(\\\$_POST as \\\$var => \\\$val\) \{\n.*?\n\t\}\n\n\tif \(\\\$skipped\) \{\n.*?\n\t\}\n)/ms";

/* one statement of a controller block, run with the request above */
$blocks = array(
	'graphs_case_item'     => array('/graphs.php', "/\tcase 'item':\n(\t\tgraph_management_require_allowed\([^\n]*\n)/"),
	'graphs_case_lock'     => array('/graphs.php', "/\tcase 'unlock':\n(\t\tgraph_management_require_allowed\([^\n]*\n)/"),
	'graphs_case_edit'     => array('/graphs.php', "/\tcase 'graph_edit':\n(\t\tgraph_management_require_allowed\([^\n]*\n)/"),
	'graphs_change_device' => array('/graphs.php', "/\n(\t\t\t\tgraph_management_require_allowed\(0, \\\$host_id\);\n)/"),
	'items_case_item_edit' => array('/graphs_items.php', "/\tcase 'item_edit':\n\t\t\/\*[^\n]*\n(\t\tvalidate_item_vars\(\);\n\n\t\tgraph_management_require_allowed\([^\n]*\n)/"),
	'ds_case_data_edit'    => array('/data_sources.php', "/\tcase 'data_edit':\n(\t\tdata_source_require_authorized\([^\n]*\n)/"),
	'ds_change_device'     => array('/data_sources.php', "/\n(\t\t\t\tdata_source_require_authorized\(0, [^\n]*\n)/"),
	'graphs_bulk_filter'   => array('/graphs.php', '/\n(\t\t\t\$allowed_items = array\(\);\n\t\t\tforeach \(\$selected_items as \$local_graph_id\).*?\t\t\t\$selected_items = \$allowed_items;\n)/s'),
	'ds_bulk_filter'       => array('/data_sources.php', '/\n(\t\t\t\$allowed_items = array\(\);\n\t\t\tforeach \(\$selected_items as \$local_data_id\).*?\t\t\t\$selected_items = \$allowed_items;\n)/s'),
);

cacti_fixture_source_function($root . '/lib/auth.php', 'graph_management_require_allowed', __NAMESPACE__);
cacti_fixture_source_function($root . '/graphs_items.php', 'validate_item_vars', __NAMESPACE__);
cacti_fixture_source_function($root . '/data_sources.php', 'data_source_authorized', __NAMESPACE__);
cacti_fixture_source_function($root . '/data_sources.php', 'data_source_require_authorized', __NAMESPACE__);

switch ($scenario) {
	case 'graph_guard':
		graph_management_require_allowed((int) get_request_var('local_graph_id'), (int) get_request_var('host_id'));

		break;
	case 'ds_guard':
		data_source_require_authorized((int) get_request_var('local_data_id'), (int) get_request_var('host_id'));

		break;
	case 'graphs_form_save':
		cacti_fixture_source_function($root . '/graphs.php', 'form_save', __NAMESPACE__);

		/* an allowed request goes on to the template id; stop there */
		function parse_validate_graph_template_id($variable) {
			$GLOBALS['out']['returned'] = true;

			exit;
		}

		form_save();

		break;
	case 'ds_form_save':
		cacti_fixture_source_function($root . '/data_sources.php', 'form_save', __NAMESPACE__);

		form_save();

		break;
	case 'ds_edit':
		$GLOBALS['stop_at_row'] = true;

		cacti_fixture_source_function($root . '/data_sources.php', 'ds_edit', __NAMESPACE__);

		ds_edit();

		break;
	case 'item_remove':
	case 'item_movedown':
	case 'item_moveup':
		cacti_fixture_source_function($root . '/graphs_items.php', $scenario, __NAMESPACE__);

		function get_graph_group($id) {
			return array();
		}

		function get_graph_parent($id, $direction) {
			return 0;
		}

		(__NAMESPACE__ . '\\' . $scenario)();

		break;
	case 'items_form_save':
		$GLOBALS['stop_at_row'] = true;

		cacti_fixture_source_function($root . '/graphs_items.php', 'form_save', __NAMESPACE__);

		form_save();

		break;
	case 'items_save_source':
		cacti_fixture_source_function($root . '/lib/auth.php', 'is_graph_item_data_source_allowed', __NAMESPACE__);
		cacti_fixture_source_function($root . '/lib/auth.php', 'get_manageable_device_ids', __NAMESPACE__);
		cacti_fixture_source_function($root . '/graphs_items.php', 'form_save', __NAMESPACE__);

		$GLOBALS['graph_item_types'] = array(4 => 'LINE1');

		define('GRAPH_ITEM_TYPE_LEGEND', 10);
		define('GRAPH_ITEM_TYPE_LEGEND_CAMM', 15);

		/* an allowed save goes on to number the item; stop there */
		function get_sequence(...$args) {
			$GLOBALS['out']['returned'] = true;

			exit;
		}

		form_save();

		break;
	case 'data_source_choice':
		cacti_fixture_source_function($root . '/lib/auth.php', 'is_graph_item_data_source_allowed', __NAMESPACE__);
		cacti_fixture_source_function($root . '/lib/auth.php', 'get_manageable_device_ids', __NAMESPACE__);

		$GLOBALS['out']['allowed'] = is_graph_item_data_source_allowed(get_request_var('task_item_id'));

		break;
	case 'device_choices':
		cacti_fixture_source_function($root . '/lib/auth.php', 'get_manageable_devices_where', __NAMESPACE__);
		cacti_fixture_source_function($root . '/lib/auth.php', 'get_manageable_device_ids', __NAMESPACE__);

		$GLOBALS['out']['where']   = array(get_manageable_devices_where('id'), get_manageable_devices_where('dl.host_id', true));
		$GLOBALS['out']['lookups'] = $GLOBALS['device_lookups'] ?? 0;

		break;
	case 'graph_confirm':
		$vars = cacti_fixture_source_block($root . '/graphs.php', __NAMESPACE__, $confirm, array('i' => 0, 'graph_list' => '', 'graph' => array(), 'skipped' => false));

		$GLOBALS['out']['list']  = $vars['graph_list'];
		$GLOBALS['out']['array'] = array_values($vars['graph_array'] ?? array());

		break;
	case 'ds_confirm':
		$vars = cacti_fixture_source_block($root . '/data_sources.php', __NAMESPACE__, $confirm, array('i' => 0, 'ds_list' => '', 'skipped' => false));

		$GLOBALS['out']['list']  = $vars['ds_list'];
		$GLOBALS['out']['array'] = array_values($vars['ds_array'] ?? array());

		break;
	default:
		if (!isset($blocks[$scenario])) {
			throw new \RuntimeException('unknown scenario ' . $scenario);
		}

		$host_id        = (int) get_request_var('host_id');
		$selected_items = array_map('intval', array_filter(explode(',', get_request_var('selected_items')), 'strlen'));

		$vars = cacti_fixture_source_block($root . $blocks[$scenario][0], __NAMESPACE__, $blocks[$scenario][1], array('host_id' => $host_id, 'selected_items' => $selected_items));

		if (isset($vars['allowed_items'])) {
			$GLOBALS['out']['selected'] = $vars['selected_items'];
		}
}

$GLOBALS['out']['returned'] = true;
