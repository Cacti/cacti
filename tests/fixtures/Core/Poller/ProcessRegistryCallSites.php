<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged cleanup loops and child counters of the Cacti scripts that start children
 * against recorded registry calls, and prints what they did as JSON. A cleanup loop may only test,
 * signal and release the rows this host registered, and a counter first retires the expired
 * registrations this host did not make, so a child that died elsewhere does not hold the count. */

namespace ProcessRegistryCallSites;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

if (!defined('SIGTERM')) {
	define('SIGTERM', 15);
}

/* the pid of a child that is still running, and the host name of another host */
const RUNNING_PID = 4243;
const OTHER_HOST  = 'other-host.invalid';

function record(...$call) {
	$GLOBALS['calls'][] = $call;
}

function cacti_process_registry_retire_expired_foreign($tasktype, $taskname) {
	record('retire_expired_foreign', $tasktype, $taskname);

	return 1;
}

function cacti_process_registry_local_rows($rows) {
	record('local_rows', count($rows));

	return array_values(array_filter($rows, fn ($r) => ($r['hostname'] ?? '') !== OTHER_HOST));
}

function db_fetch_cell($sql) {
	return $GLOBALS['children'];
}

function db_fetch_cell_prepared($sql, $params = []) {
	return $GLOBALS['children'];
}

function db_fetch_assoc_prepared($sql, $params = []) {
	return $GLOBALS['rows'];
}

function getmypid() {
	return 1000;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_process_still_running($pid) {
	return (int) $pid === RUNNING_PID;
}

function cacti_process_pid_for_log($pid) {
	return (string) $pid;
}

function cacti_process_kill($pid, $signal, $environ = 'POLLER') {
	record('kill', (int) $pid);

	return true;
}

function cacti_process_kill_db_connection($process, $environ = 'POLLER') {
	return false;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
}

function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
	record('unregister', $tasktype, $taskname, (int) $pid);
}

foreach ([
	'cli/float_rrdfiles.php'       => ['float_processes_running', 'float_kill_running_processes'],
	'cli/rebuild_poller_cache.php' => ['pushout_processes_running', 'pushout_kill_running_processes'],
	'lib/dsstats.php'              => ['dsstats_get_subtype', 'dsstats_processes_running', 'dsstats_kill_running_processes'],
	'lib/rrdcheck.php'             => ['rrdcheck_get_subtype', 'rrdcheck_processes_running', 'rrdcheck_kill_running_processes'],
	'poller_commands.php'          => ['commands_processes_running', 'commands_kill_running_processes'],
] as $file => $functions) {
	foreach ($functions as $function) {
		\cacti_fixture_source_function($root . '/' . $file, $function, __NAMESPACE__);
	}
}

/* a child of this host that is running, one that is gone, and one another host registered */
$rows = [
	['tasktype' => 'task', 'taskname' => 'child', 'taskid' => 1, 'pid' => RUNNING_PID, 'hostname' => ''],
	['tasktype' => 'task', 'taskname' => 'child', 'taskid' => 2, 'pid' => 4244, 'hostname' => gethostname()],
	['tasktype' => 'task', 'taskname' => 'child', 'taskid' => 3, 'pid' => RUNNING_PID, 'hostname' => OTHER_HOST],
];

$GLOBALS['type'] = 'master';
$results         = [];

foreach ([
	'float'    => [fn () => float_processes_running(), fn () => float_kill_running_processes()],
	'pushout'  => [fn () => pushout_processes_running(), fn () => pushout_kill_running_processes()],
	'dsstats'  => [fn () => dsstats_processes_running('dmaster'), fn () => dsstats_kill_running_processes()],
	'rrdcheck' => [fn () => rrdcheck_processes_running('bmaster'), fn () => rrdcheck_kill_running_processes()],
	'commands' => [fn () => commands_processes_running(), fn () => commands_kill_running_processes()],
] as $name => [$counter, $cleanup]) {
	$GLOBALS['calls']    = [];
	$GLOBALS['children'] = '2';
	$counted             = $counter();
	$GLOBALS['children'] = '0';
	$none                = $counter();
	$counting            = $GLOBALS['calls'];

	$GLOBALS['calls'] = [];
	$GLOBALS['rows']  = $rows;
	$cleanup();

	$results[$name] = ['count' => [$counted, $none], 'counting' => $counting, 'cleanup' => $GLOBALS['calls']];
}

/* batchgapfix --force releases the rows of a previous run before it registers */
$GLOBALS['calls'] = [];
$GLOBALS['rows']  = $rows;
ob_start();
\cacti_fixture_source_block($root . '/cli/batchgapfix.php', __NAMESPACE__, '/^(\tif \(\$force\) \{\n.*?^\t\}\n)/ms', ['force' => true]);
$results['batchgapfix'] = ['cleanup' => $GLOBALS['calls'], 'output' => ob_get_clean()];

print json_encode($results) . PHP_EOL;
