<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

/* Build the RRDtool command of a graph with two data source items and one whose data source is
 * None, by running rrdtool_function_graph() with fake settings and database rows. */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
$root = dirname(__DIR__, 4);
require $root . '/include/global_constants.php';

// rrdtool_function_graph() includes these libraries; everything it needs from them is faked here
$library = sys_get_temp_dir() . '/cacti-nodata-' . bin2hex(random_bytes(8));
mkdir($library);

foreach (['cdef', 'vdef', 'graph_variables', 'boost', 'xml'] as $name) {
	file_put_contents("$library/$name.php", '<?php');
}

define('CACTI_PATH_LIBRARY', $library);
define('CACTI_LOCALE', 'en-US');

require $root . '/lib/rrd.php';

foreach (['array_rekey', 'generate_graph_def_name', 'sanitize_cdef', 'strip_alpha'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

function read_config_option($name, $force = false) {
	return ['rrdtool_version' => '1.9.0', 'poller_interval' => '300'][$name] ?? '';
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function cacti_version_compare($first, $second, $operator = '>') {
	return version_compare($first, $second, $operator);
}

function cacti_escapeshellarg($string, $quote = true) {
	return "'$string'";
}

function htmle($string) {
	return $string;
}

function __($string) {
	return $string;
}

function cacti_log() {
}

function strip_credential_variables($value) {
	return $value;
}

function substitute_host_data($value) {
	return $value;
}

function substitute_snmp_query_data($value) {
	return $value;
}

function boost_graph_cache_check() {
	return false;
}

function boost_prep_graph_array($options) {
	return $options;
}

function get_rrdtool_version() {
	return '1.9.0';
}

function get_associated_rras() {
	return [];
}

function generate_graph_best_cf($local_data_id, $requested_cf) {
	return (int) $requested_cf;
}

function get_data_source_path($local_data_id) {
	return __FILE__;
}

function get_cdef($id) {
	return $GLOBALS['cdefs'][$id];
}

function get_vdef() {
	return 'CURRENT_DATA_SOURCE,AVERAGE';
}

function db_fetch_row_prepared($sql) {
	return str_contains($sql, 'FROM graph_templates_graph') ? $GLOBALS['graph'] : [];
}

function db_fetch_assoc_prepared($sql) {
	return str_contains($sql, 'colors.hex') ? $GLOBALS['items'] : [];
}

function db_fetch_cell_prepared() {
	return 300;
}

/** Capture the finished command and stop before RRDtool would run. */
function api_plugin_hook_function($hook, $data) {
	if ($hook === 'rrd_graph_graph_options') {
		print json_encode(['command' => $data['graph_defs'] . $data['txt_graph_items']], JSON_THROW_ON_ERROR) . PHP_EOL;

		exit;
	}

	return $data;
}

function item($id, $type, $dtr, $cdef_id, $vdef_id = 0) {
	return array_merge(array_fill_keys(['text_format', 'value', 'hard_return', 'gprint_text', 'hex', 'hex2', 'alpha', 'alpha2',
		'gradheight', 'line_width', 'dashes', 'shift', 'dash_offset', 'textalign', 'legend', 'rrd_minimum', 'rrd_maximum'], ''), [
		'graph_templates_item_id'   => $id,
		'graph_type_id'             => $type,
		'consolidation_function_id' => 1,
		'cdef_id'                   => $cdef_id,
		'vdef_id'                   => $vdef_id,
		'data_template_rrd_id'      => $dtr,
		'local_data_id'             => $dtr,
		'data_source_name'          => $dtr === null ? null : 'value',
		'rrd_step'                  => $dtr === null ? null : 300,
	]);
}

$GLOBALS['cdefs'] = [
	1 => 'CURRENT_DATA_SOURCE,1000,/',
	2 => 'CURRENT_DS_LSLSLOPE,CURRENT_DS_LSLINT,+,CURRENT_DS_LSLCORREL,+,CURRENT_DS_LSLFUNCTION,+',
];

$GLOBALS['items'] = [
	item(1, GRAPH_ITEM_TYPE_LINE1, 11, 1),
	item(2, GRAPH_ITEM_TYPE_LINE1, 12, 1),
	item(3, GRAPH_ITEM_TYPE_LINE1, null, 1),
	item(4, GRAPH_ITEM_TYPE_LINE1, null, 2),
	item(5, GRAPH_ITEM_TYPE_GPRINT_LAST, null, 0, 1),
	item(6, GRAPH_ITEM_TYPE_GPRINT_LAST, 12, 0, 1),
];

$GLOBALS['graph'] = array_fill_keys(['title_cache', 'auto_padding', 'right_axis', 'right_axis_format', 'left_axis_format'], '') + ['local_graph_id' => 1];

register_shutdown_function(static function () use ($library) {
	array_map('unlink', glob("$library/*.php"));
	rmdir($library);
});

$consolidation_functions = [1 => 'AVERAGE'];
$graph_item_types        = [GRAPH_ITEM_TYPE_LINE1 => 'LINE1', GRAPH_ITEM_TYPE_GPRINT_LAST => 'GPRINT'];
$meta                    = [];

// a set export_csv skips the image options, which need a whole graph record, and emits XPORT items
rrdtool_function_graph(1, null, ['graph_start' => -3600, 'graph_end' => -300, 'export_csv' => false], null, $meta);
