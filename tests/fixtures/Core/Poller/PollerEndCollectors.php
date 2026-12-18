<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged maximum runtime branch of the poller.php main loop, or its signal handler,
 * against two live stand-ins for unfinished data collectors listed in poller_time, one of them
 * ignoring SIGTERM. Prints which stand-ins are still alive, and how long the run took, as JSON
 * when the process ends.
 *
 * Usage: php PollerEndCollectors.php max-runtime|signal */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

define('POLLER_VERBOSITY_LOW', 2);
define('POLLER_VERBOSITY_MEDIUM', 3);
define('SQL_NO_CACHE', 'SQL_NO_CACHE');
define('MAX_POLLER_RUNTIME', 298);

/* a PHP process that reports once it is ready, so a SIGTERM it ignores cannot arrive first */
function sleeper(string $code) : array {
	$null    = array('file', '/dev/null', 'w');
	$process = proc_open(array(PHP_BINARY, '-r', $code . ' fwrite(STDOUT, "ready\n"); sleep(30);'), array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => $null), $pipes);
	$pid     = proc_get_status($process)['pid'];

	fgets($pipes[1]);

	return array($process, $pid);
}

/* SIGKILL takes effect a moment after it is sent, so a process gets half a second to go */
function running(int $pid) : bool {
	for ($wait = 0; $wait < 25; $wait++) {
		if (!posix_kill($pid, 0)) {
			return false;
		}

		$stat = (string) @file_get_contents('/proc/' . $pid . '/stat');

		if (substr(ltrim(substr($stat, (int) strrpos($stat, ')') + 1)), 0, 1) === 'Z') {
			return false;
		}

		usleep(20000);
	}

	return true;
}

$GLOBALS['sleepers'] = array(
	'polite'   => sleeper(''),
	'stubborn' => sleeper('pcntl_signal(SIGTERM, SIG_IGN);'),
);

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

	foreach ($GLOBALS['sleepers'] as [$process, $pid]) {
		$rows[] = array('pid' => $pid);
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

function snmpagent_poller_exiting() {
}

function api_plugin_hook_function($name, $data = '') {
	$GLOBALS['log'][] = 'hook ' . $name;
}

function log_cacti_stats(...$args) {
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

		posix_kill($pid, SIGKILL);
		proc_close($process);
	}

	print json_encode(array(
		'alive'   => $alive,
		'elapsed' => $elapsed,
		'log'     => $GLOBALS['log'],
		'writes'  => $GLOBALS['writes'],
	)) . PHP_EOL;
});

$poller_id = 2;

if (($argv[1] ?? '') === 'signal') {
	\PollerEndCollectorsFixture\sig_handler(SIGTERM);
}

/* the body of the branch, without the break that leaves the loop around it */
\cacti_fixture_source_block(
	dirname(__DIR__, 4) . '/poller.php',
	'PollerEndCollectorsFixture',
	'/if \(\(\$poller_start \+ MAX_POLLER_RUNTIME\) < time\(\)\) \{\n(.*?)\n\t*break;/s',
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
	)
);
