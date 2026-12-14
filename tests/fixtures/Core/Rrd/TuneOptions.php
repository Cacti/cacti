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

namespace CactiFixture\Rrd;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

// Started before the slices load, so the changed-line gate credits the lines this fixture runs to lib/rrd.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

$GLOBALS['commands'] = array();

function get_data_source_item_name($id) {
	return 'traffic_in';
}

function get_data_source_path($id, $expand) {
	return '/rra/ds_1.rrd';
}

function read_config_option($name) {
	return $name == 'path_rrdtool' ? 'rrdtool' : '';
}

function cacti_escapeshellcmd($command) {
	return $command;
}

function cacti_log($message) {
}

function file_exists($path) {
	return true;
}

function is_file($path) {
	return true;
}

function is_executable($path) {
	return true;
}

function popen($command, $mode) {
	$GLOBALS['commands'][] = $command;

	return true;
}

function pclose($handle) {
	return 0;
}

function cacti_escapeshellarg($argument) {
	return escapeshellarg($argument);
}

$include = sys_get_temp_dir() . '/cacti-rrd-tune-' . getmypid();

mkdir($include);
file_put_contents($include . '/global_arrays.php', '<?php $data_source_types = array(1 => "GAUGE", 2 => "COUNTER");');

$GLOBALS['config'] = array('include_path' => $include);
$warnings          = array();

set_error_handler(static function ($level, $message) use (&$warnings) {
	$warnings[] = $message;

	return true;
});

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_function_tune', __NAMESPACE__);

$tune = array('data_source_id' => 1, 'heartbeat' => '700', 'minimum' => '', 'maximum' => '', 'data-source-type' => '', 'data-source-rename' => '');

rrdtool_function_tune($tune);
rrdtool_function_tune(array('data-source-type' => 2) + $tune);

unlink($include . '/global_arrays.php');
rmdir($include);

print json_encode(array('warnings' => $warnings, 'commands' => $GLOBALS['commands'])) . "\n";
