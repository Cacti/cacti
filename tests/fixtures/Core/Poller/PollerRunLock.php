<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged run lock of poller.php, and the block that acts on it, against a recorded
 * process registry and the real registry functions of lib/poller.php. A live process stands in
 * for an earlier run. Prints what the lock did as JSON when the process ends, as the block exits.
 *
 * Usage: php PollerRunLock.php <scenario> [force] */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

define('POLLER_VERBOSITY_LOW', 2);
define('POLLER_VERBOSITY_MEDIUM', 3);

const OTHER_HOST = 'other-host.invalid';
const DEAD_PID   = 999999999;

$block    = str_starts_with($argv[1] ?? '', 'block-');
$scenario = $block ? substr($argv[1], 6) : ($argv[1] ?? '');
$force    = ($argv[2] ?? '') === 'force';

/* an earlier run that is still alive: a PHP process started now */
$null    = array('file', '/dev/null', 'w');
$sleeper = proc_open(array(PHP_BINARY, '-r', 'sleep(30);'), array(0 => array('file', '/dev/null', 'r'), 1 => $null, 2 => $null), $sleeper_pipes);
$live    = proc_get_status($sleeper)['pid'];

$rows = array(
	'alive'   => array('pid' => $live, 'registered_age' => 0, 'timeout' => 600),
	'stuck'   => array('pid' => $live, 'registered_age' => 2, 'timeout' => 1),
	'dead'    => array('pid' => DEAD_PID, 'registered_age' => 0, 'timeout' => 600),
	'reused'  => array('pid' => $live, 'registered_age' => 3600, 'timeout' => 600),
	'foreign' => array('pid' => $live, 'registered_age' => 900, 'heartbeat_age' => 10, 'timeout' => 600, 'hostname' => OTHER_HOST),
	'expired' => array('pid' => $live, 'registered_age' => 900, 'heartbeat_age' => 700, 'timeout' => 600, 'hostname' => "other-host\n.invalid"),
	'own'     => array('pid' => getmypid(), 'registered_age' => 0, 'timeout' => 600),
);

$GLOBALS['table']    = $scenario !== 'missing';
$GLOBALS['row']      = isset($rows[$scenario]) ? $rows[$scenario] + array('heartbeat_age' => 0, 'id' => 7, 'tasktype' => 'poller', 'taskname' => 'master', 'taskid' => 2, 'hostname' => '') : false;
/* affected rows of the registry writes: the first registration fails unless the lock is free */
$affected = array('free' => array(1), 'unreadable' => array(0, 0), 'vanished' => array(0, 1));
$GLOBALS['affected'] = $affected[$scenario] ?? array(0, 1, 1);
$GLOBALS['log']      = array();
$GLOBALS['writes']   = array();

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['log'][] = array($message, $level);
}

function read_config_option($name, $force = false) {
	return $name == 'cron_interval' ? '300' : '';
}

function db_table_exists($table) {
	return $GLOBALS['table'];
}

function db_column_exists($table, $column) {
	return true;
}

function db_fetch_row($sql) {
	return $GLOBALS['table'] ? array('engine' => 'InnoDB', 'task_key' => 3, 'hostname_column' => 1) : array();
}

function db_fetch_row_prepared($sql, $params = array()) {
	return $GLOBALS['row'];
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['writes'][] = strtok(trim($sql), " \t\n") . ' ' . implode(',', array_slice($params, 0, 3));

	return true;
}

function db_affected_rows() {
	return (int) array_shift($GLOBALS['affected']);
}

require dirname(__DIR__, 4) . '/lib/poller.php';

\cacti_fixture_source_functions_in_place(dirname(__DIR__, 4) . '/poller.php', 'PollerRunLockFixture');

register_shutdown_function(function () use ($sleeper) {
	/* registered from a shutdown function, so it reports after the lock has been released */
	register_shutdown_function(function () use ($sleeper) {
		proc_terminate($sleeper);
		proc_close($sleeper);

		$log = array();

		foreach ($GLOBALS['log'] as [$message, $level]) {
			$log[] = $level . ' ' . $message;
		}

		print json_encode(array(
			'result' => array_key_exists('result', $GLOBALS) ? $GLOBALS['result'] : 'unset',
			'log'    => $log,
			'writes' => $GLOBALS['writes'],
		)) . PHP_EOL;
	});
});

if ($block) {
	\cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/poller.php',
		'PollerRunLockFixture',
		'/\n(\$poller_run_lock = poller_run_lock\(.*?register_shutdown_function\([^\n]*\n)/s',
		array('poller_id' => 2, 'force' => $force)
	);

	$GLOBALS['result'] = 'continued';
} else {
	$GLOBALS['result'] = \PollerRunLockFixture\poller_run_lock(2);
}
