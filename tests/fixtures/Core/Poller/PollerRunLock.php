<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged run lock of poller.php, and the block that acts on it, against a recorded
 * process registry and the real registry functions of lib/poller.php. Live processes stand in
 * for an earlier run and its unfinished data collectors, one of each ignoring SIGTERM where the
 * scenario asks for it. Prints what the lock did, and which stand-ins are still alive, as JSON
 * when the process ends, as the block exits.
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

/* the stand-ins start now, so their entries are as young as a second cron entry's; outside the
 * alive scenario no runtime is left in which an earlier run is not yet overdue */
define('MAX_POLLER_RUNTIME', $scenario === 'alive' ? 298 : 0);

define('SQL_NO_CACHE', 'SQL_NO_CACHE');

/* a PHP process that reports once it is ready, so a SIGTERM it ignores cannot arrive first,
 * and that ends when its standard input is closed */
function sleeper(string $code, bool $collector = false, bool $ignore_term = false) : array {
	$null    = array('file', '/dev/null', 'w');
	$code   .= ' fwrite(STDOUT, "ready\n"); fgets(STDIN); sleep(30);';
	$command = array(PHP_BINARY, '-r', $code);

	/* a data collector stand-in runs a script named cmd.php, as cmd.php does */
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

	$process = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => $null), $pipes);
	$pid     = proc_get_status($process)['pid'];

	fgets($pipes[1]);

	return array($process, $pipes, $pid);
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
	'master'   => sleeper('', false, $scenario === 'hung'),
	'polite'   => sleeper('', true),
	'stubborn' => sleeper('', true, true),
	'exited'   => sleeper('exit;'),
);

/* the process exits once its input closes; left unreaped, its pid stays in use but its program
 * can no longer be read, as for a pid that cannot be checked on this host */
fclose($GLOBALS['sleepers']['exited'][1][0]);

running($GLOBALS['sleepers']['exited'][2]);

$live     = $GLOBALS['sleepers']['master'][2];
$unproven = $GLOBALS['sleepers']['exited'][2];

$GLOBALS['collectors'] = array(
	array('pid' => $GLOBALS['sleepers']['polite'][2], 'age' => 1),
	array('pid' => $GLOBALS['sleepers']['stubborn'][2], 'age' => 1),
);

$rows = array(
	'alive'      => array('pid' => $live, 'registered_age' => 0, 'timeout' => 600),
	'stuck'      => array('pid' => $live, 'registered_age' => 2, 'timeout' => 1),
	'hung'       => array('pid' => $live, 'registered_age' => 0, 'timeout' => 600),
	'dead'       => array('pid' => DEAD_PID, 'registered_age' => 0, 'timeout' => 600),
	'reused'     => array('pid' => $live, 'registered_age' => 3600, 'timeout' => 600),
	'unproven'   => array('pid' => $unproven, 'registered_age' => 0, 'heartbeat_age' => 10, 'timeout' => 600),
	/* registered no earlier than the process started, which is all that can be seen without /proc */
	'silent'     => array('pid' => $unproven, 'registered_age' => 0, 'heartbeat_age' => 700, 'timeout' => 600),
	'foreign'    => array('pid' => $live, 'registered_age' => 900, 'heartbeat_age' => 10, 'timeout' => 600, 'hostname' => OTHER_HOST),
	'expired'    => array('pid' => $live, 'registered_age' => 900, 'heartbeat_age' => 700, 'timeout' => 600, 'hostname' => "other-host\n.invalid"),
	'own'        => array('pid' => getmypid(), 'registered_age' => 0, 'timeout' => 600),
	/* the stand-in of an earlier run past its runtime, which a cron start ends */
	'overdue'    => array('pid' => $live, 'registered_age' => 0, 'timeout' => 600),
	/* the stand-in answers as a process of another account would */
	'unsignalled' => array('pid' => $live, 'registered_age' => 0, 'heartbeat_age' => 10, 'timeout' => 600),
	'abandoned'   => array('pid' => $live, 'registered_age' => 0, 'heartbeat_age' => 700, 'timeout' => 600),
	/* the stand-in answers as a process that ended just before its signal would */
	'vanishing'   => array('pid' => $live, 'registered_age' => 0, 'timeout' => 600),
	'ending'      => array('pid' => $live, 'registered_age' => 0, 'timeout' => 600),
	/* without posix nothing on this host can be checked or signalled */
	'noposix'     => array('pid' => $live, 'registered_age' => 0, 'heartbeat_age' => 10, 'timeout' => 600),
	'noposix-old' => array('pid' => $live, 'registered_age' => 0, 'heartbeat_age' => 700, 'timeout' => 600),
	/* another start takes the entry first */
	'raced'       => array('pid' => $live, 'registered_age' => 0, 'timeout' => 600),
);

$GLOBALS['eperm']   = in_array($scenario, array('unsignalled', 'abandoned'), true) ? array($live) : array();
$GLOBALS['esrch']   = in_array($scenario, array('vanishing', 'ending'), true) ? array($live) : array();
$GLOBALS['ending']  = $scenario === 'ending' ? array($live) : array();
$GLOBALS['noposix'] = str_starts_with($scenario, 'noposix');

$GLOBALS['table']    = $scenario !== 'missing';
$GLOBALS['row']      = isset($rows[$scenario]) ? $rows[$scenario] + array('heartbeat_age' => 0, 'id' => 7, 'tasktype' => 'poller', 'taskname' => 'master', 'taskid' => 2, 'hostname' => '') : false;
/* affected rows of the registry writes: the first registration fails unless the lock is free */
$affected = array('free' => array(1), 'unreadable' => array(0, 0), 'vanished' => array(0, 1), 'raced' => array(0, 0));
$GLOBALS['affected'] = $affected[$scenario] ?? array(0, 1, 1);
$GLOBALS['log']      = array();
$GLOBALS['writes']   = array();
$GLOBALS['mail']     = array();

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

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db = false) {
	return str_contains($sql, 'poller_time') ? $GLOBALS['collectors'] : array();
}

function debounce_run_notification($id, $frequency = 7200) {
	$GLOBALS['mail'][] = $id . ' ' . $frequency;

	return true;
}

function admin_email($subject, $message) {
	$GLOBALS['mail'][] = $subject . ': ' . $message;
}

function __($text, ...$args) {
	return vsprintf($text, $args);
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['writes'][] = strtok(trim($sql), " \t\n") . ' ' . implode(',', array_slice($params, 0, 3));

	return true;
}

function db_affected_rows() {
	return (int) array_shift($GLOBALS['affected']);
}

require dirname(__DIR__, 4) . '/lib/poller.php';

require __DIR__ . '/PollerRunLockSignals.php';

\cacti_fixture_source_functions_in_place(dirname(__DIR__, 4) . '/poller.php', 'PollerRunLockFixture');

register_shutdown_function(function () {
	/* registered from a shutdown function, so it reports after the lock has been released */
	register_shutdown_function(function () {
		$alive = array();

		foreach ($GLOBALS['sleepers'] as $name => [$process, $pipes, $pid]) {
			if (running($pid)) {
				$alive[] = $name;
			}

			posix_kill($pid, 9);
			proc_close($process);
		}

		$log = array();

		foreach ($GLOBALS['log'] as [$message, $level]) {
			$log[] = $level . ' ' . $message;
		}

		print json_encode(array(
			'result'  => array_key_exists('result', $GLOBALS) ? $GLOBALS['result'] : 'unset',
			'log'     => $log,
			'writes'  => $GLOBALS['writes'],
			'mail'    => $GLOBALS['mail'],
			'alive'   => $alive,
			'pids'    => array_map(fn ($sleeper) => $sleeper[2], $GLOBALS['sleepers']) + array('self' => getmypid()),
			'elapsed' => microtime(true) - $GLOBALS['started'],
		)) . PHP_EOL;
	});
});

$GLOBALS['started'] = microtime(true);

if ($block) {
	\cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/poller.php',
		'PollerRunLockFixture',
		'/\n(\$poller_run_lock = poller_run_lock\(.*?register_shutdown_function\([^\n]*\n)/s',
		array('poller_id' => 2, 'force' => $force)
	);

	$GLOBALS['result'] = 'continued';
} else {
	$GLOBALS['result'] = \PollerRunLockFixture\poller_run_lock(2, $force);
}
