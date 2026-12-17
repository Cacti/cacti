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

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

// Runs the argument building steps of rrdtool_function_graph() on single graph items.

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';
define('RRD_NL', " \\\n");

foreach (['rrdtool_escape_string', 'rrdtool_escape_gprint_text'] as $function) {
	cacti_fixture_source_function($root . '/lib/rrd.php', $function, '');
}

foreach (['strip_alpha', 'generate_graph_def_name'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

function htmle(string $text) : string {
	return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function cacti_escapeshellarg(string $argument) : string {
	return escapeshellarg($argument);
}

function read_config_option(string $name) : string {
	return '';
}

/**
 * Run one region of lib/rrd.php and return its variables.
 *
 * @param string               $pattern Expression whose first group is the region
 * @param array<string, mixed> $locals  Variables the region reads
 *
 * @return array<string, mixed> The variables after the region
 */
function graph_region(string $pattern, array $locals) : array {
	$path = cacti_fixture_source_region($GLOBALS['root'] . '/lib/rrd.php', $pattern, '');

	return (static function (string $__path, array $__locals) : array {
		extract($__locals, EXTR_SKIP);
		require $__path;
		unset($__path, $__locals);

		return get_defined_vars();
	})($path, $locals);
}

$item = ['local_data_id' => 1, 'data_source_name' => 'in', 'graph_type_id' => GRAPH_ITEM_TYPE_AREA, 'shift' => '', 'value' => '', 'gprint_text' => '%8.2lf', 'vdef_id' => '0'];
$base = [
	'graph_item_id'           => 1,
	'graph_item_types'        => [GRAPH_ITEM_TYPE_AREA => 'AREA'],
	'consolidation_functions' => [1 => 'AVERAGE'],
	'graph_cf'                => 1,
	'pad_number'              => 0,
	'hardreturn'              => [1 => ''],
	'data_source_name'        => 'a',
	'graph_item_color_code'   => '#000000FF',
	'graph_item_color_code2'  => '',
	'graph_variables'         => ['text_format' => [1 => '']],
	'graph_data_array'        => ['graph_nolegend' => '1'],
	'legends'                 => [1 => ['in' => ['AVERAGE' => 'In: 5 & up']]],
	'txt_graph_items'         => '',
	'xport_meta'              => []
];

$area    = '/case GRAPH_ITEM_TYPE_AREA:\n(\t+if \(\$graph_variables.*?)\n\n\t+break;\n\t+case GRAPH_ITEM_TYPE_STACK:/s';
$verdict = ['legend' => graph_region($area, $base + ['graph_item' => $item])['txt_graph_items']];

foreach (['', '0', '300', '-300'] as $value) {
	$shifted                        = ['shift' => CHECKED, 'value' => $value] + $item;
	$verdict['shift'][$value . '.'] = str_contains(graph_region($area, $base + ['graph_item' => $shifted])['txt_graph_items'], 'SHIFT:a:' . $value);
}

// the other drawing types escape a legend name and record it for an export the same way
$drawn = [
	'stack'     => [GRAPH_ITEM_TYPE_STACK, 'STACK', '/case GRAPH_ITEM_TYPE_STACK:\n(\t+if \(\$graph_variables.*?)\n\n\t+break;\n\t+case GRAPH_ITEM_TYPE_LINE1:/s'],
	'line'      => [GRAPH_ITEM_TYPE_LINE2, 'LINE2', '/case GRAPH_ITEM_TYPE_LINE3:\n(\t+if \(\$graph_variables.*?)\n\n\t+break;\n\t+case GRAPH_ITEM_TYPE_LINESTACK:/s'],
	'linestack' => [GRAPH_ITEM_TYPE_LINESTACK, 'LINE2', '/case GRAPH_ITEM_TYPE_LINESTACK:\n(\t+if \(\$graph_variables.*?)\n\n\t+break;\n\t+case GRAPH_ITEM_TYPE_TIC:/s']
];

foreach ($drawn as $name => [$type, $keyword, $region]) {
	$locals = ['graph_item_types' => [$type => $keyword], 'dash' => '', 'graph_item' => ['graph_type_id' => $type, 'line_width' => '2'] + $item] + $base;
	$state  = graph_region($region, $locals);

	$verdict['drawn'][$name] = [$state['txt_graph_items'], $state['xport_meta']];
}

foreach (['AVERAGE', 'LAST', 'MAX', 'MIN'] as $cf) {
	$region = '/case GRAPH_ITEM_TYPE_GPRINT_' . $cf . ':\n(\t+if \(!isset\(\$graph_data_array.*?)\n\n\t+break;/s';
	$locals = ['graph_variables' => ['text_format' => [1 => '50% of ']], 'graph_data_array' => []] + $base;

	$verdict['gprint'][] = graph_region($region, $locals + ['graph_item' => $item])['txt_graph_items'];
}

// a VDEF item without a data source falls back to the first DEF, as the CDEF branch does
$vdef                  = graph_region('/(\$vdef_string = str_replace\(\'CURRENT_DATA_SOURCE\', generate_graph_def_name\(\$cf_ds_cache[^\n]+)/',
	['vdef_string' => 'CURRENT_DATA_SOURCE,MAXIMUM', 'cf_ds_cache' => ['7:1' => 3], 'cf_ds_key' => ':1']);
$verdict['vdef_none'] = $vdef['vdef_string'];

// each least squares variable uses the DEF of its own item
$lsl = '/prediction\/trending\n(\t+\$def_name = .*?)\n\n\t+if \(\(str_contains\(\$cdef_string, \'\|query_ifHighSpeed/s';

foreach (['SLOPE', 'INT', 'CORREL', 'FUNCTION'] as $name) {
	$state = graph_region($lsl, ['cdef_string' => 'CURRENT_DS_LSL' . $name, 'cf_ds_cache' => ['7:1' => 3], 'cf_ds_key' => '7:1', 'graph_vdefs' => [], 'graph_defs' => '', 'special_def' => 1]);

	$verdict['lsl'][$name] = [$state['cdef_string'], $state['graph_defs']];
}

$state                = graph_region($lsl, ['cdef_string' => 'CURRENT_DS_LSLSLOPE,COUNT,*,CURRENT_DS_LSLINT,+', 'cf_ds_cache' => ['7:1' => 0], 'cf_ds_key' => '7:1', 'graph_vdefs' => [], 'graph_defs' => '', 'special_def' => 1]);
$verdict['lsl_pair']  = $state['cdef_string'];

// A Max average GPRINT reads the AVERAGE DEF (a) and a later MAX line the MAX DEF (b).
// Each item reuses a cached CDEF or VDEF only when it reads the same DEF.
$cdef_key   = '/(\t+\$graph_cf  = \$graph_item\[\'cf_reference\'\];.*?\$cdef_cache_key = [^\n]+)/s';
$vdef_key   = '/(\t+\$vdef_cache_key  = [^\n]+)/';
$peak_cache = ['7:1' => 0, '7:3' => 1];
$cdefs      = [];
$vdefs      = [];
$peak_items = [
	'line_average'  => [1, 1],
	'gprint_max'    => [1, 3],
	'line_max'      => [3, 3],
	'gprint_peak'   => [3, 3]
];

foreach ($peak_items as $name => [$reference, $function]) {
	$peak_item = ['cf_reference' => $reference, 'consolidation_function_id' => $function, 'cdef_id' => 5, 'vdef_id' => 6, 'data_template_rrd_id' => 7];
	$state     = graph_region($cdef_key, ['graph_item' => $peak_item, 'cf_ds_cache' => $peak_cache]);
	$cdefs[$state['cdef_cache_key']] ??= generate_graph_def_name($peak_cache[$state['cf_ds_key']]);
	$vdef_state = graph_region($vdef_key, ['graph_item' => $peak_item, 'cf_ds_key' => $state['cf_ds_key'], 'cf_id' => $state['cf_id']]);
	$vdefs[$vdef_state['vdef_cache_key']] ??= $cdefs[$state['cdef_cache_key']];

	$verdict['peak'][$name] = [$cdefs[$state['cdef_cache_key']], $vdefs[$vdef_state['vdef_cache_key']]];
}

print json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";
