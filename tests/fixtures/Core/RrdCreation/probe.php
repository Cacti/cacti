<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 4);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/fixtures/ProbeLoader.php';
require $root . '/include/global_constants.php';

define('CACTI_PATH_INCLUDE', __DIR__);
define('CACTI_SERVER_OS', 'win32');
define('RRD_NL', ' ');

function get_data_source_path(...$args) {
	return '/rra/site/test.rrd';
}
function rrd_check_path(...$args) {
	return true;
}
function rrd_path_is_writable_location(...$args) {
	return true;
}
function read_config_option($key) {
	return ['storage_location' => '1', 'extended_paths' => 'on', 'path_rrdtool' => 'rrdtool'][$key] ?? '';
}
function cacti_escapeshellarg($path) {
	return "'$path'";
}
function rrdtool_execute($command, $stdout, $flag, $pipe, $context) {
	$GLOBALS['commands'][] = [$command, $stdout, $pipe, $context];

	return str_starts_with($command, 'file_exists ') ? $GLOBALS['exists'] : !str_starts_with($command, 'is_dir ');
}
function cacti_log($message, $stdout = false, $context = 'CMDPHP', $level = 0) {
	$GLOBALS['logs'][] = [$message, $context];
}
function cacti_sizeof($rows) {
	return count($rows);
}
function db_fetch_assoc_prepared($sql, $params) {
	if (str_contains($sql, 'data_source_profiles')) {
		return $GLOBALS['archives'];
	}

	return $GLOBALS['sources'];
}
function db_fetch_cell_prepared(...$args) {
	return 1;
}
function db_fetch_row_prepared(...$args) {
	$GLOBALS['reads']++;

	return ['host_id' => 4, 'snmp_query_id' => 3, 'snmp_index' => '2'];
}
function rrdtool_function_interface_speed($row) {
	return '1000';
}
function get_data_source_item_name($id) {
	return $id === 9 ? 'bad name' : 'field' . $id;
}

// PHP 8.1+ deprecates null for internal string parameters; record any such notice
set_error_handler(function (int $errno, string $message) : bool {
	$GLOBALS['notices'][] = $message;

	return true;
});

foreach (['rrdtool_valid_ds_name', 'rrdtool_function_create', 'rrdtool_create_file', 'rrdtool_file_exists'] as $name) {
	probe_load($root . '/lib/rrd.php', $name);
}
probe_load($root . '/lib/boost.php', 'boost_rrdtool_function_create');

$create      = $argv[1] === 'boost' ? 'boost_rrdtool_function_create' : 'rrdtool_function_create';
$reads       = 0;
$exists      = true;
$existing    = $create(1, false, 'pipe');
$exists      = false;
$archives    = [];
$missing     = $create(1, false, 'pipe');
$archives    = [['rrd_step' => 60, 'consolidation_function_id' => 1, 'x_files_factor' => '0.5', 'steps' => 1, 'rows' => 100]];
$sources     = [['id' => 1, 'rrd_heartbeat' => 120, 'rrd_minimum' => '10', 'rrd_maximum' => '5', 'data_source_type_id' => 1]];
$preview     = $create(1, true, 'pipe');
$plain_reads = $reads;

foreach ([2, 3] as $id) {
	$sources[] = ['id' => $id, 'rrd_heartbeat' => 120, 'rrd_minimum' => 'invalid', 'rrd_maximum' => '|query_ifSpeed|', 'data_source_type_id' => 2];
}
$commands = [];
$logs     = [];
$create(1, false, 'pipe');
$create_commands = $commands;
$create_reads    = $reads;
$bounds_logs     = $logs;

// a Data Source without RRAs
$logs     = [];
$archives = [];
$create(1, false, 'pipe');
$no_rra_logs = $logs;

// an empty or null maximum on a COUNTER, and an invalid Data Source name
$archives     = [['rrd_step' => 60, 'consolidation_function_id' => 1, 'x_files_factor' => '0.5', 'steps' => 1, 'rows' => 100]];
$notices      = [];
$sources      = [['id' => 1, 'rrd_heartbeat' => 120, 'rrd_minimum' => '10', 'rrd_maximum' => '', 'data_source_type_id' => 2]];
$empty_max    = $create(1, true, 'pipe');
$sources      = [['id' => 1, 'rrd_heartbeat' => 120, 'rrd_minimum' => '10', 'rrd_maximum' => null, 'data_source_type_id' => 2]];
$null_max     = $create(1, true, 'pipe');
$null_notices = $notices;

$logs          = [];
$sources       = [['id' => 9, 'rrd_heartbeat' => 120, 'rrd_minimum' => '0', 'rrd_maximum' => 'U', 'data_source_type_id' => 1]];
$bad_name      = $create(1, true, 'pipe');
$bad_name_logs = $logs;

$commands = $create_commands;
$reads    = $create_reads;

print json_encode(compact('existing', 'missing', 'preview', 'plain_reads', 'reads', 'commands', 'bounds_logs', 'no_rra_logs', 'empty_max', 'null_max', 'null_notices', 'bad_name', 'bad_name_logs'), JSON_THROW_ON_ERROR);
