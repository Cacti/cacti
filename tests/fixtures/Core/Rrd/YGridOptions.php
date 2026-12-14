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

namespace CactiFixture\RrdYGrid;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

// Started before the slices load, so the changed-line gate credits the lines this fixture runs to lib/rrd.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

/* global_arrays.php is included by the function; an empty stand-in keeps the fixture free of i18n */
$include_path = sys_get_temp_dir() . '/cacti-y-grid-' . getmypid();
@mkdir($include_path);
file_put_contents($include_path . '/global_arrays.php', '<?php');
register_shutdown_function(static function () use ($include_path) : void {
	@unlink($include_path . '/global_arrays.php');
	@rmdir($include_path);
});

$GLOBALS['config']      = array('include_path' => $include_path);
$GLOBALS['image_types'] = array(1 => 'PNG');

define('RRD_NL', " \\\n");

if (!defined('CHECKED')) {
	define('CHECKED', 'on');
}

function cacti_escapeshellarg($argument) {
	return escapeshellarg($argument);
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function get_rrdtool_version() {
	return '1.8.0';
}

function cacti_version_compare($a, $b, $operator) {
	return version_compare($a, $b, $operator);
}

function read_config_option($name) {
	return '';
}

function rrdtool_function_format_graph_date(&$graph_data_array) {
	return '';
}

function rrdtool_function_theme_font_options(&$graph_data_array) {
	return '';
}

$source = dirname(__DIR__, 4) . '/lib/rrd.php';

foreach (array('rrdtool_y_grid_is_valid', 'rrd_function_process_graph_options') as $function) {
	cacti_fixture_source_function($source, $function, __NAMESPACE__);
}

$verdict = array('y_grid' => array(), 'y_grid_argument' => array(), 'units_exponent' => array());

foreach (array('0', '10:1', '', 'none', '10:0', ' 10:1') as $unit_value) {
	$graph = array(
		'auto_scale'          => '',
		'auto_scale_opts'     => 2,
		'auto_scale_log'      => '',
		'scale_log_units'     => '',
		'auto_scale_rigid'    => '',
		'upper_limit'         => '',
		'lower_limit'         => '',
		'unit_value'          => $unit_value,
		'unit_exponent_value' => '',
		'height'              => 100,
		'width'               => 400,
		'image_format_id'     => 1
	);

	$graph_data_array = array();
	$options          = rrd_function_process_graph_options(-86400, 0, $graph, $graph_data_array);

	$verdict['y_grid'][$unit_value] = substr_count($options, '--y-grid=');
	$verdict['y_grid_argument'][$unit_value] = preg_match("/--y-grid=('[^']*')/", $options, $argument) ? $argument[1] : '';
}

foreach (array('3', '-6', '', 'k') as $exponent) {
	$graph = array(
		'auto_scale'          => '',
		'auto_scale_opts'     => 2,
		'auto_scale_log'      => '',
		'scale_log_units'     => '',
		'auto_scale_rigid'    => '',
		'upper_limit'         => '',
		'lower_limit'         => '',
		'unit_value'          => '',
		'unit_exponent_value' => $exponent,
		'height'              => 100,
		'width'               => 400,
		'image_format_id'     => 1
	);

	$graph_data_array = array();
	$options          = rrd_function_process_graph_options(-86400, 0, $graph, $graph_data_array);

	$verdict['units_exponent'][$exponent] = substr_count($options, '--units-exponent=');
}

print json_encode($verdict) . "\n";
