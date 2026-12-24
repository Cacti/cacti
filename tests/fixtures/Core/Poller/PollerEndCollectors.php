<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged maximum runtime branch of the poller.php main loop, or its signal handler,
 * against live stand-ins for the processes listed as unfinished in poller_time: two data
 * collectors started as cmd.php, one of them ignoring SIGTERM, a process that is not a data
 * collector, a data collector started after its row was written, as a reused pid is, and one
 * that has already ended but is not yet reaped. Prints
 * which stand-ins are still alive, and how long the run took, as JSON when the process ends.
 *
 * Usage: php PollerEndCollectors.php max-runtime|signal */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require __DIR__ . '/StandInProcesses.php';

define('POLLER_VERBOSITY_LOW', 2);
define('POLLER_VERBOSITY_MEDIUM', 3);
define('SQL_NO_CACHE', 'SQL_NO_CACHE');
define('MAX_POLLER_RUNTIME', 298);

/* the stand-ins keep their standard input open, so their pipes are kept with the process */
function sleeper(string $code, bool $collector = true, bool $ignore_term = false) : array {
	[$process, $pipes, $pid] = poller_stand_in($code, $collector, $ignore_term);

	$GLOBALS['stand_in_pipes'][] = $pipes;

	return array($process, $pid);
}

function running(int $pid) : bool {
	return poller_stand_in_running($pid);
}

$GLOBALS['sleepers'] = array(
	'polite'   => sleeper(''),
	'stubborn' => sleeper('', true, true),
	'stranger' => sleeper('', false),
	'reused'   => sleeper(''),
	'ended'    => sleeper('fwrite(STDOUT, "ready\n"); exit;'),
);

/* the ended stand-in is left unreaped, as a data collector its killed poller started is */
running($GLOBALS['sleepers']['ended'][1]);

/* seconds since each row was written; the reused pid's row is older than its process */
$GLOBALS['row_ages'] = array('polite' => 1, 'stubborn' => 1, 'stranger' => 1, 'reused' => 120, 'ended' => 1);

$GLOBALS['log']    = array();
$GLOBALS['writes'] = array();

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['log'][] = $level . ' ' . $message;
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db = false) {
	$rows = array();

	foreach ($GLOBALS['sleepers'] as $name => [$process, $pid]) {
		$rows[] = array('pid' => $pid, 'age' => $GLOBALS['row_ages'][$name]);
	}

	return str_contains($sql, 'poller_time') ? $rows : array();
}

function db_execute_prepared($sql, $params = array(), $log = true, $db = false) {
	$GLOBALS['writes'][] = preg_replace('/\s+/', ' ', trim($sql)) . ' [' . implode(',', $params) . ']';

	return true;
}

function debounce_run_notification($id, $frequency = 7200) {
	$GLOBALS['log'][] = 'notified ' . $id;

	return false;
}

function read_config_option($name, $force = false) {
	return $name == 'cron_interval' ? '300' : '';
}

function snmpagent_poller_exiting() {
}

function api_plugin_hook_function($name, $data = '') {
	$GLOBALS['log'][] = 'hook ' . $name;
}

/* the unchanged log_cacti_stats() of poller.php records the run through these */
function db_fetch_row_prepared($sql, $params = array(), $log = true, $db = false) {
	return array();
}

function set_config_option($name, $value) {
}

function snmpagent_cacti_stats_update($data) {
}

require dirname(__DIR__, 4) . '/lib/poller.php';

\cacti_fixture_source_functions_in_place(dirname(__DIR__, 4) . '/poller.php', 'PollerEndCollectorsFixture');

$GLOBALS['started'] = microtime(true);

register_shutdown_function(function () {
	$elapsed = microtime(true) - $GLOBALS['started'];
	$alive   = array();

	foreach ($GLOBALS['sleepers'] as $name => [$process, $pid]) {
		if (running($pid)) {
			$alive[] = $name;
		}

		posix_kill($pid, 9);
		proc_close($process);
	}

	print json_encode(array(
		'alive'   => $alive,
		'pids'    => array_map(fn ($sleeper) => $sleeper[1], $GLOBALS['sleepers']),
		'elapsed' => $elapsed,
		'log'     => $GLOBALS['log'],
		'writes'  => $GLOBALS['writes'],
		'runs'    => $GLOBALS['locals']['poller_runs_completed'] ?? null,
	)) . PHP_EOL;
});

$poller_id = 2;

if (($argv[1] ?? '') === 'signal') {
	\PollerEndCollectorsFixture\sig_handler(15);
}

/* the body of the branch, without the break that leaves the loop around it */
$GLOBALS['locals'] = \cacti_fixture_source_block(
	dirname(__DIR__, 4) . '/poller.php',
	'PollerEndCollectorsFixture',
	'/if \(microtime\(true\) > \$poller_start \+ MAX_POLLER_RUNTIME\) \{\n(\t*cacti_log\(\'Maximum runtime .*?)\n\t*break;/s',
	array(
		'poller_id'            => 2,
		'loop_start'           => microtime(true),
		'method'               => 'cmd.php',
		'concurrent_processes' => 1,
		'max_threads'          => 1,
		'total_polling_hosts'  => 1,
		'hosts_per_process'    => 1,
		'num_polling_items'    => 1,
		'rrds_processed'       => 0,
		'poller_runs'          => 5,
		'poller_runs_completed' => 1,
	)
);
