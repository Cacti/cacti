<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Live stand-ins for a poller run and its data collectors, shared by the poller fixtures. */

/* a PHP process that reports once it is ready, so a SIGTERM it ignores cannot arrive first,
 * and that ends when its standard input is closed; a data collector stand-in runs a script
 * named cmd.php, as cmd.php does. Returns the process, its pipes and its pid. */
function poller_stand_in(string $code, bool $collector, bool $ignore_term = false) : array {
	$null    = array('file', '/dev/null', 'w');
	$code   .= ' fwrite(STDOUT, "ready\n"); fgets(STDIN); sleep(30);';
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

	$process = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => $null), $pipes);
	$pid     = proc_get_status($process)['pid'];

	fgets($pipes[1]);

	return array($process, $pipes, $pid);
}

/* SIGKILL takes effect a moment after it is sent, so a process gets half a second to go */
function poller_stand_in_running(int $pid) : bool {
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
