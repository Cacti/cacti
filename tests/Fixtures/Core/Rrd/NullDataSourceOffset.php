<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

/*
 * A graph item that has no data source (a COMMENT, or a line or legend row set to
 * None) reaches lib/rrd.php with a NULL data_source_name, data_template_rrd_id and
 * local_data_id. PHP 8.5 deprecates NULL as an array key, so every lookup keyed on
 * those fields has to turn them into an empty key first. This runs the real
 * rrdtool_graph_item_cf() and rrdtool_function_graph() with fake settings and
 * database rows, collects the deprecations, and prints the commands they build.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);
require_once $root . '/include/global_constants.php';

// rrdtool_function_graph() includes these libraries; everything it needs from them is faked here
$library = sys_get_temp_dir() . '/cacti-null-offset-' . getmypid();
mkdir($library);

foreach (['cdef', 'vdef', 'graph_variables', 'boost', 'xml'] as $name) {
	file_put_contents("$library/$name.php", '<?php');
}

define('CACTI_PATH_LIBRARY', $library);
define('CACTI_PATH_INCLUDE', $library);
define('CACTI_LOCALE', 'en-US');

register_shutdown_function(static function () use ($library) : void {
	array_map('unlink', glob("$library/*.php"));
	rmdir($library);
});

require $root . '/lib/rrd.php';

foreach (['array_rekey', 'generate_graph_def_name', 'sanitize_cdef', 'strip_alpha'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

/** The deprecations PHP 8.5 raises for a NULL key; older versions raise none. */
$GLOBALS['offsets'] = [];

error_reporting(-1);
set_error_handler(static function (int $level, string $message, string $file, int $line) : bool {
	if (str_contains($message, 'as an array offset')) {
		$GLOBALS['offsets'][] = basename($file) . ':' . $line . ': ' . $message;
	}

	return true;
});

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

function cacti_now() {
	return 1700000000;
}

function cacti_timezone() {
	return 'UTC';
}

/** The date line of a graph is not under test. */
class CactiDate {
	public static function pattern($full) {
		return 'Y-m-d';
	}

	public static function display($time, $pattern, $zone, $locale) {
		return gmdate($pattern, $time);
	}
}

function cacti_validate_theme($theme) {
	return 'none';
}

function get_selected_theme() {
	return 'none';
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

/** Hand the finished command back to the caller and stop before RRDtool would run. */
function api_plugin_hook_function($hook, $data) {
	if ($hook === 'rrd_graph_graph_options') {
		throw new RuntimeException($data['graph_defs'] . $data['txt_graph_items']);
	}

	return $data;
}

function item($id, $type, $dtr, $cf = 1) {
	return array_merge(array_fill_keys(['text_format', 'value', 'hard_return', 'gprint_text', 'hex', 'hex2', 'alpha', 'alpha2',
		'gradheight', 'line_width', 'dashes', 'shift', 'dash_offset', 'textalign', 'legend', 'rrd_minimum', 'rrd_maximum'], ''), [
		'graph_templates_item_id'   => $id,
		'graph_type_id'             => $type,
		'consolidation_function_id' => $cf,
		'cdef_id'                   => 0,
		'vdef_id'                   => 0,
		'data_template_rrd_id'      => $dtr,
		'local_data_id'             => $dtr,
		'data_source_name'          => $dtr === null ? null : 'value',
		'rrd_step'                  => $dtr === null ? null : 300,
	]);
}

/**
 * Build one graph's command, one argument to a line, or report what stopped it.
 *
 * @return string[]
 */
function graph_command(array $options) : array {
	$meta = [];

	try {
		return ['returned ' . json_encode(rrdtool_function_graph(1, null, $options + ['graph_start' => -3600, 'graph_end' => -300], null, $meta))];
	} catch (RuntimeException $command) {
		return array_map('rtrim', explode("\n", str_replace([__FILE__, ' \\'], ['RRD', ''], $command->getMessage())));
	}
}

$GLOBALS['image_types']  = [1 => 'PNG'];
$consolidation_functions = [1 => 'AVERAGE', 2 => 'MIN', 3 => 'MAX', 4 => 'LAST'];
$graph_item_types        = [
	GRAPH_ITEM_TYPE_AREA        => 'AREA',
	GRAPH_ITEM_TYPE_STACK       => 'STACK',
	GRAPH_ITEM_TYPE_LINE1       => 'LINE1',
	GRAPH_ITEM_TYPE_LINE2       => 'LINE2',
	GRAPH_ITEM_TYPE_LINESTACK   => 'LINESTACK',
	GRAPH_ITEM_TYPE_GPRINT_LAST => 'GPRINT',
];

$GLOBALS['cdefs'] = [];
$GLOBALS['graph'] = array_fill_keys([
	'title_cache', 'title', 'vertical_label', 'image_format_id', 'height', 'width', 'slope_mode', 'auto_scale', 'auto_scale_opts',
	'auto_scale_log', 'scale_log_units', 'auto_scale_rigid', 'alt_y_grid', 'right_axis', 'right_axis_label', 'right_axis_format',
	'left_axis_format', 'right_axis_formatter', 'left_axis_formatter', 'no_gridfit', 'unit_length', 'tab_width', 'dynamic_labels',
	'force_rules_legend', 'legend_position', 'legend_direction', 'unit_value', 'unit_exponent_value', 'lower_limit', 'upper_limit',
	'base_value', 'auto_padding',
], '') + ['local_graph_id' => 1, 'image_format_id' => 1];

// a data source item sits before and after the items with none, as in a graph template
$GLOBALS['items'] = [
	item(1, GRAPH_ITEM_TYPE_AREA, 11),
	item(2, GRAPH_ITEM_TYPE_STACK, 12),
	item(3, GRAPH_ITEM_TYPE_LINE1, 13),
	item(4, GRAPH_ITEM_TYPE_LINE2, null),
	item(5, GRAPH_ITEM_TYPE_AREA, null),
	item(6, GRAPH_ITEM_TYPE_STACK, null),
	item(7, GRAPH_ITEM_TYPE_LINE1, null),
	item(8, GRAPH_ITEM_TYPE_GPRINT_LAST, null),
	['text_format' => 'Custom'] + item(9, GRAPH_ITEM_TYPE_LINE1, null),
	item(10, GRAPH_ITEM_TYPE_LINESTACK, null),
];

// the CF helper on its own: a drawn item with no data source, then a GPRINT that follows it, then one that finds nothing
$remembered = [];
$line       = rrdtool_graph_item_cf(item(1, GRAPH_ITEM_TYPE_LINE1, null, 3), $remembered);
$gprint     = rrdtool_graph_item_cf(item(2, GRAPH_ITEM_TYPE_GPRINT, null, 4), $remembered);
$other      = rrdtool_graph_item_cf(item(3, GRAPH_ITEM_TYPE_GPRINT, 21, 4), $remembered);

$result = [
	'line_cf'       => $line,
	'gprint_cf'     => $gprint,
	'other_cf'      => $other,
	'remembered'    => $remembered,
	// an export skips the image options and names its columns from the legends
	'export'        => graph_command(['export_csv' => false]),
	// a legendless graph names each drawn item from the legends too
	'no_legend'     => graph_command(['graph_nolegend' => true]),
	'offsets'       => $GLOBALS['offsets'],
];

print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
