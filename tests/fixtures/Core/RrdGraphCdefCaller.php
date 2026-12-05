<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged rrdtool_function_graph() for one graph whose single item uses
 * a CDEF without items, with fake database rows, and prints the deprecations it
 * raised and the RRDtool command it built as JSON. */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

$config = [
	'base_path'      => $root,
	'library_path'   => $root . '/lib',
	'include_path'   => $root . '/include',
	'cacti_server_os' => 'unix',
	'is_web'          => false,
	/* settings read_config_option() returns without a database */
	'config_options_array' => [
		'path_rrdtool'     => '/usr/bin/rrdtool',
		'log_destination'  => 0,
		'log_verbosity'    => 1,
		'graph_watermark'  => '',
		'graph_dateformat' => 'Y-m-d H:i:s',
	],
];

require $root . '/include/global_constants.php';

define('CACTI_LOCALE', 'en-US');

$GLOBALS['cdef_queries'] = [];

function __($text) {
	return $text;
}

function api_plugin_hook_function($name, $parm = null) {
	return $parm;
}

function __x($context, $text) {
	return $text;
}

function get_auth_realms($login = false) {
	return [];
}

function is_realm_allowed($realm) {
	return true;
}

function api_plugin_hook($name) {
}

function db_table_exists($table, $log = true) {
	return false;
}

function html_escape($string) {
	return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

function db_fetch_row_prepared($sql, $params = [], $log = true) {
	if (strpos($sql, 'FROM graph_templates_graph AS gtg') !== false) {
		return [
			'local_graph_id' => 1, 'host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '', 'title_cache' => 'Traffic',
			'vertical_label' => '', 'slope_mode' => 'on', 'auto_scale' => 'on', 'auto_scale_opts' => 2, 'auto_scale_log' => '',
			'scale_log_units' => '', 'auto_scale_rigid' => '', 'auto_padding' => 'on', 'base_value' => 1000, 'upper_limit' => 100,
			'lower_limit' => 0, 'height' => 200, 'width' => 700, 'image_format_id' => 1, 'unit_value' => '', 'unit_exponent_value' => '',
			'alt_y_grid' => '', 'right_axis' => '', 'right_axis_label' => '', 'right_axis_format' => 0, 'no_gridfit' => '',
			'unit_length' => '', 'tab_width' => 30, 'dynamic_labels' => '', 'force_rules_legend' => '', 'legend_position' => '',
			'legend_direction' => '', 'right_axis_formatter' => '', 'left_axis_formatter' => '',
		];
	}

	return [];
}

function db_fetch_assoc_prepared($sql, $params = [], $log = true) {
	if (strpos($sql, 'SELECT gti.id AS graph_templates_item_id') !== false) {
		/* one LINE1 item using CDEF 5, which has no items */
		return [[
			'graph_templates_item_id' => 70, 'cdef_id' => 5, 'vdef_id' => 0, 'text_format' => 'Total', 'value' => '',
			'hard_return' => '', 'consolidation_function_id' => 1, 'graph_type_id' => GRAPH_ITEM_TYPE_LINE1, 'gprint_text' => '%8.2lf %s',
			'hex' => 'FF0000', 'alpha' => 'FF', 'line_width' => 1, 'dashes' => '', 'shift' => '', 'dash_offset' => '',
			'textalign' => '', 'snmp_query_id' => 0, 'snmp_index' => '', 'data_template_rrd_id' => 0, 'local_data_id' => 0,
			'rrd_minimum' => 0, 'rrd_maximum' => 0, 'data_source_name' => '', 'local_data_template_rrd_id' => 0,
		]];
	}

	if (strpos($sql, 'FROM cdef_items') !== false) {
		$GLOBALS['cdef_queries'][] = $params[0];
	}

	return [];
}

function db_fetch_cell_prepared($sql, $params = [], $column = '', $log = true) {
	/* CDEF 5 exists but has no items */
	return strpos($sql, 'FROM cdef') !== false ? 5 : '';
}

function db_fetch_cell($sql, $column = '', $log = true) {
	return '';
}

function db_fetch_assoc($sql, $log = true) {
	return [];
}

function db_fetch_row($sql, $log = true) {
	return [];
}

function db_execute_prepared($sql, $params = [], $log = true) {
	return true;
}

function db_execute($sql, $log = true) {
	return true;
}

require_once $root . '/lib/functions.php';
require_once $root . '/lib/rrd.php';

$deprecations = [];

set_error_handler(function ($severity, $message, $file, $line) use (&$deprecations) {
	if ($severity === E_DEPRECATED) {
		$deprecations[] = basename($file) . ':' . $line . ': ' . $message;
	}

	return true;
});

ob_start();
rrdtool_function_graph(1, 0, ['print_source' => true, 'graph_start' => -86400, 'graph_end' => -300]);
$source = ob_get_clean();
restore_error_handler();

print json_encode([
	'deprecations' => $deprecations,
	'cdef_queries' => $GLOBALS['cdef_queries'],
	'command'      => html_entity_decode(strip_tags($source), ENT_QUOTES),
]) . PHP_EOL;
