<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\StatisticsLogFacility;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Runs one DSStats or rrdcheck process function with stubbed process control
 * and prints the log facility of every entry it made. argv[1] is the function.
 */

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$function = $argv[1];
$library  = str_starts_with($function, 'dsstats') ? 'dsstats' : 'rrdcheck';

// dsstats loads lib/poller.php before it stops its children
$scratch = sys_get_temp_dir() . '/cacti-log-facility-' . getmypid();
mkdir($scratch);
touch($scratch . '/poller.php');
define('CACTI_PATH_LIBRARY', $scratch);
define('CACTI_PATH_BASE', dirname(__DIR__, 3));
define('POLLER_VERBOSITY_MEDIUM', 3);

if (!defined('SIGTERM')) {
	define('SIGTERM', 15);
}

$GLOBALS['facilities'] = [];
$GLOBALS['debug']      = false;
$GLOBALS['type']       = 'bmaster';

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', mixed $level = '') : void {
	$GLOBALS['facilities'][] = $environ;
}

function cacti_process_kill(int $pid, int $signal, string $environ = 'POLLER') : bool {
	$GLOBALS['facilities'][] = $environ;

	return true;
}

function read_config_option(string $name) : string {
	return $name === 'path_php_binary' ? 'php' : '1';
}

function dsstats_debug(string $message) : void {
}

function rrdcheck_debug(string $message) : void {
}

function exec_background(string $filename, string $arguments) : void {
}

function sleep(int $seconds) : int {
	return 0;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_assoc_prepared(string $sql, array $params) : array {
	return [['pid' => 100, 'taskname' => 'bchild', 'tasktype' => $GLOBALS['library'], 'taskid' => 1]];
}

function cacti_process_registry_local_rows(array $rows) : array {
	return $rows;
}

function cacti_process_still_running(int $pid) : bool {
	return true;
}

function unregister_process(string $type, string $name, int $id, int $pid) : void {
}

$GLOBALS['library'] = $library;

register_shutdown_function(static function () use ($scratch) : void {
	unlink($scratch . '/poller.php');
	rmdir($scratch);
	print json_encode($GLOBALS['facilities']);
});

foreach ([$library . '_get_subtype', $function] as $name) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . "/lib/$library.php", $name, __NAMESPACE__);
}

$callable = __NAMESPACE__ . '\\' . $function;
str_ends_with($function, '_launch_children') ? $callable('bmaster') : $callable();
