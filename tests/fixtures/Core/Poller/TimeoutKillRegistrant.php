<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/* a registered task that runs the same script as the sweep, as poller.php's own children do */
if (($argv[1] ?? '') === 'sleep') {
	sleep(30);
	exit;
}

require dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
$root = dirname(__DIR__, 4);
require $root . '/include/global_constants.php';
require $root . '/lib/poller.php';

/* lib/functions.php defines these when pcntl is missing */
defined('SIGTERM') || define('SIGTERM', 15);

function db_table_exists($table, $log = true, $db_conn = false) {
	return true;
}

function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['sql'][] = [preg_replace('/\s+/', ' ', trim($sql)), $params];

	return true;
}

function db_affected_rows($db_conn = false) {
	return 1;
}

function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['sql'][] = [preg_replace('/\s+/', ' ', trim($sql)), $params];

	return $GLOBALS['rows'];
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['log'][] = $message;
}

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof Countable ? count($value) : 0;
}

/** A fake procfs entry for $pid that started $age seconds before now. */
function fake_process($proc, $pid, $age, $exe, $cmdline, $comm = 'php') {
	$uptime = 100000.25;

	mkdir("$proc/$pid", 0700, true);
	file_put_contents("$proc/uptime", "$uptime 1.00\n");
	/* field 22, the start time, in ticks of 1/100 second after boot */
	$fields = array_merge(['S'], array_fill(0, 18, '0'), [(string) (int) (($uptime - $age) * 100)], ['0', '0']);
	file_put_contents("$proc/$pid/stat", "$pid ($comm) " . implode(' ', $fields) . "\n");
	file_put_contents("$proc/$pid/cmdline", $cmdline);

	if ($exe !== null) {
		symlink($exe, "$proc/$pid/exe");
	}
}

/** Start a child process and give it time to exec its command. */
function start_child($command) {
	$child = proc_open($command, [], $pipes);
	$pid   = proc_get_status($child)['pid'];

	usleep(300000);

	return [$child, $pid];
}

function remove_tree($path) {
	if (is_link($path) || is_file($path)) {
		unlink($path);
	} elseif (is_dir($path)) {
		foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
			remove_tree("$path/$entry");
		}

		rmdir($path);
	}
}

/** Sweep one timed-out row for $pid and report whether the sweep ended the child. */
function sweep($child, $pid, $registered_age) {
	$GLOBALS['sql']  = [];
	$GLOBALS['log']  = [];
	$GLOBALS['rows'] = [['id' => 1, 'pid' => $pid, 'tasktype' => 'test', 'taskname' => 'sweep', 'taskid' => 1, 'timeout' => 300,
		'started' => date('Y-m-d H:i:s', time() - $registered_age), 'registered_age' => $registered_age]];

	timeout_kill_registered_processes('test');

	$signaled = false;

	for ($i = 0; $i < 40; $i++) {
		$status = proc_get_status($child);

		if (!$status['running']) {
			$signaled = $status['signaled'] && $status['termsig'] === SIGTERM;

			break;
		}

		usleep(50000);
	}

	proc_terminate($child, 9);
	proc_close($child);

	$unregistered = count(array_filter($GLOBALS['sql'], fn ($s) => strpos($s[0], 'DELETE FROM processes') === 0)) === 1;

	return ['signaled' => $signaled, 'unregistered' => $unregistered, 'log' => implode("\n", $GLOBALS['log'])];
}

$results = [];
$proc    = sys_get_temp_dir() . '/cacti-proc-' . bin2hex(random_bytes(6));
$other   = sys_get_temp_dir() . '/cacti-task-' . bin2hex(random_bytes(6)) . '.php';

try {
	/* the registering process was running when the row was written, so it is older than the row */
	fake_process($proc, 101, 900, '/usr/bin/php8.2', "/usr/bin/php8.2\0-q\0/var/www/html/cacti/poller_boost.php\0");
	fake_process($proc, 102, 30, '/usr/bin/php8.2', "/usr/bin/php8.2\0-q\0/var/www/html/cacti/poller_boost.php\0");
	fake_process($proc, 103, 900, '/usr/sbin/sshd', "/usr/sbin/sshd\0-D\0", 'sshd');
	fake_process($proc, 104, 900, '/usr/bin/php8.2', "/usr/bin/php8.2\0x.php\0", 'php) (x');
	fake_process($proc, 105, 900, null, "/usr/sbin/php-fpm8.2\0", 'php-fpm8.2');
	fake_process($proc, 106, 900, null, '', 'php');
	mkdir("$proc/107", 0700, true);
	/* PHP upgraded under a running task: the kernel marks the replaced executable as deleted */
	fake_process($proc, 109, 900, '/usr/bin/php8.2 (deleted)', "/usr/bin/php8.2\0-q\0/var/www/html/cacti/poller_boost.php\0");
	/* a container whose uptime is virtualized while start times count from the host's boot */
	fake_process($proc, 110, -50, '/usr/bin/php8.2', "/usr/bin/php8.2\0-q\0/var/www/html/cacti/poller_boost.php\0");
	fake_process($proc, 108, 299, '/usr/bin/php8.2', "/usr/bin/php8.2\0-q\0/var/www/html/cacti/poller_boost.php\0");

	$cases = [
		'older_php' => [101, 600, $proc],
		'younger_php' => [102, 600, $proc],
		'older_native' => [103, 600, $proc],
		'comm_paren' => [104, 600, $proc],
		'exe_hidden' => [105, 600, $proc],
		'no_identity' => [106, 600, $proc],
		'no_stat' => [107, 600, $proc],
		'within_slack' => [108, 300.5, $proc],
		'exe_replaced' => [109, 600, $proc],
		'start_after_uptime' => [110, 600, $proc],
		'invalid_pid' => ['1x', 600, $proc],
	];

	foreach ($cases as $name => $arguments) {
		$results[$name] = function_exists('cacti_process_is_registrant') ? cacti_process_is_registrant(...$arguments) : 'missing';
	}

	/* a task that a different script registered is still that task: the sweep ends it */
	file_put_contents($other, '<?php sleep(30);');
	[$child, $pid] = start_child([PHP_BINARY, $other]);
	$results['cross_script'] = sweep($child, $pid, 0);

	/* a pid handed to a newer process after the task registered is not the task, even when the
	 * newer process runs the same script as the sweep */
	[$child, $pid] = start_child([PHP_BINARY, __FILE__, 'sleep']);
	$results['recycled_same_script'] = sweep($child, $pid, 3600);

	/* nor is a program that is not PHP, whatever its age */
	[$child, $pid] = start_child(['sleep', '30']);
	$results['native'] = sweep($child, $pid, 0);
} finally {
	@unlink($other);
	remove_tree($proc);
}

print json_encode($results) . PHP_EOL;
