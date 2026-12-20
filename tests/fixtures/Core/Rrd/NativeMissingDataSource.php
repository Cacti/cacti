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

namespace CactiFixture\RrdNative;

// Runs an update and the 'Add Missing Data Sources' repair against a real RRDtool and a real RRDfile.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

$GLOBALS['data_source_types'] = [1 => 'GAUGE'];
$GLOBALS['log']               = [];
$GLOBALS['rrdtool']           = $argv[1];

function cacti_log(string $message, mixed ...$args) : void {
	$GLOBALS['log'][] = $message;
}

function read_config_option(string $name) : string {
	return $name === 'rrd_add_missing_ds' ? 'on' : '';
}

function cacti_escapeshellarg(string $argument) : string {
	return escapeshellarg($argument);
}

function rrdtool_command_log_context(string $command) : string {
	return $command;
}

function rrd_path_is_writable_location(string $path, string $logopt = 'POLLER') : bool {
	return true;
}

function rrd_is_realtime_cache_file(string $path) : bool {
	return false;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => 'U'];
}

function rrdtool_execute(string $command, mixed ...$args) : string|false {
	$process = proc_open([$GLOBALS['rrdtool'], '-'], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'a']], $pipes);

	fwrite($pipes[0], $command . "\n");
	fclose($pipes[0]);

	$output = stream_get_contents($pipes[1]);

	fclose($pipes[1]);
	proc_close($process);

	return preg_match('/^ERROR:/m', $output) ? false : $output;
}

$root = dirname(__DIR__, 4);

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);

foreach (['rrdtool_valid_ds_name', 'rrdtool_file_exists', 'rrdtool_function_update', 'rrdtool_add_missing_ds', 'rrdtool_file_ds_names', 'rrdtool_missing_ds_spec', 'rrdtool_tune_ds_add_spec', 'rrdtool_restore_file_ownership'] as $function) {
	\cacti_fixture_source_function($root . '/lib/rrd.php', $function, __NAMESPACE__);
}

$file = sys_get_temp_dir() . '/cacti-native-' . bin2hex(random_bytes(8)) . '.rrd';

rrdtool_execute('create ' . escapeshellarg($file) . ' --start 1700000000 --step 300 DS:traffic_in:GAUGE:600:0:U RRA:AVERAGE:0.5:1:20');

$acknowledged = [];
$processed    = rrdtool_function_update([$file => ['local_data_id' => 1, 'times' => [
	1700000100 => ['traffic_in' => '1', 'extra-ds' => '2'],
	1700000700 => ['traffic_in' => '3', 'extra-ds' => '4']
]]], null, $acknowledged);

$last = rrdtool_execute('lastupdate ' . escapeshellarg($file));
unlink($file);

print json_encode(['processed' => $processed, 'acknowledged' => array_keys($acknowledged[$file] ?? []), 'last' => preg_split('/\s+/', trim(explode('OK', (string) $last)[0])), 'log' => $GLOBALS['log']], JSON_THROW_ON_ERROR) . "\n";
