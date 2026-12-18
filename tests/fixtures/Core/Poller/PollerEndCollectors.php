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

define('POLLER_VERBOSITY_LOW', 2);
define('POLLER_VERBOSITY_MEDIUM', 3);
define('SQL_NO_CACHE', 'SQL_NO_CACHE');
define('MAX_POLLER_RUNTIME', 298);

/* a PHP process that reports once it is ready, so a SIGTERM it ignores cannot arrive first; a
 * data collector stand-in runs a script named cmd.php, as cmd.php does */
function sleeper(string $code, bool $collector = true, bool $ignore_term = false) : array {
	$null    = array('file', '/dev/null', 'w');
	$code   .= ' fwrite(STDOUT, "ready\n"); sleep(30);';
	$command = array(PHP_BINARY, '-r', $code);

	if ($collector) {
		$dir = sys_get_temp_dir() . '/cacti-collector-' . bin2hex(random_bytes(4));

		mkdir($dir, 0700);

		register_shutdown_function(function () use ($dir) {
			unlink($dir . '/cmd.php');
			rmdir($dir);
		});

		/* PHP resets an ignored SIGTERM as it starts, so a collector that ignores it is a shell
		 * script, still named cmd.php */
		if ($ignore_term) {
			file_put_contents($dir . '/cmd.php', 'trap "" TERM; echo ready; while :; do sleep 1; done');

			$command = array('/bin/sh', $dir . '/cmd.php');
		} else {
			file_put_contents($dir . '/cmd.php', '<?php ' . $code);

			$command = array(PHP_BINARY, $dir . '/cmd.php');
		}
	} elseif ($ignore_term) {
		$command = array(PHP_BINARY, '-r', 'pcntl_signal(SIGTERM, SIG_IGN); ' . $code);
	}

	$process = proc_open($command, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => $null), $pipes);
	$pid     = proc_get_status($process)['pid'];

	fgets($pipes[1]);

	return array($process, $pid);
}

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
