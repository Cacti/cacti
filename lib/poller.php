<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Executes a command and returns its output. Used as part of Cacti's lib functionality.
 *
 * @param string $command The command to execute.
 *
 * @return string The output of $command after execution.
 */
function exec_poll($command) {
	global $config;

	if (function_exists('popen')) {
		if ($config['cacti_server_os'] == 'unix') {
			$fp = popen($command, 'r');
		} else {
			$fp = popen($command, 'rb');
		}

		/* return if the popen command was not successful */
		if (!is_resource($fp)) {
			cacti_log('WARNING; Problem with POPEN command.', false, 'POLLER');
			return 'U';
		}

		$output = fgets($fp, 8192);

		pclose($fp);
	} else {
		$output = shell_exec($command);
	}

	return $output;
}

/**
 * Waits for a newly started PHP Script Server to report its start. PHP can print startup warnings
 * or deprecation notices before the report, so the output is read until a line reports the start.
 * Only output that ends without one, or a server that stays silent past the time limit, counts as
 * a failed start. Used as part of Cacti's poller functionality.
 *
 * @param resource $pipe The standard output pipe of the script server.
 * @param int|float $timeout The most seconds to wait for the start to be reported, where the pipe
 *   can be selected.
 * @param bool|null $selectable Whether the pipe can be selected; by default, except on Windows.
 *
 * @return bool True when the script server reported its start.
 */
function poller_script_server_started($pipe, $timeout = 10, $selectable = null) {
	$deadline = microtime(true) + $timeout;
	$output   = '';

	/* Windows cannot select() on the pipes of a process, so there each line is waited for, without
	 * the timeout, as the single blocking read before did */
	if ($selectable === null) {
		$selectable = strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN';
	}

	if (!$selectable) {
		while (($line = fgets($pipe, 1024)) !== false) {
			if (strpos($line, 'Started') !== false) {
				return true;
			}
		}

		return false;
	}

	while (($remaining = $deadline - microtime(true)) > 0) {
		$read   = array($pipe);
		$write  = null;
		$except = null;

		$ready = @stream_select($read, $write, $except, (int) $remaining, (int) (($remaining - (int) $remaining) * 1000000));

		if ($ready === false) {
			return false;
		}

		if ($ready === 0) {
			continue;
		}

		/* a pipe read returns what is there, so a partial line cannot block it */
		$chunk = fread($pipe, 8192);

		if ($chunk === false || $chunk === '') {
			return false;
		}

		$output .= $chunk;

		if (strpos($output, 'Started') !== false) {
			return true;
		}

		/* only the lines still being written are kept */
		$output = substr($output, max(0, strlen($output) - 1024));
	}

	return false;
}

/**
 * Sends a command to the php script server and returns the output. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $command The command to send to the php script server.
 * @param bool $using_proc_function Whether or not this version of php is making use of the
 *   proc_open() and proc_close() functions (php 4.3+).
 * @param array $pipes The array of r/w pipes returned from proc_open().
 * @param resource $proc_fd The file descriptor returned from proc_open().
 *
 * @return string The output of $command after execution against the php script server.
 */
function exec_poll_php($command, $using_proc_function, $pipes, $proc_fd) {
	global $config;

	$output = '';

	/* execute using php process */
	if ($using_proc_function == 1) {
		if (is_resource($proc_fd)) {
			/* $pipes now looks like this:
			 * 0 => writeable handle connected to child stdin
			 * 1 => readable handle connected to child stdout
			 * 2 => any error output will be sent to child stderr */

			/* the script server reads one bounded line per request, so a longer
			 * command, or one with its own line break, would be split and its
			 * tail read as a second request */
			if (strlen($command) > SCRIPT_SERVER_MAX_REQUEST_LENGTH || strpbrk($command, "\r\n") !== false) {
				cacti_log('WARNING: Script Server command of ' . strlen($command) . ' bytes exceeds the ' . SCRIPT_SERVER_MAX_REQUEST_LENGTH . ' byte limit or contains a line break, not sent', false, 'POLLER');

				return 'U';
			}

			/* send command to the php server */
			fwrite($pipes[0], $command . "\r\n");
			fflush($pipes[0]);

			$output = fgets($pipes[1], 8192);

			if (substr_count($output, 'ERROR') > 0) {
				$output = 'U';
			}
		}
	/* execute the old fashion way */
	} else {
		/* formulate command */
		$command = cacti_escapeshellcmd(read_config_option('path_php_binary')) . ' ' . $command;

		if (function_exists('popen')) {
			if ($config['cacti_server_os'] == 'unix')  {
				$fp = popen($command, 'r');
			} else {
				$fp = popen($command, 'rb');
			}

			/* return if the popen command was not successful */
			if (!is_resource($fp)) {
				cacti_log('WARNING; Problem with POPEN command.', false, 'POLLER');
				return 'U';
			}

			$output = fgets($fp, 8192);

			pclose($fp);
		} else {
			$output = shell_exec($command);
		}
	}

	return $output;
}

/**
 * Mask a device's SNMP credentials in a poller command before it is logged. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $string The command or argument string.
 * @param array $item A poller_item or host row carrying the SNMP credential columns.
 *
 * @return string The string with each non-empty credential masked.
 */
function poller_redact_snmp_secrets($string, $item) {
	$secrets = array();

	foreach (array('snmp_community', 'snmp_password', 'snmp_priv_passphrase') as $column) {
		if (!isset($item[$column]) || $item[$column] == '') {
			continue;
		}

		/* the command line carries each credential as cacti_escapeshellarg()
		 * or cacti_escapeshellarg_cmd() wrote it, so mask every form either
		 * can produce on unix and win32, not just the stored value */
		$value = (string) $item[$column];
		$bases = array($value, str_replace(array("\n", "\r"), '', $value));
		$cmd   = str_replace(array('"', '&', '|', '^', '<', '>', '(', ')'), '', $bases[1]);
		$bases[] = $cmd;
		$bases[] = str_replace('%', '', $cmd);

		foreach ($bases as $base) {
			$secrets[] = $base;
			$secrets[] = str_replace("'", "'\\''", $base);
			$secrets[] = str_replace("'", "'\"'\"'", $base);
			$secrets[] = str_replace(CACTI_ESCAPE_CHARACTER, '\\' . CACTI_ESCAPE_CHARACTER, $base);
		}
	}

	$secrets = array_unique(array_filter($secrets, 'strlen'));

	if (!cacti_sizeof($secrets)) {
		return $string;
	}

	/* longest first, so a credential that contains another is masked whole */
	usort($secrets, function($a, $b) {
		return strlen($b) - strlen($a);
	});

	return str_replace($secrets, '********', $string);
}

/**
 * Executes a program in the background so that php can continue to execute code in the
 * foreground. Used as part of Cacti's lib functionality.
 *
 * @param string $filename The full pathname to the script to execute.
 * @param string $args Any additional arguments that must be passed onto the executable.
 * @param string $redirect_args Any additional arguments for file re-direction. Otherwise output
 *   goes to /dev/null.
 *
 * @return void No value is returned.
 */
function exec_background($filename, $args = '', $redirect_args = '') {
	global $config, $debug;

	if (is_array($args)) {
		$args = implode(' ', array_map('cacti_escapeshellarg', $args));
	} else {
		/* SECURITY: If args are passed as a string, strip shell operators to
		 * prevent background command chaining if a caller forgot to escape */
		$args = preg_replace('/[&;|]+/', '', $args);
	}

	if (is_array($redirect_args)) {
		$redirect_args = '';
	}

	cacti_log("DEBUG: About to Spawn a Remote Process [CMD: $filename, ARGS: $args]", true, 'POLLER', ($debug ? POLLER_VERBOSITY_NONE:POLLER_VERBOSITY_DEBUG));

	if (file_exists($filename)) {
		if ($config['cacti_server_os'] == 'win32') {
			if (!file_escaped($filename)) {
				$filename = cacti_escapeshellcmd($filename);
			}

			if ($redirect_args == '') {
				pclose(popen('start "Cactiplus" /I ' . $filename . ' ' . $args, 'r'));
			} else {
				pclose(popen('start "Cactiplus" /I ' . $filename . ' ' . $args . ' ' . $redirect_args, 'r'));
			}
		} elseif ($redirect_args == '') {
			$safe_filename = cacti_escapeshellarg($filename);
			exec($safe_filename . ' ' . $args . ' > /dev/null 2>&1 &');
		} else {
			$safe_filename = cacti_escapeshellarg($filename);
			exec($safe_filename . ' ' . $args . ' ' . $redirect_args . ' &');
		}
	} elseif (file_exists_2gb($filename)) {
		if ($redirect_args == '') {
			$safe_filename = cacti_escapeshellarg($filename);
			exec($safe_filename . ' ' . $args . ' > /dev/null 2>&1 &');
		} else {
			$safe_filename = cacti_escapeshellarg($filename);
			exec($safe_filename . ' ' . $args . ' ' . $redirect_args . ' &');
		}
	}
}

/**
 * Starts a background process without invoking an operating-system shell. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $filename Absolute path to an executable file.
 * @param array $args Individual command arguments passed directly to the executable.
 *
 * @return bool True when the child process was started, otherwise false.
 */
function exec_background_process($filename, $args = array()) {
	global $config;
	static $processes = array();

	foreach ($processes as $index => $background_process) {
		$status = @proc_get_status($background_process);

		if (!is_array($status) || empty($status['running'])) {
			@proc_close($background_process);
			unset($processes[$index]);
		}
	}

	$filename = realpath($filename);

	if ($filename === false || !is_file($filename) || !is_executable($filename)) {
		cacti_log('WARNING: Refusing to start an invalid background executable', false, 'POLLER');

		return false;
	}

	$null_device = $config['cacti_server_os'] == 'win32' ? 'NUL' : '/dev/null';
	$descriptors = array(
		0 => array('file', $null_device, 'r'),
		1 => array('file', $null_device, 'a'),
		2 => array('file', $null_device, 'a')
	);
	$command = array_merge(array($filename), array_map('strval', $args));
	$process = @proc_open($command, $descriptors, $pipes, null, null, array('bypass_shell' => true));

	if (!is_resource($process)) {
		cacti_log('WARNING: Unable to start a background process', false, 'POLLER');

		return false;
	}

	$processes[] = $process;

	return true;
}

/**
 * Runs a program from an argument list, without a shell, and returns its exit code
 * and output.
 *
 * Each element of $argv reaches the program as one argument exactly as given, so a
 * value holding spaces, quotes, ';' or '$' needs no quoting. $argv[0] is the program.
 * Give its full path: a bare name is looked up in PATH. Unlike cacti_exec(), this
 * keeps stderr, bounds the output it holds, limits the total run time rather than
 * the time between output, and does not log. Use exec_background() or
 * exec_background_process() to start a program without waiting for it.
 *
 * On Unix the program runs in a session of its own when setsid is installed, so a
 * timeout kills it together with every process it started. Without setsid only the
 * program itself is killed. On Windows PHP hands the arguments to CreateProcess with
 * the standard quoting and no cmd.exe, so cmd.exe metacharacters are inert, but a
 * .bat or .cmd program is still run by cmd.exe and must not be given untrusted
 * arguments. A timeout there ends only the program itself.
 *
 * @param array       $argv       The program followed by its arguments.
 * @param int         $timeout    Seconds before the program is killed, or 0 to wait for it.
 * @param string|null $cwd        Working directory for the program, or null for the current one.
 * @param int         $max_output Bytes kept from each of stdout and stderr. Output past
 *                                this is read and discarded so the program never blocks.
 *
 * @return array{exit_code: int, stdout: string, stderr: string, timed_out: bool, truncated: bool}
 *   exit_code is -1 when the program could not be started, was killed or ended on a signal.
 */
function cacti_exec_argv(array $argv, int $timeout = 0, ?string $cwd = null, int $max_output = 1048576) : array {
	global $config;
	static $setsid = null;

	$result = array(
		'exit_code' => -1,
		'stdout'    => '',
		'stderr'    => '',
		'timed_out' => false,
		'truncated' => false
	);

	$argv  = array_values($argv);
	$valid = cacti_sizeof($argv) > 0 && $timeout >= 0 && $max_output >= 0;

	foreach ($argv as $index => $arg) {
		if (!is_scalar($arg) || str_contains((string) $arg, "\0")) {
			$valid = false;

			break;
		}

		$argv[$index] = (string) $arg;
	}

	if (!$valid || $argv[0] === '' || ($cwd !== null && !is_dir($cwd))) {
		cacti_log('WARNING: cacti_exec_argv() refused an invalid argument list or working directory', false, 'SYSTEM');

		return $result;
	}

	$windows = $config['cacti_server_os'] == 'win32';

	if ($setsid === null) {
		$setsid = '';

		if (!$windows) {
			foreach (array('/usr/bin/setsid', '/bin/setsid') as $path) {
				if (is_executable($path)) {
					$setsid = $path;

					break;
				}
			}
		}
	}

	/* A process that is not a group leader, which a proc_open() child never is,
	 * calls setsid() and execs the program in place, so the pid PHP reports leads
	 * the new process group. */
	$command = ($setsid !== '' ? array_merge(array($setsid, '--'), $argv) : $argv);
	$spec    = array(
		0 => array('file', $windows ? 'NUL' : '/dev/null', 'r'),
		1 => array('pipe', 'w'),
		2 => array('pipe', 'w')
	);

	$process = @proc_open($command, $spec, $pipes, $cwd);

	if (!is_resource($process)) {
		cacti_log('WARNING: cacti_exec_argv() could not start ' . basename($argv[0]), false, 'SYSTEM');

		return $result;
	}

	$deadline = ($timeout > 0 ? microtime(true) + $timeout : null);
	$open     = array(1 => $pipes[1], 2 => $pipes[2]);
	$output   = array(1 => '', 2 => '');
	$status   = false;

	foreach ($open as $pipe) {
		stream_set_blocking($pipe, false);
	}

	while (cacti_sizeof($open)) {
		$sec  = null;
		$usec = 0;

		if ($deadline !== null) {
			$left = $deadline - microtime(true);

			if ($left <= 0) {
				$result['timed_out'] = true;

				break;
			}

			$sec  = (int) $left;
			$usec = (int) (($left - $sec) * 1000000);
		}

		$read   = array_values($open);
		$write  = null;
		$except = null;

		/* false means a signal interrupted the wait, so wait again */
		if (@stream_select($read, $write, $except, $sec, $usec) === false) {
			continue;
		}

		foreach ($open as $fd => $pipe) {
			if (!in_array($pipe, $read, true)) {
				continue;
			}

			$chunk = fread($pipe, 65536);

			if ($chunk === false || ($chunk === '' && feof($pipe))) {
				fclose($pipe);
				unset($open[$fd]);

				continue;
			}

			$room = $max_output - strlen($output[$fd]);

			if (strlen($chunk) > $room) {
				$result['truncated'] = true;
				$chunk               = substr($chunk, 0, max(0, $room));
			}

			$output[$fd] .= $chunk;
		}
	}

	/* the program can close its output and keep running */
	while (!$result['timed_out']) {
		$status = proc_get_status($process);

		if (!is_array($status) || !$status['running']) {
			break;
		}

		if ($deadline !== null && microtime(true) >= $deadline) {
			$result['timed_out'] = true;

			break;
		}

		usleep(10000);
	}

	if ($result['timed_out']) {
		$status = proc_get_status($process);

		if ($setsid !== '' && is_array($status) && $status['pid'] > 0 && function_exists('posix_kill')) {
			posix_kill(-$status['pid'], 9);
		}

		proc_terminate($process, 9);
	}

	foreach ($open as $pipe) {
		fclose($pipe);
	}

	$closed = proc_close($process);

	if (!$result['timed_out']) {
		/* proc_close() reports -1 once proc_get_status() has seen the exit */
		$result['exit_code'] = (is_array($status) && $status['exitcode'] >= 0 ? (int) $status['exitcode'] : (int) $closed);
	}

	$result['stdout'] = $output[1];
	$result['stderr'] = $output[2];

	return $result;
}

/**
 * Configures a long-running Unix parent to let the kernel reap child exits. Used as part of
 * Cacti's lib functionality.
 *
 * @param string|null $server_os Server operating system, or null to use the Cacti runtime value.
 * @param callable|null $signal_handler Optional signal handler used by tests.
 *
 * @return bool True when automatic child reaping was enabled, otherwise false.
 */
function poller_enable_child_reaping($server_os = null, $signal_handler = null) {
	global $config;

	if ($server_os === null) {
		$server_os = $config['cacti_server_os'];
	}

	if ($server_os == 'win32' || !defined('SIGCHLD') || !defined('SIG_IGN')) {
		return false;
	}

	if ($signal_handler === null) {
		if (!function_exists('pcntl_signal')) {
			return false;
		}

		$signal_handler = 'pcntl_signal';
	}

	return (bool) call_user_func($signal_handler, SIGCHLD, SIG_IGN);
}

/**
 * Selects the configured PHP executable or the currently running PHP binary. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $configured_binary Configured PHP executable path.
 *
 * @return string PHP executable path.
 */
function poller_php_binary($configured_binary) {
	return empty($configured_binary) ? PHP_BINARY : $configured_binary;
}

/**
 * Builds the discrete arguments used to start the main poller from cactid.
 *
 * @param string $base_path Cacti installation path.
 * @param bool $debug Whether debug output is enabled.
 *
 * @return array Poller command arguments.
 */
function poller_cactid_arguments($base_path, $debug) {
	$args = array('-q', $base_path . '/poller.php', '--force');

	if ($debug) {
		$args[] = '--debug';
	}

	return $args;
}

/**
 * Execute a command and return it's output. Either wait until the command exits or the timeout
 * has expired. Used as part of Cacti's lib functionality.
 *
 * @param string $cmd Command to execute.
 * @param mixed &$output A return array of output.
 * @param mixed &$return_code The return code from the script.
 * @param int $timeout Timeout in seconds.
 *
 * @return string|bool Either the last line of output or false on error.
 */
function exec_with_timeout($cmd, &$output, &$return_code, $timeout = 5) {
	// File descriptors passed to the process.
	$descriptors = array(
		0 => array('pipe', 'r'),  // stdin
		1 => array('pipe', 'w'),  // stdout
		2 => array('pipe', 'w')   // stderr
	);

	// Start the process.
	/* Removed 'exec setsid' to allow native PHP process management
	   (proc_terminate/posix_kill) to target the actual child process
	   on timeout, preventing zombie process table exhaustion */
	$process = proc_open($cmd, $descriptors, $pipes);

	if (!is_resource($process)) {
		return false;
	}

	// Set the stdout stream to non-blocking.
	stream_set_blocking($pipes[1], 0);

	// Set the stderr stream to non-blocking.
	stream_set_blocking($pipes[2], 0);

	// Turn the timeout into microseconds.
	$timeout = (int) $timeout * 1000000;

	// Output buffer.
	$buffer = '';

	// While we have time to wait.
	while ($timeout > 0) {
		$start = microtime(true);

		// Wait until we have output or the timer expired.
		$read  = array($pipes[1]);
		$write = array();
		$other = array();
		stream_select($read, $write, $other, 0, $timeout);

		// Get the status of the process.
		// Do this before we read from the stream,
		// this way we can't lose the last bit of output if the process dies between these functions.
		$status = proc_get_status($process);

		// Read the contents from the buffer.
		// This function will always return immediately as the stream is non-blocking.
		$buffer .= stream_get_contents($pipes[1]);

		if (!$status['running']) {
			// Break from this loop if the process exited before the timeout.
			break;
		}

		// Subtract the number of microseconds that we waited.
		$timeout -= (int) ((microtime(true) - $start) * 1000000);
	}

	// Check if there were any errors.
	$errors = stream_get_contents($pipes[2]);

	if (isset($status['exitcode'])) {
		$return_code = $status['exitcode'];
	} else {
		$return_code = 1;
	}

	if (!empty($errors)) {
		cacti_log('WARNING: exec_with_timeout stderr: ' . trim($errors), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);
	}

	// Kill the process in case the timeout expired and it's still running.
	// If the process already exited this won't do anything.
	// Do not use a negative PID here because the child PID is not guaranteed
	// to be the process-group ID on every platform/runtime combination.
	if (isset($status['pid']) && $status['running'] && function_exists('posix_kill')) {
		posix_kill($status['pid'], 9);
	}

	proc_terminate($process, 9);

	// Close all streams.
	fclose($pipes[0]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	proc_close($process);

	if ($buffer != '') {
		$output = explode("\n", $buffer);
		return(end($output));
	} else {
		return;
	}
}

/**
 * Handles the file escaped. Used as part of Cacti's lib functionality.
 *
 * @param string $file The file.
 *
 * @return bool True on success, false otherwise.
 */
function file_escaped($file) {
	if (substr($file, 0, 1) == '"' && substr($file, -1, 1) == '"') {
		return true;
	}

	return false;
}

/**
 * Fail safe version of the file exists function to correct for errors in certain versions of php.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $filename The name of the file to be tested.
 *
 * @return int 1 if the file exists otherwise 0.
 */
function file_exists_2gb($filename) {
	return @file_exists($filename);
}

/**
 * Builds a cache that is used by the poller to determine if the indexes for a particular data
 * query/host have changed.
 *
 * @param int $host_id The id of the host to which the data query belongs.
 * @param int $data_query_id The id of the data query to rebuild the reindex cache for.
 *
 * @return bool Whether the cache update succeeded.
 */
function update_reindex_cache($host_id, $data_query_id) {
	global $config;

	include_once($config['library_path'] . '/data_query.php');
	include_once($config['library_path'] . '/snmp.php');

	/* will be used to keep track of sql statements to execute later on */
	$recache_stack = array();
	$rejected_command = false;

	$host = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' *
		FROM host
		WHERE id = ?',
		array($host_id));

	$data_query = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' *
		FROM host_snmp_query
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $data_query_id));

	$data_query_type = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' data_input.type_id
		FROM data_input
		INNER JOIN snmp_query
		ON data_input.id = snmp_query.data_input_id
		WHERE snmp_query.id = ?',
		array($data_query_id));

	$data_query_xml  = get_data_query_array($data_query_id);

	if (cacti_sizeof($data_query)) {
		switch ($data_query['reindex_method']) {
		case DATA_QUERY_AUTOINDEX_NONE:
			break;
		case DATA_QUERY_AUTOINDEX_BACKWARDS_UPTIME:
			/* the uptime backwards method requires snmp, so make sure snmp is actually enabled
			 * on this device first */
			if ($host['snmp_version'] > 0) {
				if (isset($data_query_xml['oid_uptime'])) {
					$oid_uptime = $data_query_xml['oid_uptime'];
				} elseif (isset($data_query_xml['uptime_oid'])) {
					$oid_uptime = $data_query_xml['uptime_oid'];
				} else {
					$oid_uptime = '.1.3.6.1.2.1.1.3.0';
				}

				$assert_value = '';
				$session      = cacti_snmp_session($host['hostname'], $host['snmp_community'], $host['snmp_version'],
					$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'], $host['snmp_priv_passphrase'],
					$host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'], $host['snmp_port'],
					$host['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

				if ($session !== false) {
					if ($oid_uptime == '.1.3.6.1.2.1.1.3.0') {
						$engine_time   = cacti_snmp_session_get($session, '.1.3.6.1.6.3.10.2.1.3.0');
						$system_uptime = cacti_snmp_session_get($session, $oid_uptime);

						// spine always prefers a numeric, non-wall-clock engine time when
						// re-checking this assert; match that here so the stored baseline
						// can't permanently disagree with spine's own live comparison
						$assert_value = cacti_snmp_select_uptime($system_uptime, $engine_time, null, true);

						if ($assert_value === false) {
							$assert_value = '';
						}
					} else {
						$assert_value = cacti_snmp_session_get($session, $oid_uptime);

						if ($assert_value === false) {
							$assert_value = '';
						}
					}

					$session->close();
				}

				$recache_stack[] = "($host_id, $data_query_id," . POLLER_ACTION_SNMP . ", '<', " . db_qstr($assert_value) . ', ' . db_qstr($oid_uptime) . ', 1)';
			}

			break;
		case DATA_QUERY_AUTOINDEX_INDEX_NUM_CHANGE:
			/* this method requires that some command/oid can be used to determine the
			 * current number of indexes in the data query
			 * pay ATTENTION to quoting!
			 * the script parameters are usually enclosed in single tics: '
			 * so we have to enclose the whole list of parameters in double tics: "
			 * */

			/* the assert_value counts the number of distinct indexes currently available in host_snmp_cache
			 * we do NOT make use of <oid_num_indexes> or the like!
			 * this works, even if no <oid_num_indexes> was given
			 */
			$assert_value = cacti_sizeof(db_fetch_assoc_prepared('SELECT DISTINCT ' . SQL_NO_CACHE . ' snmp_index
				FROM host_snmp_cache
				WHERE host_id = ?
				AND snmp_query_id = ?
				AND snmp_index != ""',
				array($host_id, $data_query_id)));

			/* now, we have to build the (list of) commands that are later used on a recache event
			 * the result of those commands will be compared to the assert_value we have just computed
			 * on a comparison failure, a reindex event will be generated
			 */
			switch ($data_query_type) {
				case DATA_INPUT_TYPE_SNMP_QUERY:
					if (isset($data_query_xml['oid_num_indexes'])) { // we have a specific OID for counting indexes
						$recache_stack[] = "($host_id, $data_query_id," . POLLER_ACTION_SNMP . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($data_query_xml['oid_num_indexes']) . ', 1)';
					} elseif (!empty($data_query_xml['oid_index'])) { // count all indexes found
						$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SNMP_COUNT . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($data_query_xml['oid_index']) . ', 1)';
					}

					break;
				case DATA_INPUT_TYPE_SCRIPT_QUERY:
					if (isset($data_query_xml['arg_num_indexes'])) { // we have a specific request for counting indexes
						// escape path (windows!) and parameters for use with database sql; TODO: replace by db specific escape function like mysql_real_escape_string?
						$command = get_script_query_path((isset($data_query_xml['arg_prepend']) ? $data_query_xml['arg_prepend'] . ' ' : '') . $data_query_xml['arg_num_indexes'], $data_query_xml['script_path'], $host_id);
						if ($command !== false) {
							$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SCRIPT . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($command) . ', 1)';
						} else {
							$rejected_command = true;
						}
					} else { // count all indexes found
						// escape path (windows!) and parameters for use with database sql; TODO: replace by db specific escape function like mysql_real_escape_string?
						$command = get_script_query_path((isset($data_query_xml['arg_prepend']) ? $data_query_xml['arg_prepend'] . ' ' : '') . $data_query_xml['arg_index'], $data_query_xml['script_path'], $host_id);
						if ($command !== false) {
							$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SCRIPT_COUNT . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($command) . ', 1)';
						} else {
							$rejected_command = true;
						}
					}

					break;
				case DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER:
					if (isset($data_query_xml['arg_num_indexes'])) { // we have a specific request for counting indexes
						// escape path (windows!) and parameters for use with database sql; TODO: replace by db specific escape function like mysql_real_escape_string?
						$command = get_script_query_path($data_query_xml['script_function'] . ' ' . (isset($data_query_xml['arg_prepend']) ? $data_query_xml['arg_prepend'] . ' ' : '') . $data_query_xml['arg_num_indexes'], $data_query_xml['script_path'], $host_id);
						if ($command !== false) {
							$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SCRIPT_PHP . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($command) . ', 1)';
						} else {
							$rejected_command = true;
						}
					} else { // count all indexes found
						// TODO: push the correct assert value
						// escape path (windows!) and parameters for use with database sql; TODO: replace by db specific escape function like mysql_real_escape_string?
						// $recache_stack[] = "($host_id, $data_query_id," . POLLER_ACTION_SCRIPT_PHP_COUNT . ", '=', " . db_qstr($assert_value) . ", " . db_qstr(get_script_query_path($data_query_xml['script_function'] . ' ' . (isset($data_query_xml['arg_prepend']) ? $data_query_xml['arg_prepend'] . ' ': '') . $data_query_xml['arg_index'], $data_query_xml['script_path'], $host_id)) . ", 1)";
						// omit the assert value until we are able to run an 'index' command through script server
					}

					break;
			}

			break;
		case DATA_QUERY_AUTOINDEX_FIELD_VERIFICATION:
			$primary_indexes = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' snmp_index, oid, field_value
				FROM host_snmp_cache
				WHERE host_id = ?
				AND snmp_query_id = ?
				AND field_name = ?',
				array($host_id, $data_query_id, $data_query['sort_field']));

			if (cacti_sizeof($primary_indexes) > 0) {
				foreach ($primary_indexes as $index) {
					$assert_value = $index['field_value'];

					if ($data_query_type == DATA_INPUT_TYPE_SNMP_QUERY) {
						$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SNMP . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr(($data_query_xml['fields'][$data_query['sort_field']]['source'] == 'index') ? $data_query_xml['oid_index'] . '.' . $index['snmp_index'] : $data_query_xml['fields'][$data_query['sort_field']]['oid'] . '.' . $index['snmp_index']) . ', 1)';
					} elseif ($data_query_type == DATA_INPUT_TYPE_SCRIPT_QUERY) {
						$command = get_script_query_path((isset($data_query_xml['arg_prepend']) ? $data_query_xml['arg_prepend'] . ' ' : '') . $data_query_xml['arg_get'] . ' ' . $data_query_xml['fields'][$data_query['sort_field']]['query_name'] . ' "' . $index['snmp_index'] . '"', $data_query_xml['script_path'], $host_id);
						if ($command !== false) {
							$recache_stack[] = '(' . $host_id . ', ' . $data_query_id . ', ' . POLLER_ACTION_SCRIPT . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($command) . ', 1)';
						} else {
							$rejected_command = true;
						}
					}
				}
			}

			break;
		}
	}

	/* An invalid replacement must retire the old command for this query. */
	if ($rejected_command || cacti_sizeof($recache_stack)) {
		return poller_update_poller_reindex_from_buffer($host_id, $data_query_id, $recache_stack);
	}

	return true;
}

/**
 * Handles the poller update poller reindex from buffer. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $host_id The host ID.
 * @param int $data_query_id The data query ID.
 * @param mixed &$recache_stack The recache stack.
 *
 * @return bool Whether the cache update succeeded.
 */
function poller_update_poller_reindex_from_buffer($host_id, $data_query_id, &$recache_stack) {
	$started = false;
	try {
		if (!db_begin_transaction()) {
			return false;
		}
		$started = true;

		// Serialize replacements even when the cache does not contain any rows yet.
		if (!db_fetch_cell_prepared('SELECT host_id FROM host_snmp_query
			WHERE host_id = ? AND snmp_query_id = ? FOR UPDATE',
			array($host_id, $data_query_id), '', false)) {
			throw new RuntimeException('Data query association is unavailable');
		}

		// Do not retry an individual statement after InnoDB rolls back a deadlock.
		if (!db_execute_prepared('UPDATE poller_reindex SET present = 0
			WHERE host_id = ? AND data_query_id = ?', array($host_id, $data_query_id), false)) {
			throw new RuntimeException('Unable to mark cache rows');
		}

		$sql_prefix = 'INSERT INTO poller_reindex (host_id, data_query_id, action, op, assert_value, arg1, present) VALUES';
		$sql_suffix = ' ON DUPLICATE KEY UPDATE action=VALUES(action), op=VALUES(op), assert_value=VALUES(assert_value), present=VALUES(present)';
		$max_packet = 256000 - 1024;
		$overhead   = strlen($sql_prefix) + strlen($sql_suffix);
		$buffer     = '';

		foreach ($recache_stack as $record) {
			$delim = $buffer === '' ? ' ' : ', ';
			if ($buffer !== '' && $overhead + strlen($buffer) + strlen($delim) + strlen($record) > $max_packet) {
				if (!db_execute($sql_prefix . $buffer . $sql_suffix, false)) {
					throw new RuntimeException('Unable to write cache batch');
				}
				$buffer = '';
				$delim  = ' ';
			}
			$buffer .= $delim . $record;
		}

		if ($buffer !== '' && !db_execute($sql_prefix . $buffer . $sql_suffix, false)) {
			throw new RuntimeException('Unable to write cache batch');
		}

		if (!db_execute_prepared('DELETE FROM poller_reindex
			WHERE host_id = ? AND data_query_id = ? AND present = 0',
			array($host_id, $data_query_id), false) || !db_commit_transaction()) {
			throw new RuntimeException('Unable to commit cache replacement');
		}
	} catch (Throwable $e) {
		if ($started) {
			try {
				db_rollback_transaction();
			} catch (Throwable $rollback_error) {
				// A deadlock or disconnected server can already have rolled it back.
			}
		}
		cacti_log("ERROR: Device[$host_id] DQ[" . $data_query_id . '] poller_reindex refresh failed: ' . $e->getMessage(), false, 'REINDEX');

		return false;
	}

	poller_push_reindex_only_data_to_main($host_id, $data_query_id);

	return true;
}

/**
 * WARNING - BULK POLLER HOT PATH. READ BEFORE MODIFYING.
 *
 * This function runs every poll cycle over the entire poller_output set. Large
 * installations exceed 2.5M poller_items and several million data sources, so any
 * inefficiency here scales directly into poller slowdowns and database thrash.
 * Future maintainers and AI assistants MUST, when changing this function:
 *   - Perform the minimum number of database queries in this pass, and NEVER add
 *     a query inside the per-row loop over the result set.
 *   - Be cognizant of query shape: avoid large IN() lists (they have crashed some
 *     MariaDB/MySQL releases) and full-table scans in this path.
 *   - Avoid adding further loops over the poller_output result set; a single pass
 *     is the goal.
 *   - Cache field-name mappings statically, assuming the Data Template dictates
 *     the field names for every instance (data_template_id > 0). Non-templated
 *     (data_template_id == 0) manually created data sources are a rare exception,
 *     resolved per data source and cached.
 *
 * Grabs data from the 'poller_output' table and feeds the *completed* results to RRDtool for
 * processing. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$rrdtool_pipe The array of pipes containing the file descriptor for rrdtool.
 * @param int $remainder Don't use LIMIT if true.
 *
 * @return int The number of rrdfiles processed.
 */
function process_poller_output(&$rrdtool_pipe, $remainder = 0) {
	global $config, $debug;

	static $rrd_field_names = array();
	static $rrd_field_names_loaded = false;
	static $checked_bad     = false;

	/* per-data-source metadata caches, keyed by local_data_id and held static so each data
	 * source is queried at most once per poller process (not once per completion-wait re-entry):
	 *   $unused_cache - local_data_id => orphaned (not-on-graph) data source names (templated only)
	 *   $nt_cache     - local_data_id => data_name => data_source_name (non-templated, dt == 0) */
	static $unused_cache = array();
	static $nt_cache     = array();

	include_once($config['library_path'] . '/rrd.php');

	/* let's count the number of rrd files we processed */
	$rrds_processed = 0;
	$max_rows = 40000;

	if ($remainder == 0) {
		$remainder = $max_rows;
	}

	cacti_log("Processing Poller Output with $remainder maximum items to be processed", false, 'POLLER', POLLER_VERBOSITY_HIGH);

	$limit = 'LIMIT ' . $max_rows;

	/* create/update the rrd files */
	$results = db_fetch_assoc("SELECT po.output, po.time,
		UNIX_TIMESTAMP(po.time) as unix_time, po.local_data_id, dl.data_template_id,
		pi.rrd_path, pi.rrd_name, pi.rrd_num
		FROM poller_output AS po
		INNER JOIN poller_item AS pi
		ON po.local_data_id = pi.local_data_id
		AND po.rrd_name = pi.rrd_name
		INNER JOIN data_local AS dl
		ON dl.id = po.local_data_id
		ORDER BY po.local_data_id, po.rrd_name, po.time
		$limit");

	if (!$rrd_field_names_loaded) {
		$template_fields = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . '
			CONCAT(data_template_id, "_", data_name) AS keyname, data_source_names AS data_source_name
			FROM poller_data_template_field_mappings');

		/* A failed read is not an empty cache; retry on the next pass. */
		if ($template_fields !== false) {
			$rrd_field_names = array_rekey($template_fields, 'keyname', array('data_source_name'));
			$rrd_field_names_loaded = true;
		}
	}

	if (cacti_sizeof($results)) {
		/* create an array keyed off of each .rrd file */
		$rrd_update_array = array();
		foreach ($results as $item) {
			/* trim the default characters, but add single and double quotes */
			$value            = $item['output'];
			$unix_time        = $item['unix_time'];
			$rrd_path         = $item['rrd_path'];
			$rrd_name         = $item['rrd_name'];
			$local_data_id    = $item['local_data_id'];
			$data_template_id = $item['data_template_id'];
			$rrd_tmpl         = '';

			$rrd_update_array[$rrd_path]['local_data_id']    = $local_data_id;
			$rrd_update_array[$rrd_path]['data_template_id'] = $data_template_id;

			if ((is_numeric($value)) || ($value == 'U' && $rrd_name != '')) {
				/* single one value output */
				$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = $value;
			} elseif (is_hexadecimal($value)) {
				/**
				 * special case of one value output: hexadecimal to decimal conversion
				 * attempt to accommodate 32bit and 64bit systems
				 */
				$value = str_replace(' ', '', $value);

				if (strlen($value) <= 8 || ((2147483647+1) == intval(2147483647+1))) {
					$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = hexdec($value);
				} elseif (function_exists('bcpow')) {
					$dec    = 0;
					$vallen = strlen($value);

					for ($i = 1; $i <= $vallen; $i++) {
						$dec = bcadd($dec, bcmul(strval(hexdec($value[$i - 1])), bcpow('16', strval($vallen - $i))));
					}

					$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = $dec;
				} else {
					$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = 'U';
				}
			} elseif (strpos($value, ':') !== false) {
				/* multiple value output */
				$values = preg_split('/\s+/', $value);

				/* the orphan filter only applies to templated sources; query it once per data
				 * source (matching 1.2.30's per-instance form, no IN() list) and cache the result */
				if ($data_template_id > 0) {
					if (!array_key_exists($local_data_id, $unused_cache)) {
						$unused_cache[$local_data_id] = array_rekey(
							db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dtr.data_source_name
								FROM data_template_rrd AS dtr
								LEFT JOIN graph_templates_item AS gti
								ON dtr.id = gti.task_item_id
								WHERE dtr.local_data_id = ?
								AND gti.task_item_id IS NULL',
								array($local_data_id)),
							'data_source_name', 'data_source_name'
						);
					}

					$unused_data_source_names = $unused_cache[$local_data_id];
				} else {
					$unused_data_source_names = array();
				}

				/* the data template dictates field names; only a manual (data_template_id == 0)
				 * data source needs a per-instance data_name => data_source_name lookup, cached */
				if ($data_template_id == 0) {
					if (!array_key_exists($local_data_id, $nt_cache)) {
						$nt_cache[$local_data_id] = array_rekey(
							db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dif.data_name
								FROM data_template_rrd AS dtr
								INNER JOIN data_input_fields AS dif
								ON dtr.data_input_field_id = dif.id
								WHERE dtr.local_data_id = ?',
								array($local_data_id)),
							'data_name', 'data_source_name'
						);
					}

					$nt_rrd_field_names = $nt_cache[$local_data_id];
				} else {
					$nt_rrd_field_names = array();
				}

				foreach($values as $value) {
					$matches = explode(':', $value);

					if (cacti_sizeof($matches) == 2) {
						$field = '';

						if ($data_template_id > 0) {
							if (isset($rrd_field_names[$data_template_id . '_' . $matches[0]])) {
								$field = $rrd_field_names[$data_template_id . '_' . $matches[0]]['data_source_name'];
							}
						} elseif (isset($nt_rrd_field_names[$matches[0]])) {
							$field = $nt_rrd_field_names[$matches[0]];
						}

						if ($field === '') {
							continue;
						}

						if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field])) {
							continue;
						}

						cacti_log("Parsed MULTI output field '" . $matches[0] . ':' . $matches[1] . "' [map " . $matches[0] . '->' . $field . ']' , true, 'POLLER', ($debug ? POLLER_VERBOSITY_NONE:POLLER_VERBOSITY_HIGH));

						if (is_numeric($matches[1]) || ($matches[1] == 'U')) {
							$rrd_update_array[$rrd_path]['times'][$unix_time][$field] = $matches[1];
						} elseif ((function_exists('is_hexadecimal')) && (is_hexadecimal($matches[1]))) {
							$rrd_update_array[$rrd_path]['times'][$unix_time][$field] = hexdec($matches[1]);
						} else {
							$rrd_update_array[$rrd_path]['times'][$unix_time][$field] = 'U';
						}

						$rrd_tmpl .= ($rrd_tmpl != '' ? ':':'') . $field;

						$rrd_update_array[$rrd_path]['template'] = $rrd_tmpl;
					}
				}
			} else {
				/* invalid output: query once per data source (cached) the same way as above */
				if ($data_template_id > 0) {
					if (!array_key_exists($local_data_id, $unused_cache)) {
						$unused_cache[$local_data_id] = array_rekey(
							db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dtr.data_source_name
								FROM data_template_rrd AS dtr
								LEFT JOIN graph_templates_item AS gti
								ON dtr.id = gti.task_item_id
								WHERE dtr.local_data_id = ?
								AND gti.task_item_id IS NULL',
								array($local_data_id)),
							'data_source_name', 'data_source_name'
						);
					}

					$unused_data_source_names = $unused_cache[$local_data_id];

					/* expected field names for this template come from the static template cache */
					$nt_rrd_field_names = array();
					$prefix             = $data_template_id . '_';

					foreach ($rrd_field_names as $keyname => $mapping) {
						if (strpos($keyname, $prefix) === 0) {
							$nt_rrd_field_names[$mapping['data_source_name']] = $mapping['data_source_name'];
						}
					}
				} else {
					$unused_data_source_names = array();

					if (!array_key_exists($local_data_id, $nt_cache)) {
						$nt_cache[$local_data_id] = array_rekey(
							db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dif.data_name
								FROM data_template_rrd AS dtr
								INNER JOIN data_input_fields AS dif
								ON dtr.data_input_field_id = dif.id
								WHERE dtr.local_data_id = ?',
								array($local_data_id)),
							'data_name', 'data_source_name'
						);
					}

					$nt_rrd_field_names = $nt_cache[$local_data_id];
				}

				$expected = '';

				if (cacti_sizeof($nt_rrd_field_names)) {
					foreach($nt_rrd_field_names as $field) {
						if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field])) {
							continue;
						}

						$expected .= ($expected != '' ? ' ':'') . "$field:value";

						$rrd_update_array[$rrd_path]['times'][$unix_time][$field] = 'U';
						$rrd_tmpl .= ($rrd_tmpl != '' ? ':':'') . $field;
					}

					$rrd_update_array[$rrd_path]['template'] = $rrd_tmpl;
				}

				cacti_log(sprintf('WARNING: Invalid output! MULTI DS[%d] Encountered [%s] Expected[%s]', $item['local_data_id'], $value, $expected), false, 'POLLER');
			}

			/* fallback values */
			if ((!isset($rrd_update_array[$rrd_path]['times'][$unix_time])) && ($rrd_name != '')) {
				$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = 'U';
			} elseif ((!isset($rrd_update_array[$rrd_path]['times'][$unix_time])) && ($rrd_name == '')) {
				unset($rrd_update_array[$rrd_path]);
			}
		}

		/* make sure each .rrd file has complete data */
		$complete = array();

		foreach ($results as $item) {
			$unix_time = $item['unix_time'];
			$rrd_path  = $item['rrd_path'];
			$rrd_name  = $item['rrd_name'];

			if (isset($rrd_update_array[$rrd_path]['times'][$unix_time])) {
				/**
				 * Check to see if we have partial data sources.  If so
				 * we did not get a full update, so we should not be removing
				 * those data sources from the $rrd_update_array yet.
				 */
				if ($item['rrd_num'] <= cacti_sizeof($rrd_update_array[$rrd_path]['times'][$unix_time])) {
					$complete[$item['local_data_id']][$unix_time] = true;
				} else {
					unset($rrd_update_array[$rrd_path]['times'][$unix_time]);
				}
			}
		}

		/* process dsstats information */
		dsstats_poller_output($rrd_update_array);
		dsdebug_poller_output($rrd_update_array);

		api_plugin_hook_function('poller_output', $rrd_update_array);

		if (boost_poller_on_demand($results)) {
			$rrds_processed = rrdtool_function_update($rrd_update_array, $rrdtool_pipe, $unused_cache, $updated);
		} else {
			// Boost owns a separate copy of these samples.
			$updated = $complete;
		}

		// Delete only selected samples whose write succeeded; newer samples may have arrived.
		$delete_params = array();
		$deleted_rows  = 0;
		$retry_pending = false;
		foreach ($results as $item) {
			if (isset($updated[$item['local_data_id']][$item['unix_time']])) {
				$delete_params[] = $item['local_data_id'];
				$delete_params[] = $item['rrd_name'];
				$delete_params[] = $item['time'];
			} elseif (isset($complete[$item['local_data_id']][$item['unix_time']])) {
				$retry_pending = true;
			}

			if (cacti_sizeof($delete_params) == 3000) {
				if (db_execute_prepared('DELETE FROM poller_output WHERE (local_data_id, rrd_name, time) IN (' .
					implode(',', array_fill(0, 1000, '(?, ?, ?)')) . ')', $delete_params)) {
					$deleted_rows += 1000;
				} else {
					$retry_pending = true;
				}
				$delete_params = array();
			}
		}

		if (cacti_sizeof($delete_params)) {
			$delete_count = intdiv(cacti_sizeof($delete_params), 3);
			if (db_execute_prepared('DELETE FROM poller_output WHERE (local_data_id, rrd_name, time) IN (' .
				implode(',', array_fill(0, $delete_count, '(?, ?, ?)')) . ')', $delete_params)) {
				$deleted_rows += $delete_count;
			} else {
				$retry_pending = true;
			}
		}

		$results = NULL;
		$rrd_update_array = NULL;

		/* to much records in poller_output, process in chunks */
		$rows = db_fetch_cell('SELECT COUNT(local_data_id)
			FROM poller_output');

		/* to much records in poller_output, process in chunks */
		if ($rows && $remainder == $max_rows && !$retry_pending) {
			$running = db_fetch_cell('SELECT COUNT(*)
				FROM poller_time
				WHERE end_time = "0000-00-00"');

			if ($deleted_rows > 0) {
				$rrds_processed += process_poller_output($rrdtool_pipe, $rows < $max_rows ? $rows : $max_rows);
			}

			if ($running == 0 && !$checked_bad) {
				// Remove recently deleted items from the poller_output table
				db_execute('DELETE FROM poller_output WHERE local_data_id NOT IN (SELECT id FROM data_local)');

				// Identify data sources that are somehow not aligned
				$items = db_fetch_assoc('SELECT rrd_num,
					COUNT(DISTINCT po.local_data_id, po.rrd_name) AS ids, dt.name, dl.host_id,
					GROUP_CONCAT(DISTINCT po.local_data_id) AS local_data_ids
					FROM poller_output AS po
					LEFT JOIN poller_item AS pi
					ON po.local_data_id = pi.local_data_id
					LEFT JOIN data_local AS dl
					ON po.local_data_id = dl.id
					LEFT JOIN data_template AS dt
					ON dl.data_template_id = dt.id
					GROUP BY po.local_data_id
					HAVING rrd_num IS NULL OR rrd_num != ids
					ORDER BY dt.name');

				if (cacti_sizeof($items)) {
					cacti_log(sprintf('WARNING: There are %s Data Sources not returning all data leaving rows in the poller output table.  Details to follow.', cacti_sizeof($items)), false, 'POLLER');
					$prevName = '';
					foreach($items as $item) {
						if ($prevName != $item['name']) {
							cacti_log(sprintf('WARNING: Data Template \'%s\' is impacted by lack of complete information', $item['name']), false, 'POLLER');
							$prevName = $item['name'];
						}

						$ids = explode(',', $item['local_data_ids']);

						db_execute_prepared('DELETE FROM poller_output WHERE local_data_id IN(' . implode(',', array_fill(0, cacti_sizeof($ids), '?')) . ')', $ids);
					}
				}

				$checked_bad = true;
			}
		}
	}

	return $rrds_processed;
}

/**
 * Place the cacti website in the poller_resource_cache for remote pollers to consume. Used as
 * part of Cacti's lib functionality.
 *
 * @param int $poller_id The id of the poller. 1 is the main system.
 *
 * @return void Bool.
 */
function update_resource_cache($poller_id = 1) {
	global $config, $remote_db_cnn_id;

	if ($config['cacti_server_os'] == 'win32') {
		return;
	}

	if ($poller_id == 1) {
		$conn = false;
	} else {
		$conn = $remote_db_cnn_id;
	}

	$mpath = $config['base_path'];
	$spath = $config['scripts_path'];
	$rpath = $config['resource_path'];

	$excluded_extensions = array('tar', 'gz', 'zip', 'tgz', 'ttf', 'z', 'exe', 'pack', 'swp', 'swo');
	$excluded_dirs       = array('.git', 'log', '.gitattributes', '.github');

	$paths = array(
		'base'     => array('recursive' => false, 'path' => $mpath),
		'scripts'  => array('recursive' => true,  'path' => $spath),
		'resource' => array('recursive' => true,  'path' => $rpath),
		'lib'      => array('recursive' => true,  'path' => $mpath . '/lib'),
		'include'  => array('recursive' => true,  'path' => $mpath . '/include'),
		'install'  => array('recursive' => true,  'path' => $mpath . '/install'),
		'formats'  => array('recursive' => true,  'path' => $mpath . '/formats'),
		'locales'  => array('recursive' => true,  'path' => $mpath . '/locales'),
		'images'   => array('recursive' => true,  'path' => $mpath . '/images'),
		'mibs'     => array('recursive' => true,  'path' => $mpath . '/mibs'),
		'cli'      => array('recursive' => true,  'path' => $mpath . '/cli')
	);

	$pollers = db_fetch_cell('SELECT COUNT(*) FROM poller WHERE disabled=""', '', true, $conn);

	if ($poller_id == 1 && $pollers > 1) {
		foreach($paths as $type => $path) {
			if (is_readable($path['path'])) {
				$pathinfo = pathinfo($path['path']);
				if (isset($pathinfo['extension'])) {
					$extension = strtolower($pathinfo['extension']);
				} else {
					$extension = '';
				}

				/* exclude spurious extensions directories */
				$exclude = false;
				if (array_search($extension, $excluded_extensions, true) !== false) {
					$exclude = true;
				}

				if (array_search(basename($path['path']), $excluded_dirs, true) !== false) {
					$exclude = true;
				}

				if (!$exclude) {
					cache_in_path($path['path'], $type, $path['recursive']);
				}
			} else {
				cacti_log('ERROR: Unable to read the ' . $type . " path '" . $path['path'] . "'", false, 'REPLICATE');
			}
		}

		/* handle plugin paths, a directory this account cannot list is skipped */
		$files_and_dirs = is_readable($mpath . '/plugins') ? scandir($mpath . '/plugins') : false;

		if ($files_and_dirs === false) {
			cacti_log("ERROR: Unable to read the plugin path '" . $mpath . "/plugins'", false, 'REPLICATE');

			$files_and_dirs = array();
		}

		$files_and_dirs = array_diff($files_and_dirs, array('..', '.'));

		if (cacti_sizeof($files_and_dirs)) {
			foreach($files_and_dirs as $path) {
				if (is_dir($mpath . '/plugins/' . $path)) {
					if (file_exists($mpath . '/plugins/' . $path . '/INFO')) {
						$info = parse_ini_file($mpath . '/plugins/' . $path . '/INFO', true);
						$dir_exclusions  = array('..', '.', '.git', '.github', '.gitattributes', 'tests');
						$file_exclusions = $excluded_extensions;

						if (isset($info['info']['nosync'])) {
							$exclude_paths = explode(',', $info['info']['nosync']);
							if (cacti_sizeof($exclude_paths)) {
								foreach($exclude_paths as $epath) {
									if (strpos($epath, '*.') !== false) {
										$file_exclusions[] = trim(str_replace('*.', '', $epath));
									} else {
										$dir_exclusions[]  = trim($epath);
									}
								}
							}
						}

						$fod = is_readable($mpath . '/plugins/' . $path) ? scandir($mpath . '/plugins/' . $path) : false;

						if ($fod === false) {
							cacti_log("ERROR: Unable to read the plugin path '" . $mpath . '/plugins/' . $path . "'", false, 'REPLICATE');

							continue;
						}

						$fod = array_diff($fod, $dir_exclusions);
						if (cacti_sizeof($fod)) {
							foreach($fod as $file_or_dir) {
								$fpath = $mpath . '/plugins/' . $path . '/' . $file_or_dir;
								if (is_dir($fpath)) {
									cache_in_path($fpath, $path . '_' . basename($file_or_dir), true);
								} else {
									$pathinfo = pathinfo($fpath);

									if (isset($pathinfo['extension'])) {
										$extension = strtolower($pathinfo['extension']);
									} else {
										$extension = '';
									}

									/* exclude spurious extensions */
									$exclude = false;
									if (array_search($extension, $file_exclusions, true) !== false) {
										$exclude = true;
									}

									if (!$exclude) {
										cache_in_path($fpath, 'plugins', false);
									}
								}
							}
						}
					} else {
						cacti_log("WARNING: INFO file does not exist for plugin directory '" . $mpath . '/plugins/' . $path . "'", false, 'REPLICATE');
					}
				} else {
					cache_in_path($mpath . '/plugins/' . $path, 'plugins', false);
				}
			}
		}

		/* purge old entries, including any that predate an exclusion rule (for
		 * example a plugin's tests/ tree cached before it was excluded) whose
		 * source files still exist on disk and would otherwise never be dropped */
		$cache = db_fetch_assoc('SELECT path FROM poller_resource_cache');
		if (cacti_sizeof($cache)) {
			foreach($cache as $item) {
				if (!file_exists($item['path']) || should_ignore_from_replication($item['path'])) {
					db_execute_prepared('DELETE FROM poller_resource_cache
						WHERE `path` = ?',
						array($item['path']));
				}
			}
		}
	} elseif ($poller_id > 1 && $config['connection'] == 'online') {
		if (read_config_option('disable_cache_replication') == 'on') {
			cacti_log('NOTE: Resource Cache Replication is currently Disabled!  Skipping Replication.', true, 'REPLICATE');
			return false;
		}

		$paths['plugins'] = array('recursive' => true, 'path' => $mpath . '/plugins');
		$plugin_paths = db_fetch_assoc('SELECT resource_type, `path`
			FROM poller_resource_cache
			WHERE `path` LIKE "plugins/%"', true, $conn);

		if (cacti_sizeof($plugin_paths)) {
			foreach ($plugin_paths as $path) {
				// Skip excluded rows (e.g. plugins/foo/tests/Bar.php) so the
				// collector never materializes their parent directories before
				// resource_cache_out() declines to write the files themselves.
				if (should_ignore_from_replication($path['path']) || resource_cache_resolve_path($path['path'], $mpath) === false) {
					continue;
				}

				$paths[$path['resource_type']] = array('recursive' => false, 'path' => dirname($mpath . '/' . $path['path']));
			}
		}

		foreach($paths as $type => $path) {
			if (!file_exists($path['path'])) {
				cacti_log('INFO: Attempting to create directory \'' . $path['path'] . '\'', false, 'REPLICATE');
				@mkdir($path['path'], 0755, true);
			}

			if (is_writable($path['path'])) {
				resource_cache_out($type, $path);
			} else {
				cacti_log('FATAL: Unable to write to the ' . $type . " path '" . $path['path'] . "'", false, 'REPLICATE');
			}
		}
	}
}

/**
 * Check to see if the directory in question has changed. If so, send its data into the resource
 * cache table. Used as part of Cacti's lib functionality.
 *
 * @param string $path The path to look for changes.
 * @param string $type The patch types being cached.
 * @param bool $recursive Should the path be scanned recursively.
 *
 * @return void No value is returned.
 */
function cache_in_path($path, $type, $recursive = true) {
	global $config;

	// Skip tooling/dev artifacts (.gitignore, .mdlrc, tests/, ...) up front.
	// update_db_from_path() never caches them, so without this a poll would
	// re-log and re-process each one every cycle (its md5 is never stored, so
	// it is always re-detected as "changed").
	if (should_ignore_from_replication($path)) {
		return;
	}

	if (is_dir($path)) {
		$curr_md5 = md5sum_path($path, $recursive);

		if ($curr_md5 === false) {
			return;
		}

		$settings_path = "md5dirsum_$type";
		$last_md5      = read_config_option($settings_path);

		if (empty($last_md5) || $last_md5 != $curr_md5) {
			cacti_log('Type:' . $type . ', Path:' . $path . ', Last MD5:' . $last_md5 . ', Curr MD5:' . $curr_md5, false, 'REPLICATE', POLLER_VERBOSITY_MEDIUM);
			cacti_log("NOTE: Detecting Resource Change.  Updating Resource Cache for '$path'", false, 'REPLICATE');

			/**
			 * An entry whose save fails is logged and skipped, and the marker is
			 * held back so the next scan retries it.  The retry is cheap: files
			 * whose cached checksum already matches are not written again.
			 */
			if (!update_db_from_path($path, $type, $recursive)) {
				return;
			}
		}

		set_config_option($settings_path, $curr_md5);
	} else {
		$spath = ltrim(trim(str_replace($config['base_path'], '', $path), '/ \\'), '/ \\');
		$excluded_extensions = array('tar', 'gz', 'zip', 'tgz', 'ttf', 'z', 'exe', 'pack', 'swp', 'swo');
		$excluded_dirs_files = array('.git', '.travis.yml', '.gitattributes', '.github');
		$pathinfo = pathinfo($path);

		if (isset($pathinfo['extension'])) {
			$extension = strtolower($pathinfo['extension']);
		} else {
			$extension = '';
		}

		/* exclude spurious extensions directories */
		$exclude = false;
		if (array_search($extension, $excluded_extensions, true) !== false) {
			$exclude = true;
		}

		if (basename($path) == 'config.php' && strpos($path, 'plugins') !== false) {
			// Allow replication of plugin based config.php files
			$exclude = false;
		} elseif (basename($path) == 'config_local.php') {
			// Don't cache a plugin config_local.php
			$exclude = true;
		} elseif (basename($path) == 'config.php') {
			// Don't cache Cacti's config.php
			$exclude = true;
		} elseif (array_search(basename($path), $excluded_dirs_files, true) !== false) {
			$exclude = true;
		}

		/* exclude spurious extensions */
		if (!$exclude) {
			$curr_md5 = md5_file($path);
			$last_md5 = db_fetch_cell_prepared('SELECT md5sum FROM poller_resource_cache WHERE path = ?', array($spath));

			if (substr($spath, 0, 8) == 'plugins/') {
				$ppath = $config['base_path'] . '/'. $spath;
			} else {
				$ppath = $spath;
			}

			if (empty($last_md5) || $last_md5 != $curr_md5) {
				cacti_log("NOTE: Detecting Resource Change.  Updating Resource Cache for '$ppath'", false, 'REPLICATE');
				update_db_from_path($path, $type, $recursive);
			}
		}
	}
}

/**
 * Store the actual file in the databases resource cache. Skip the include/config.php if it
 * exists. Used as part of Cacti's lib functionality.
 *
 * @param string $path The path to look for changes.
 * @param string $type The patch types being cached.
 * @param bool $recursive Should the path be scanned recursively.
 *
 * @return (bool) false when an entry must be retried on the next scan
 */
function update_db_from_path($path, $type, $recursive = true) {
	global $config;

	$excluded_extensions = array('tar', 'gz', 'zip', 'tgz', 'ttf', 'z', 'exe', 'pack', 'swp', 'swo');

	if (is_dir($path)) {
		$pobject = dir($path);

		// md5sum_path() leaves a directory it cannot open out of the checksum, so skip it here too.
		if ($pobject === false) {
			cacti_log("WARNING: Unable to open directory '$path' for the resource cache", false, 'REPLICATE');

			return true;
		}

		$success = true;

		while (($entry = $pobject->read()) !== false) {
			if (!should_ignore_from_replication($entry)) {
				$spath = ltrim(trim(str_replace($config['base_path'], '', $path), '/ \\') . '/' . $entry, '/ \\');

				if (is_dir($path . DIRECTORY_SEPARATOR . $entry)) {
					if ($recursive && !update_db_from_path($path . DIRECTORY_SEPARATOR . $entry, $type, true)) {
						$success = false;
					}
				} elseif (basename($spath) == 'config.php' && strpos($path, 'plugins') === false) {
					// Don't cache Cacti's config.php
					continue;
				} elseif (basename($path) == '.travis.yml') {
					continue;
				} else {
					$pathinfo = pathinfo($entry);
					if (isset($pathinfo['extension'])) {
						$extension = strtolower($pathinfo['extension']);
					} else {
						$extension = '';
					}

					/* exclude spurious extensions */
					if (array_search($extension, $excluded_extensions, true) !== false) {
						continue;
					}

					if (!poller_cache_resource_file($path . DIRECTORY_SEPARATOR . $entry, $spath, $type)) {
						$success = false;
					}
				}
			}
		}

		$pobject->close();

		return $success;
	} else {
		if (!should_ignore_from_replication($path)) {
			$pathinfo = pathinfo($path);
			if (isset($pathinfo['extension'])) {
				$extension = strtolower($pathinfo['extension']);
			} else {
				$extension = '';
			}

			/* exclude spurious extensions */
			if (array_search($extension, $excluded_extensions, true) === false) {
				$spath = ltrim(trim(str_replace($config['base_path'], '', $path), '/ \\'), '/ \\');

				return poller_cache_resource_file($path, $spath, $type);
			}
		}
	}

	return true;
}

/**
 * poller_cache_resource_file - store one resource and its checksum from the
 *   same read.  An entry that is not readable is logged and skipped;
 *   md5sum_path() leaves it out of the directory checksum too, so it is cached
 *   once the checksum changes when it becomes readable.  A row whose checksum
 *   and permissions already match is not written again.
 *
 * @param  (string) $path          - The file to store
 * @param  (string) $relative_path - The path of the file below the Cacti base path
 * @param  (string) $type          - The resource type being cached
 *
 * @return (bool) false when the entry must be retried on the next scan
 */
function poller_cache_resource_file($path, $relative_path, $type) {
	if (!is_readable($path)) {
		cacti_log("WARNING: Unable to read '$path' into the resource cache", false, 'REPLICATE');

		return true;
	}

	$contents = file_get_contents($path);

	if ($contents === false) {
		cacti_log("WARNING: Unable to read '$path' into the resource cache", false, 'REPLICATE');

		return false;
	}

	$md5sum = md5($contents); // NOSONAR: change-detection checksum of the file contents, not a security control

	$attributes = fileperms($path) ?: 33188;

	$cached = db_fetch_row_prepared('SELECT md5sum, attributes
		FROM poller_resource_cache
		WHERE `path` = ?',
		array($relative_path));

	if (is_array($cached) && isset($cached['md5sum']) && $cached['md5sum'] === $md5sum && (int) $cached['attributes'] === $attributes) {
		return true;
	}

	$saved = db_execute_prepared('INSERT INTO poller_resource_cache
		(path, resource_type, md5sum, update_time, attributes, contents)
		VALUES (?, ?, ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE resource_type = VALUES(resource_type), md5sum = VALUES(md5sum),
			update_time = VALUES(update_time), attributes = VALUES(attributes), contents = VALUES(contents)',
		array($relative_path, $type, $md5sum, date('Y-m-d H:i:s'), $attributes, base64_encode($contents)),
		true
	) !== false;

	if (!$saved) {
		cacti_log("WARNING: Unable to save '$path' into the resource cache", false, 'REPLICATE');
	}

	return $saved;
}

/**
 * Returns the full name of a file in the resource cache. The stored path is
 * relative to the Cacti directory and has to stay inside it.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $relative_path The path from the resource cache.
 * @param string $base_path     The Cacti directory.
 *
 * @return string|bool The full name, or false when the path is not usable.
 */
function resource_cache_resolve_path($relative_path, $base_path) {
	$normalized = str_replace('\\', '/', (string) $relative_path);

	if (strpos($normalized, "\0") !== false || preg_match('/^[a-zA-Z]:/', $normalized)) {
		return false;
	}

	/* an empty part also covers an empty and an absolute path */
	foreach (explode('/', $normalized) as $part) {
		if ($part === '' || $part === '.' || $part === '..') {
			return false;
		}
	}

	return $base_path . DIRECTORY_SEPARATOR . $relative_path;
}

/**
 * Push the cache from the cacti database to the remote database. Check PHP files for errors
 * before placing them on the remote pollers file system. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $type The path type being cached.
 * @param string $path The path to store the contents.
 *
 * @return void No value is returned.
 */
function resource_cache_out($type, $path) {
	global $config, $remote_db_cnn_id;

	$settings_path = "md5dirsum_$type";
	$php_path      = read_config_option('path_php_binary');
	$last_md5      = read_config_option($settings_path);
	$curr_md5      = md5sum_path($path['path'], $path['recursive']);

	if (empty($last_md5) || $last_md5 != $curr_md5) {
		$entries = db_fetch_assoc_prepared('SELECT id, `path`, md5sum, attributes
			FROM poller_resource_cache
			WHERE resource_type = ?',
			array($type), true, $remote_db_cnn_id);

		if (cacti_sizeof($entries)) {
			foreach($entries as $e) {
				if ($e['path'] === null || $e['path'] === '' || should_ignore_from_replication($e['path'])) {
					continue;
				}

				// Earlier releases stored unreadable source files with an empty checksum and no contents.
				if ($e['md5sum'] === null || $e['md5sum'] === '') {
					continue;
				}

				$mypath = resource_cache_resolve_path($e['path'], $config['base_path']);

				if ($mypath === false) {
					cacti_log("WARNING: Ignoring a resource cache entry outside of the Cacti directory", false, 'REPLICATE');

					continue;
				}

				if (file_exists($mypath)) {
					$md5sum = md5_file($mypath);
				} else {
					$md5sum = '';
				}

				if (!is_dir(dirname($mypath))) {
					mkdir(dirname($mypath), 0755, true);
				}

				if (is_dir(dirname($mypath))) {
					if ($md5sum != $e['md5sum'] && $e['path'] != 'include/config.php') {
						// If for some reason, the attributes are empty, assume 0644
						$attributes = empty($e['attributes']) ? 33188 : $e['attributes'];

						$extension = substr(strrchr($e['path'], '.'), 1);
						$exit      = -1;
						$encoded   = db_fetch_cell_prepared('SELECT contents
							FROM poller_resource_cache
							WHERE id = ?',
							array($e['id']), '', true, $remote_db_cnn_id);
						$contents = is_string($encoded) ? base64_decode($encoded, true) : false;

						if ($contents === false || md5($contents) !== $e['md5sum']) { // NOSONAR: content checksum, not a security control
							cacti_log("WARNING: Unable to verify cached contents for '$mypath'", false, 'REPLICATE');

							continue;
						}

						/* if the file type is PHP check syntax */
						if ($extension == 'php' && $contents != '') {
							// Executable check
							$executable = false;
							if (strpos($e['path'], 'lib/poller.php') === false) {
								if (strpos($contents, '#!/usr/bin/env php') !== false) {
									$executable = true;
								} elseif (strpos($contents, '#!/usr/bin/php') !== false) {
									$executable = true;
								}
							}

							$tmpdir = sys_get_temp_dir();
							$tmpfile = tempnam($tmpdir,'ccp');

							if ((is_writeable($tmpdir) && !file_exists($tmpfile)) || (file_exists($tmpfile) && is_writable($tmpfile))) {
								if (file_put_contents($tmpfile, $contents) !== false) {
									// GHSA-4p7f-qcc2-vmx7: run the admin-set path_php_binary shell-free with discrete
									// args so a value like "php -r ..." or a path containing spaces cannot inject
									// extra PHP options at this sink.
									$syntax_output = array();
									$exit          = cacti_exec($php_path, array('-l', $tmpfile), $syntax_output);
									$output        = implode("\n", $syntax_output);

									if ($exit == 0) {
										cacti_log("INFO: Updating '$mypath' from Cache!", false, 'REPLICATE');

										if (is_writable($mypath) || (!file_exists($mypath) && is_writable(dirname($mypath)))) {
											file_put_contents($mypath, $contents);

											if ($executable) {
												$attributes = 33261;
											}

											chmod($mypath, $attributes);

											if (fileperms($mypath) != $attributes) {
												cacti_log("WARNING: Cache cannot update permissions on '$mypath'", false, 'REPLICATE');
											}
										} else {
											cacti_log("ERROR: Cache in cannot write to '$mypath', purge this location", false, 'REPLICATE');
										}
									} else {
										cacti_log("ERROR: PHP Source File '$mypath' from Cache has an error while checking syntax ($exit) while executing: '$php_path -l $tmpfile'", false, 'REPLICATE');
										cacti_log("ERROR: PHP Source File '$mypath'': " . str_replace("\n", ' ', str_replace("\t", ' ', $output)), false, 'REPLICATE');
									}

									unlink($tmpfile);
								} else {
									cacti_log("ERROR: Unable to write file '" . $tmpfile . "' for PHP Syntax verification", false, 'REPLICATE');
								}
							} else {
								cacti_log("ERROR: Cache in cannot write to '" . $tmpfile . "', purge this location", false, 'REPLICATE');
							}
						} elseif (is_writeable($mypath) || (!file_exists($mypath) && is_writable(dirname($mypath)))) {
							cacti_log("INFO: Updating '" . $mypath . "' from Cache!", false, 'REPLICATE');

							file_put_contents($mypath, $contents);

							if ($attributes != 0) {
								chmod($mypath, $attributes);

								if (fileperms($mypath) != $attributes) {
									cacti_log("WARNING: Cache cannot update permissions on '$mypath'", false, 'REPLICATE');
								}
							}
						} else {
							cacti_log("ERROR: Cache in cannot write to '" . $mypath . "', purge this location", false, 'REPLICATE');
						}
					}
				} else {
					cacti_log("ERROR: Directory does not exist '" . dirname($mypath) . "'", false, 'REPLICATE');
				}
			}
		}
	}
}

/**
 * Get a recursive md5sum on an entire directory. Used as part of Cacti's lib functionality.
 *
 * @param string $path The path to check for the md5sum.
 * @param bool $recursive The path should be verified recursively.
 *
 * @return void Mixed.
 */
function md5sum_path($path, $recursive = true) {
    if (!is_dir($path)) {
        return false;
    }

    $filemd5s = array();
    $pobject = dir($path);

	if ($pobject === false) {
		return false;
	}

	$excluded_extensions = array('tar', 'gz', 'zip', 'tgz', 'ttf', 'z', 'exe', 'pack', 'swp', 'swo');

    while (($entry = $pobject->read()) !== false) {
		if (!should_ignore_from_replication($entry)) {
			$pathinfo = pathinfo($entry);
			if (isset($pathinfo['extension'])) {
				$extension = strtolower($pathinfo['extension']);
			} else {
				$extension = '';
			}

			/* exclude spurious extensions */
			if (array_search($extension, $excluded_extensions, true) !== false) {
				continue;
			}

			// An entry that cannot be read is logged and left out of the checksum, so it cannot stop the rest of the tree from replicating.
			if (is_dir($path . DIRECTORY_SEPARATOR . $entry) && $recursive) {
				$hash = md5sum_path($path . DIRECTORY_SEPARATOR . $entry, $recursive);
			} elseif (is_dir($path . DIRECTORY_SEPARATOR . $entry)) {
				// Ignore directories who are not recursive
				continue;
			} elseif (is_readable($path . DIRECTORY_SEPARATOR . $entry)) {
				$hash = md5_file($path . DIRECTORY_SEPARATOR . $entry);
			} else {
				cacti_log('WARNING: Unable to read file \'' . $path . DIRECTORY_SEPARATOR . $entry . '\' into Cacti resource cache.', false, 'REPLICATE');
				continue;
			}

			if ($hash === false) {
				cacti_log('WARNING: Unable to calculate resource checksum for \'' . $path . DIRECTORY_SEPARATOR . $entry . '\'.', false, 'REPLICATE');
				continue;
			}

			$filemd5s[] = $hash;
         }
    }

    $pobject->close();

    return md5(implode('', $filemd5s));
}

/**
 * Given the device or poller_id connect to the data collector. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $device_or_poller Device_or_poller - the id of the object.
 * @param bool $is_poller Is_poller - don't let cacti guess, the id is a poller.
 *
 * @return bool|resource The connection or false when the connection fails.
 */
function poller_push_to_remote_db_connect($device_or_poller, $is_poller = false) {
	global $config;
	static $device_poller_ids = array();

	$rcnn_id = false;

	if ($is_poller) {
		$poller_id = $device_or_poller;
	} elseif (!isset($device_poller_ids[$device_or_poller])) {
		$poller_id = db_fetch_cell_prepared('SELECT poller_id
			FROM host
			WHERE id = ?',
			array($device_or_poller));

		if (!empty($poller_id)) {
			$device_poller_ids[$device_or_poller] = $poller_id;
		} elseif ($config['poller_id'] > 1) {
			$poller_id = $config['poller_id'];
			$device_poller_ids[$device_or_poller] = $poller_id;
		}
	} else {
		$poller_id = $device_poller_ids[$device_or_poller];
	}

	if ($poller_id > 1) {
		$rcnn_id = poller_connect_to_remote($poller_id);
	}

	return $rcnn_id;
}

/**
 * This function connects to the remote data collector and returns either false or the connection
 * resource. Used as part of Cacti's lib functionality.
 *
 * @param int $poller_id Poller_id - the remote poller id.
 *
 * @return bool|resource The connection or false when the connection fails.
 */
function poller_connect_to_remote($poller_id) {
	global $config, $local_db_cnn_id;

	if ($poller_id == 1) {
		return false;
	}

	if ($config['poller_id'] > 1 && $config['poller_id'] == $poller_id) {
		return $local_db_cnn_id;
	}

	if ($config['poller_id'] == 1) {
		$cinfo = db_fetch_row_prepared('SELECT *
			FROM poller
			WHERE id = ?',
			array($poller_id));

		if (!cacti_sizeof($cinfo)) {
			cacti_log('ERROR: Remote Data Collector ID[' . $poller_id . '] to be Sync\'d does not exist!', false, 'REPLICATE');
			raise_message('poller_notfound');
			return false;
		}

		if ($cinfo['dbhost'] == 'localhost' || $cinfo['dbhost'] == '127.0.0.1') {
			return false;
		}

		$rcnn_id = db_connect_real(
			$cinfo['dbhost'],
			$cinfo['dbuser'],
			$cinfo['dbpass'],
			$cinfo['dbdefault'],
			'mysql',
			$cinfo['dbport'],
			$cinfo['dbretries'],
			$cinfo['dbssl'],
			$cinfo['dbsslkey'],
			$cinfo['dbsslcert'],
			$cinfo['dbsslca']);

		if (!is_object($rcnn_id)) {
			cacti_log('ERROR: Unable to connect to Remote Data Collector ' . $cinfo['name'], false, 'REPLICATE');
			raise_message('poller_noconnect');
			return false;
		}
	} else {
		// We only allow sync from the main cacti server
		raise_message('poller_nosync');
		return false;
	}

	return $rcnn_id;
}

/**
 * Remove poller items from a Remote Data Collector that the main server no longer has.
 * Used as part of Cacti's poller functionality.
 *
 * @param mixed $conn The connection of the Remote Data Collector.
 * @param mixed $data The poller items that the collector must keep, false for a failed read.
 * @param int $remote_poller_id The ID of the Remote Data Collector.
 *
 * @return void No value is returned.
 */
function replicate_out_stale_poller_items($conn, $data, $remote_poller_id) {
	/* replicate_out_table() leaves the table alone after a failed read and clears it when there is nothing to keep */
	if (!cacti_sizeof($data)) {
		return;
	}

	$current = array();

	foreach ($data as $item) {
		$current[$item['local_data_id'] . ':' . strtolower($item['rrd_name'])] = true;
	}

	$items = db_fetch_assoc('SELECT local_data_id, rrd_name FROM poller_item', false, $conn);
	$stale = array();

	if (cacti_sizeof($items)) {
		foreach ($items as $item) {
			$key = $item['local_data_id'] . ':' . strtolower($item['rrd_name']);

			if (!isset($current[$key])) {
				$stale[$key] = $item;
			}
		}
	}

	foreach (array_chunk($stale, 500, true) as $chunk) {
		/* an item saved since $data was read is not stale, it is stored on the main server before the collector */
		$saved = db_fetch_assoc_prepared('SELECT local_data_id, rrd_name
			FROM poller_item
			WHERE poller_id = ?
			AND local_data_id IN (' . implode(', ', array_map('intval', array_column($chunk, 'local_data_id'))) . ')',
			array($remote_poller_id));

		if (!is_array($saved)) {
			cacti_log('WARNING: Unable to read poller_item, keeping the stale items of Remote Poller ' . $remote_poller_id, false, 'REPLICATE');

			return;
		}

		foreach ($saved as $item) {
			unset($chunk[$item['local_data_id'] . ':' . strtolower($item['rrd_name'])]);
		}

		if (!cacti_sizeof($chunk)) {
			continue;
		}

		$params = array();

		foreach ($chunk as $item) {
			$params[] = $item['local_data_id'];
			$params[] = $item['rrd_name'];
		}

		db_execute_prepared('DELETE FROM poller_item
			WHERE (local_data_id, rrd_name) IN (' . implode(', ', array_fill(0, cacti_sizeof($chunk), '(?, ?)')) . ')',
			$params, true, $conn);
	}
}

/**
 * This function sends table changes from the resource cache to the remote database. This happens
 * as a result of a full sync within Cacti. Used as part of Cacti's lib functionality.
 *
 * @param int $remote_poller_id Remote_poller_id - the poller to send data to.
 * @param string $class Class - the class of data to push to the poller.
 *
 * @return bool Bool.
 */
function replicate_out($remote_poller_id = 1, $class = 'all') {
	global $config;

	replicate_log('Attempting to replicate to Poller ' . $remote_poller_id);

	$rcnn_id = poller_connect_to_remote($remote_poller_id);

	if ($rcnn_id === false) {
		replicate_log('Failed to connect to Poller ' . $remote_poller_id . ' Database');
		return false;
	}

	// Start Push Replication
	if ($class == 'all' || $class == 'settings') {
		$data = db_fetch_assoc('SELECT *
			FROM settings
			WHERE name NOT LIKE "%_lastrun%"
			AND name NOT LIKE "path_%"
			AND name NOT LIKE "%_path"
			AND name NOT LIKE "stats%"
			AND name != "rrdtool_version"
			AND name NOT LIKE "poller_replicate%"
			AND name NOT LIKE "install%"
			AND name != "poller_enabled"
			AND name NOT LIKE "md5dirsum%"');
		replicate_table_to_poller($rcnn_id, $data, 'settings');

		replicate_out_admin_notifications($rcnn_id, $remote_poller_id);
	}

	// Core tables
	if ($class == 'all') {
		$data = db_fetch_assoc('SELECT * FROM automation_graph_rule_items');
		replicate_out_table($rcnn_id, $data, 'automation_graph_rule_items', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM automation_graph_rules');
		replicate_out_table($rcnn_id, $data, 'automation_graph_rules', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM automation_match_rule_items');
		replicate_out_table($rcnn_id, $data, 'automation_match_rule_items', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM automation_snmp');
		replicate_out_table($rcnn_id, $data, 'automation_snmp', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM automation_snmp_items');
		replicate_out_table($rcnn_id, $data, 'automation_snmp_items', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM automation_templates');
		replicate_out_table($rcnn_id, $data, 'automation_templates', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM automation_tree_rule_items');
		replicate_out_table($rcnn_id, $data, 'automation_tree_rule_items', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM automation_tree_rules');
		replicate_out_table($rcnn_id, $data, 'automation_tree_rules', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM data_input');
		replicate_out_table($rcnn_id, $data, 'data_input', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM host_template');
		replicate_out_table($rcnn_id, $data, 'host_template', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM host_template_graph');
		replicate_out_table($rcnn_id, $data, 'host_template_graph', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM host_template_snmp_query');
		replicate_out_table($rcnn_id, $data, 'host_template_snmp_query', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM snmp_query');
		replicate_out_table($rcnn_id, $data, 'snmp_query', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM data_input_fields');
		replicate_out_table($rcnn_id, $data, 'data_input_fields', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM poller');
		replicate_out_table($rcnn_id, $data, 'poller', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM version');
		replicate_out_table($rcnn_id, $data, 'version', $remote_poller_id);
	}

	// Plugin tables
	if ($class == 'all' || $class == 'plugins') {
		$data = db_fetch_assoc('SELECT * FROM plugin_config');
		replicate_out_table($rcnn_id, $data, 'plugin_config', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM plugin_hooks');
		replicate_out_table($rcnn_id, $data, 'plugin_hooks', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM plugin_realms');
		replicate_out_table($rcnn_id, $data, 'plugin_realms', $remote_poller_id);
	}

	// Auth tables
	if ($class == 'all' || $class == 'auth') {
		$data = db_fetch_assoc('SELECT * FROM user_auth');
		replicate_out_table($rcnn_id, $data, 'user_auth', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM user_auth_group');
		replicate_out_table($rcnn_id, $data, 'user_auth_group', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM user_auth_group_members');
		replicate_out_table($rcnn_id, $data, 'user_auth_group_members', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM user_auth_group_perms');
		replicate_out_table($rcnn_id, $data, 'user_auth_group_perms', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM user_auth_group_realm');
		replicate_out_table($rcnn_id, $data, 'user_auth_group_realm', $remote_poller_id);

		// An empty result clears the collector table. Preserve it when the source read fails.
		$data = db_fetch_assoc('SELECT * FROM user_auth_perms');
		if (is_array($data)) {
			replicate_out_table($rcnn_id, $data, 'user_auth_perms', $remote_poller_id);
		} else {
			cacti_log('WARNING: Unable to read user_auth_perms, not replicating it to Remote Poller ' . $remote_poller_id, false, 'REPLICATE');
		}

		$data = db_fetch_assoc('SELECT * FROM user_auth_realm');
		replicate_out_table($rcnn_id, $data, 'user_auth_realm', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM user_auth_row_cache');
		replicate_out_table($rcnn_id, $data, 'user_auth_row_cache', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM user_domains');
		replicate_out_table($rcnn_id, $data, 'user_domains', $remote_poller_id);

		$data = db_fetch_assoc('SELECT * FROM user_domains_ldap');
		replicate_out_table($rcnn_id, $data, 'user_domains_ldap', $remote_poller_id);
	}

	if ($class == 'all' || $class == 'data') {
		$data = db_fetch_assoc_prepared('SELECT hsq.*
			FROM host_snmp_query AS hsq
			INNER JOIN host AS h
			ON h.id=hsq.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'host_snmp_query', $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT pc.*
			FROM poller_command AS pc
			WHERE pc.poller_id = ?',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'poller_command', $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT h.*
			FROM host AS h
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'host', $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT hsc.*
			FROM host_snmp_cache AS hsc
			INNER JOIN host AS h
			ON h.id=hsc.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'host_snmp_cache', $remote_poller_id);

		// Special class of 'update' for the table following tables 'poller_reindex', 'poller_item'
		$data = db_fetch_assoc_prepared('SELECT pri.*
			FROM poller_reindex AS pri
			INNER JOIN host AS h
			ON h.id=pri.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'poller_reindex', $remote_poller_id, false, array('assert_value'));

		// Since we are doing an update, remove stale data
		db_execute('DELETE pr
			FROM poller_reindex AS pr
			LEFT JOIN host_snmp_query AS hsq
			ON pr.host_id = hsq.host_id
			AND pr.data_query_id = hsq.snmp_query_id
			WHERE hsq.host_id IS NULL', false, $rcnn_id);

		$data = db_fetch_assoc_prepared('SELECT pi.*
			FROM poller_item AS pi
			WHERE pi.poller_id = ?',
			array($remote_poller_id));
		// rrd_next_step is owned by the Remote Data Collector's poll schedule, never overwrite it
		replicate_out_table($rcnn_id, $data, 'poller_item', $remote_poller_id, false, array('last_updated', 'rrd_next_step'));

		// Since we are doing an update, remove stale data
		replicate_out_stale_poller_items($rcnn_id, $data, $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT dl.*
			FROM data_local AS dl
			INNER JOIN host AS h
			ON h.id=dl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'data_local', $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT gl.*
			FROM graph_local AS gl
			INNER JOIN host AS h
			ON h.id=gl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'graph_local', $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT dtd.*
			FROM data_template_data AS dtd
			INNER JOIN data_local AS dl
			ON dtd.local_data_id=dl.id
			INNER JOIN host AS h
			ON h.id=dl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'data_template_data', $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT dtr.*
			FROM data_template_rrd AS dtr
			INNER JOIN data_local AS dl
			ON dtr.local_data_id=dl.id
			INNER JOIN host AS h
			ON h.id=dl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'data_template_rrd', $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT gti.*
			FROM graph_templates_item AS gti
			INNER JOIN graph_local AS gl
			ON gti.local_graph_id=gl.id
			INNER JOIN host AS h
			ON h.id=gl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'graph_templates_item', $remote_poller_id);

		$data = db_fetch_assoc_prepared('SELECT did.*
			FROM data_input_data AS did
			INNER JOIN data_template_data AS dtd
			ON did.data_template_data_id=dtd.id
			INNER JOIN data_local AS dl
			ON dl.id=dtd.local_data_id
			INNER JOIN host AS h
			ON h.id=dl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""',
			array($remote_poller_id));
		replicate_out_table($rcnn_id, $data, 'data_input_data', $remote_poller_id);
	}

	if ($class == 'all') {
		api_plugin_hook_function('replicate_out', array('remote_poller_id' => $remote_poller_id, 'rcnn_id' => $rcnn_id, 'class' => $class));
	}

	$stats = db_fetch_row_prepared('SELECT
		SUM(CASE WHEN action=0 THEN 1 ELSE 0 END) AS snmp,
		SUM(CASE WHEN action=1 THEN 1 ELSE 0 END) AS script,
		SUM(CASE WHEN action=2 THEN 1 ELSE 0 END) AS server
		FROM poller_item
		WHERE poller_id = ?',
		array($remote_poller_id));

	if (cacti_sizeof($stats)) {
		db_execute_prepared('UPDATE poller
			SET snmp = ?, script = ?, server = ?
			WHERE id = ?',
			array($stats['snmp'], $stats['script'], $stats['server'], $remote_poller_id));
	}

	if ($class != 'plugins' && $config['is_web']) {
		replicate_log('Synchronization of Poller ' . $remote_poller_id . ' completed', POLLER_VERBOSITY_LOW);
		raise_message('poller_sync');
	}

	return true;
}


/**
 * Copies the Admin Notification settings to a Remote Data Collector, for the
 * times it is offline and uses its own database.  It keeps its own debounce
 * state, so admin_notifications_state is only created there if it is
 * missing.
 *
 * @param object $conn The Remote Data Collector database connection.
 * @param int $remote_poller_id The Remote Data Collector id.
 *
 * @return void No value is returned.
 */
function replicate_out_admin_notifications($conn, $remote_poller_id) {
	if (!db_table_exists('admin_notifications', false) || !db_table_exists('admin_notifications_state', false)) {
		return;
	}

	/* replicate_out_table() empties a table it is given no rows for, so the state table is only created */
	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_state'", '', false, $conn)) {
		$create = db_fetch_row('SHOW CREATE TABLE admin_notifications_state');

		if (is_array($create) && isset($create['Create Table'])) {
			db_execute($create['Create Table'], true, $conn);
		}
	}

	/* a state table created before the recovery columns existed gets them, so the Data Collector can keep its counts while offline */
	$columns = array(
		'pending_logged'      => "ALTER TABLE admin_notifications_state ADD COLUMN `pending_logged` int(10) unsigned NOT NULL DEFAULT '0' AFTER `last_sent`",
		'pending_sent'        => "ALTER TABLE admin_notifications_state ADD COLUMN `pending_sent` int(10) unsigned NOT NULL DEFAULT '0' AFTER `pending_logged`",
		'recovery_generation' => "ALTER TABLE admin_notifications_state ADD COLUMN `recovery_generation` int(10) unsigned NOT NULL DEFAULT '0' AFTER `pending_sent`",
		'recovery_logged'     => "ALTER TABLE admin_notifications_state ADD COLUMN `recovery_logged` int(10) unsigned NOT NULL DEFAULT '0' AFTER `recovery_generation`",
		'recovery_sent'       => "ALTER TABLE admin_notifications_state ADD COLUMN `recovery_sent` int(10) unsigned NOT NULL DEFAULT '0' AFTER `recovery_logged`",
	);

	foreach ($columns as $column => $sql) {
		if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "admin_notifications_state" AND COLUMN_NAME = ?', array($column), '', false, $conn)) {
			db_execute($sql, true, $conn);
		}
	}

	$data = db_fetch_assoc('SELECT * FROM admin_notifications');

	replicate_out_table($conn, $data, 'admin_notifications', $remote_poller_id);

	/* the copied patterns have the main ids, so each id the collector recorded is matched to its pattern again */
	db_execute('UPDATE admin_notifications_state AS ans
		SET ans.notification_id = COALESCE((
			SELECT an.id
			FROM admin_notifications AS an
			WHERE (an.match_type = "exact" AND an.pattern = ans.instance)
			OR (an.match_type = "prefix" AND an.pattern != "" AND LEFT(ans.instance, CHAR_LENGTH(an.pattern)) = an.pattern)
			ORDER BY an.match_type = "exact" DESC, CHAR_LENGTH(an.pattern) DESC
			LIMIT 1
		), 0)', true, $conn);
}

/**
 * Sends the Administrative Notifications a remote Data Collector recorded in
 * its own database while it could not reach the main one.  Each instance
 * keeps its newest send and occurrence on the main Cacti server, so the
 * debounce interval continues across the outage, and its pattern's totals
 * gain the occurrences and sends of the outage.  A pattern discovered while
 * offline is registered on the main Cacti server.
 *
 * The pending counts of an instance are first moved into a batch with a
 * generation later than its last.  The main Cacti server keeps the last
 * generation it applied for each instance of each Data Collector, in the
 * same transaction as the totals, and applies only a later one, so a batch
 * that is sent again, after a failed or uncertain commit or acknowledgement,
 * or by a recovery that lost its lock, is not counted twice.  Occurrences
 * recorded meanwhile wait in the pending counts for the next run.
 *
 * @param object $local_conn The connection to this Data Collector's database.
 * @param object $main_conn The connection to the main Cacti database.
 * @param int   $poller_id  This Data Collector's id.
 *
 * @return bool True when every pending instance was sent, none were pending, or another recovery is sending them.
 */
function admin_notifications_recover($local_conn, $main_conn, $poller_id) {
	/* the database helpers read a missing connection as the local database, so nothing is sent without both */
	$receipts = is_object($main_conn) ? db_fetch_assoc('SELECT TABLE_NAME
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = "admin_notifications_receipts"', false, $main_conn) : false;

	$columns = is_object($local_conn) ? db_fetch_assoc('SELECT COLUMN_NAME
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = "admin_notifications_state"
		AND COLUMN_NAME = "recovery_generation"', false, $local_conn) : false;

	/* a connection or lookup that failed is retried by the next run */
	if (!is_array($receipts) || !is_array($columns)) {
		return false;
	}

	/* a database without the recovery tables has nothing to send */
	if (!cacti_sizeof($receipts) || !cacti_sizeof($columns)) {
		return true;
	}

	$lock = db_fetch_cell("SELECT GET_LOCK('cacti_admin_notifications_recovery', 0)", '', false, $local_conn);

	/* a lock another recovery holds leaves the batches to it, while a lock that could not be asked for is retried */
	if ((string) $lock !== '1') {
		return (string) $lock === '0';
	}

	/* stage the pending counts of each instance that has no batch in flight */
	$staged = db_fetch_assoc('SELECT hash
		FROM admin_notifications_state
		WHERE recovery_logged = 0
		AND recovery_sent = 0
		AND (pending_logged > 0 OR pending_sent > 0)', false, $local_conn);

	$success = is_array($staged);

	foreach (is_array($staged) ? $staged : array() as $row) {
		/* each batch has a later generation than the last, even after the database was rebuilt */
		$success = db_execute_prepared('UPDATE admin_notifications_state
			SET recovery_generation = GREATEST(recovery_generation + 1, UNIX_TIMESTAMP()),
				recovery_logged = pending_logged, recovery_sent = pending_sent,
				pending_logged = 0, pending_sent = 0
			WHERE hash = ?
			AND recovery_logged = 0
			AND recovery_sent = 0',
			array($row['hash']), true, $local_conn) && $success;
	}

	$rows = db_fetch_assoc('SELECT ans.hash, ans.instance, ans.last_logged, ans.last_sent,
			ans.recovery_generation, ans.recovery_logged, ans.recovery_sent, an.pattern, an.match_type,
			an.name, an.source, an.enabled, an.frequency, an.discovered
		FROM admin_notifications_state AS ans
		LEFT JOIN admin_notifications AS an
		ON an.id = ans.notification_id
		WHERE ans.recovery_logged > 0
		OR ans.recovery_sent > 0', false, $local_conn);

	$success = is_array($rows) && $success;

	foreach (is_array($rows) ? $rows : array() as $row) {
		if (!admin_notifications_recover_batch($row, $main_conn, $poller_id)) {
			$success = false;

			continue;
		}

		/* the acknowledgement is not retried or reconnected, as a lost connection has released the lock, so the run stops */
		if (!db_execute_prepared('UPDATE admin_notifications_state
			SET recovery_logged = 0, recovery_sent = 0
			WHERE hash = ?
			AND recovery_generation = ?',
			array($row['hash'], $row['recovery_generation']), false, $local_conn)) {
			$success = false;

			break;
		}
	}

	db_fetch_cell("SELECT RELEASE_LOCK('cacti_admin_notifications_recovery')", '', false, $local_conn);

	return $success;
}

/**
 * Adds one staged batch of a remote Data Collector to the main Cacti server,
 * unless the generation it last applied for the instance is as late.
 *
 * @param array $row       The staged instance, with the Data Collector's pattern for it.
 * @param object $main_conn The connection to the main Cacti database.
 * @param int   $poller_id This Data Collector's id.
 *
 * @return bool True when the batch is on the main Cacti server.
 */
function admin_notifications_recover_batch($row, $main_conn, $poller_id) {
	$notification_id = admin_notifications_recover_pattern($row, $main_conn);

	if (!$notification_id || !db_begin_transaction($main_conn)) {
		return false;
	}

	/* a pattern deleted since it was found rolls the batch back, to be found again by the next run */
	$pattern = db_fetch_row_prepared('SELECT id
		FROM admin_notifications
		WHERE id = ?
		FOR UPDATE',
		array($notification_id), false, $main_conn);

	$receipt = db_fetch_row_prepared('SELECT generation
		FROM admin_notifications_receipts
		WHERE poller_id = ?
		AND hash = ?
		FOR UPDATE',
		array($poller_id, $row['hash']), false, $main_conn);

	$saved = is_array($pattern) && cacti_sizeof($pattern) && is_array($receipt);

	/* a statement is not retried on its own, as a deadlock rolls back the whole transaction */
	/* a batch no later than the last one applied was counted, by this run or a stale one */
	if ($saved && (int) ($receipt['generation'] ?? 0) < (int) $row['recovery_generation']) {
		$saved = db_execute_prepared('INSERT INTO admin_notifications_state
			(hash, notification_id, instance, last_logged, last_sent)
			VALUES (?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE notification_id = VALUES(notification_id),
				last_logged = GREATEST(last_logged, VALUES(last_logged)),
				last_sent = GREATEST(last_sent, VALUES(last_sent))',
			array($row['hash'], $notification_id, $row['instance'], $row['last_logged'], $row['last_sent']), false, $main_conn)
			&& db_execute_prepared('UPDATE admin_notifications
				SET total_logged = total_logged + ?,
					total_sent = total_sent + ?,
					last_logged = GREATEST(last_logged, ?),
					last_sent = GREATEST(last_sent, ?)
				WHERE id = ?',
				array($row['recovery_logged'], $row['recovery_sent'], $row['last_logged'], $row['last_sent'], $notification_id), false, $main_conn)
			&& db_execute_prepared('REPLACE INTO admin_notifications_receipts
				(poller_id, hash, generation, received)
				VALUES (?, ?, ?, ?)',
				array($poller_id, $row['hash'], $row['recovery_generation'], time()), false, $main_conn);
	}

	if (!$saved) {
		/* a deadlock has already rolled the transaction back */
		if ($main_conn->inTransaction()) {
			db_rollback_transaction($main_conn);
		}

		return false;
	}

	/* an uncertain commit is retried with the same token, so it is never counted twice */
	return db_commit_transaction($main_conn);
}

/**
 * Returns the main Cacti server's pattern for an instance a remote Data
 * Collector recorded while offline, registering the Data Collector's pattern
 * when the main Cacti server has none that matches it.
 *
 * @param array $row The instance, with the Data Collector's pattern for it.
 * @param object $main_conn The connection to the main Cacti database.
 *
 * @return int The admin_notifications id on the main Cacti server, or 0 when it could not be found.
 */
function admin_notifications_recover_pattern($row, $main_conn) {
	$find = 'SELECT id
		FROM admin_notifications
		WHERE (match_type = "exact" AND pattern = ?)
		OR (match_type = "prefix" AND pattern != "" AND LEFT(?, CHAR_LENGTH(pattern)) = pattern)
		ORDER BY match_type = "exact" DESC, CHAR_LENGTH(pattern) DESC
		LIMIT 1';

	$id = db_fetch_cell_prepared($find, array($row['instance'], $row['instance']), '', true, $main_conn);

	if (!empty($id)) {
		return (int) $id;
	}

	/* a pattern the Data Collector no longer has is registered as the discovery of its instance */
	if ($row['pattern'] === null) {
		list($text, $match_type) = admin_notification_parse_pattern($row['instance']);

		$row = array_merge($row, array(
			'pattern'    => $text,
			'match_type' => $match_type,
			'name'       => 'Discovered Debounce',
			'source'     => 'unknown',
			'enabled'    => 'on',
			'frequency'  => 7200,
			'discovered' => 'on'
		));
	}

	db_execute_prepared('INSERT IGNORE INTO admin_notifications
		(pattern, match_type, name, source, enabled, frequency, discovered)
		VALUES (?, ?, ?, ?, ?, ?, ?)',
		array($row['pattern'], $row['match_type'], $row['name'], $row['source'], $row['enabled'], $row['frequency'], $row['discovered']), true, $main_conn);

	return (int) db_fetch_cell_prepared($find, array($row['instance'], $row['instance']), '', true, $main_conn);
}

/**
 * Replicate out an entire table to remote database. Optionally, performs update rather than a
 * truncate and excluding columns from the on duplicate clause. By default, the remote table will
 * be recreated if it's table structure does not match the main table. Used as part of Cacti's lib
 * functionality.
 *
 * @param object $conn Connection to remote database.
 * @param mixed &$data Associative array of the table data.
 * @param string $table The remote table to replicate to.
 * @param int $remote_poller_id The remote data collector's id.
 * @param bool $truncate A flag that if true, truncates, otherwise updates.
 * @param array $exclude An array of column names to not update on replication.
 * @param int $level The logging level.
 *
 * @return void No value is returned.
 */
function replicate_out_table($conn, &$data, $table, $remote_poller_id, $truncate = true, $exclude = false, $level = POLLER_VERBOSITY_NONE) {
	/* an empty result clears the remote table below; a failed read must not */
	if (!is_array($data)) {
		cacti_log('WARNING: Unable to read ' . $table . ', not replicating it to Remote Poller ' . $remote_poller_id, false, 'REPLICATE');

		return;
	}

	// Get the create table syntax just in case
	$create_table = db_fetch_row("SHOW CREATE TABLE `$table`");

	if (cacti_sizeof($create_table)) {
		$create = $create_table['Create Table'];
	} else {
		cacti_log("WARNING: Replicate Out Unable to get Table Schema for $table.  Table does not exist!", false, 'POLLER');
		$create = '';
		return;
	}

	if (!db_table_exists($table, false, $conn) && $create != '') {
		db_execute($create, false, $conn);
	}

	if (cacti_sizeof($data)) {
		/* check if the table structure changed, and if so, recreate */
		$local_columns  = db_fetch_assoc('SHOW COLUMNS FROM ' . $table);
		$remote_columns = db_fetch_assoc('SHOW COLUMNS FROM ' . $table, false, $conn);
		$remote_rows    = db_fetch_cell('SELECT COUNT(*) FROM ' . $table, '', false, $conn);

		if ($exclude !== false && !is_array($exclude)) {
			$exclude = array($exclude);
		}

		if ($remote_rows == 0) {
			$exclude = false;
		}

		if (cacti_sizeof($local_columns) != cacti_sizeof($remote_columns)) {
			replicate_log('NOTE: Replicate Out Detected a Table Structure Change for ' . $table, $level);
			$create = db_fetch_row('SHOW CREATE TABLE ' . $table);
			if (isset($create["CREATE TABLE `$table`"]) || isset($create['Create Table'])) {
				replicate_log('NOTE: Replication Recreating Remote Table Structure for ' . $table, $level);
				db_execute('DROP TABLE IF EXISTS ' . $table, true, $conn);

				if (isset($create["CREATE TABLE `$table`"])) {
					db_execute($create["CREATE TABLE `$table`"], true, $conn);
				} else {
					db_execute($create['Create Table'], true, $conn);
				}
			}
		}

		if ($truncate) {
			$prefix = "REPLACE INTO $table (";
			$suffix = '';

			db_execute("TRUNCATE TABLE $table", true, $conn);
		} else {
			$prefix = "INSERT INTO $table (";
			$suffix = ' ON DUPLICATE KEY UPDATE ';

			$cols = array_rekey($local_columns, 'Field', 'Field');

			$i = 0;
			foreach($cols as $col) {
				if ($exclude !== false) {
					if (array_search($col, $exclude) === false) {
						$suffix .= ($i > 0 ? ', ':'') . " `$col`=VALUES($col)";
						$i++;
					}
				} else {
					$suffix .= ($i > 0 ? ', ':'') . " `$col`=VALUES($col)";
					$i++;
				}
			}
		}

		$sql       = '';
		$colcnt    = 0;
		$rows_done = 0;
		$columns   = array_keys($data[0]);
		$skipcols  = array();

		// Find columns to skip, or exclude from updates
		foreach($columns as $index => $c) {
			if (!db_column_exists($table, $c, false, $conn)) {
				$skipcols[$index] = $c;
			} else {
				$prefix .= ($colcnt > 0 ? ', ':'') . "`$c`";
				$colcnt++;
			}
		}
		$prefix .= ') VALUES ';

		$rowcnt = 0;
		foreach($data as $row) {
			$colcnt  = 0;
			$sql_row = '(';
			foreach($row as $col => $value) {
				if (array_search($col, $skipcols) === false) {
					$sql_row .= ($colcnt > 0 ? ', ':'') . db_qstr($value);
					$colcnt++;
				}
			}
			$sql_row .= ')';
			$sql     .= ($rowcnt > 0 ? ', ':'') . $sql_row;

			$rowcnt++;

			if ($rowcnt > 1000) {
				db_execute($prefix . $sql . $suffix, true, $conn);
				$rows_affected = db_affected_rows($conn);
				$rows_log      = ((($rows_done % 100000) + $rows_affected) > 100000);
				$rows_done    += $rows_affected;

				if ($rows_log) {
					replicate_log('NOTE: Table ' . $table . ' Replicated to Remote Poller ' . $remote_poller_id . ' With ' . $rows_done . ' Rows Updated', $level);
				}
				$sql = '';
				$rowcnt = 0;
			}
		}

		if ($rowcnt > 0) {
			db_execute($prefix . $sql . $suffix, true, $conn);
			$rows_done += db_affected_rows($conn);
		}

		replicate_log('INFO: Table ' . $table . ' Replicated to Remote Poller ' . $remote_poller_id . ' With ' . $rows_done . ' Rows Updated', $level);
	} else {
		if (!db_table_exists($table, false, $conn)) {
			replicate_log('NOTE: Replicate Out Detected a missing remote table for ' . $table, $level);

			$create = db_fetch_row('SHOW CREATE TABLE ' . $table);

			if (isset($create["CREATE TABLE `$table`"]) || isset($create['Create Table'])) {
				replicate_log('NOTE: Replication Creating Remote Table Structure for ' . $table, $level);
				db_execute('DROP TABLE IF EXISTS ' . $table, true, $conn);

				if (isset($create["CREATE TABLE `$table`"])) {
					db_execute($create["CREATE TABLE `$table`"], true, $conn);
				} else {
					db_execute($create['Create Table'], true, $conn);
				}
			}
		} else {
			replicate_log('INFO: Table ' . $table . ' Not Replicated to Remote Poller ' . $remote_poller_id . ' Due to No Rows Found', $level);

			db_execute("TRUNCATE TABLE $table", true, $conn);
		}
	}
}

/**
 * Handles the replicate log. Used as part of Cacti's lib functionality.
 *
 * @param string $text The text.
 * @param int $level The level.
 *
 * @return void No value is returned.
 */
function replicate_log($text, $level = POLLER_VERBOSITY_NONE) {
	if (defined('IN_CACTI_INSTALL') && !defined('IN_PLUGIN_INSTALL')) {
		log_install_and_file($level, $text, 'REPLICATE', true);
	} elseif ($level != POLLER_VERBOSITY_NONE) {
		cacti_log($text, false, 'REPLICATE', $level);
	}
}

/**
 * Handles the poller push reindex only data to main. Used as part of Cacti's lib functionality.
 *
 * @param int $device_id The device ID.
 * @param int $data_query_id The data query ID.
 *
 * @return void No value is returned.
 */
function poller_push_reindex_only_data_to_main($device_id, $data_query_id) {
	global $remote_db_cnn_id;

	$poller_id = db_fetch_cell_prepared('SELECT poller_id
		FROM host
		WHERE id = ?',
		array($device_id));

	if ($poller_id > 1) {
		$sql_where  = 'WHERE host_id = ' . $device_id . ' AND data_query_id = ' . $data_query_id;

		$poller_reindex = db_fetch_assoc("SELECT *
			FROM poller_reindex
			$sql_where");

		replicate_table_to_poller($remote_db_cnn_id, $poller_reindex, 'poller_reindex');
	}
}

/**
 * Handles the poller push reindex data to poller. Used as part of Cacti's lib functionality.
 *
 * @param int $device_id The device ID.
 * @param int $data_query_id The data query ID.
 * @param bool $force The force.
 * @param bool $db_cnn_id The DB cnn ID.
 *
 * @return void No value is returned.
 */
function poller_push_reindex_data_to_poller($device_id = 0, $data_query_id = 0, $force = false, $db_cnn_id = false) {
	global $config, $remote_db_cnn_id, $local_db_cnn_id, $database_hostname, $rdatabase_hostname;

	// If the hostnames are the same, replication is from main to remote
	if ($db_cnn_id) {
		// We are pushing forcibly to remote
	} elseif (isset($rdatabase_hostname) && $database_hostname == $rdatabase_hostname) {
		$db_cnn_id = $local_db_cnn_id;
	} else {
		$db_cnn_id = $remote_db_cnn_id;
	}

	$sql_params  = array();
	$sql_params1 = array();
	$sql_where   = '';
	$sql_where1  = '';
	$sql_where2  = '';

	if ($device_id > 0) {
		$sql_where  .= 'WHERE host_id = ?';
		$sql_where1 .= 'WHERE host_id = ?';

		$sql_params[]  = $device_id;
		$sql_params1[] = $device_id;
	}

	if ($data_query_id > 0) {
		$sql_where  .= ($sql_where  != '' ? ' AND':'WHERE') . ' snmp_query_id = ?';
		$sql_where1 .= ($sql_where1 != '' ? ' AND':'WHERE') . ' snmp_query_id = ?';

		$sql_params[]  = $data_query_id;
		$sql_params1[] = $data_query_id;
	}

	// Give the snmp query up to an hour to run
	$min_reindex_cache = db_fetch_cell_prepared("SELECT MIN(UNIX_TIMESTAMP(last_updated)-3600)
		FROM host_snmp_cache
		$sql_where",
		$sql_params);

	if (!$force) {
		$sql_where2    = $sql_where1 . ($sql_where1 != '' ? ' AND':'WHERE') . ' UNIX_TIMESTAMP(last_updated) > ?';
		$sql_params2   = $sql_params1;
		$sql_params2[] = $min_reindex_cache;

		$recache_hosts = array_rekey(
			db_fetch_assoc_prepared("SELECT DISTINCT host_id
				FROM host_snmp_cache
				$sql_where2",
				$sql_params2),
			'host_id', 'host_id'
		);
	} else {
		$recache_hosts = array_rekey(
			db_fetch_assoc_prepared("SELECT DISTINCT host_id
				FROM host_snmp_cache
				$sql_where1",
				$sql_params1),
			'host_id', 'host_id'
		);
	}

	if (cacti_sizeof($recache_hosts)) {
		$sql_where1 .= ($sql_where1 != '' ? ' AND':'WHERE') . ' host_id IN (' . implode(', ', $recache_hosts) . ')';

		$local_data_ids = db_fetch_assoc_prepared("SELECT *
			FROM data_local
			$sql_where1",
			$sql_params1);

		replicate_table_to_poller($db_cnn_id, $local_data_ids, 'data_local');

		$local_graph_ids = db_fetch_assoc_prepared("SELECT *
			FROM graph_local
			$sql_where1",
			$sql_params1);

		replicate_table_to_poller($db_cnn_id, $local_graph_ids, 'graph_local');

		$host_snmp_cache = db_fetch_assoc_prepared("SELECT *
			FROM host_snmp_cache
			$sql_where1",
			$sql_params1);

		replicate_table_to_poller($db_cnn_id, $host_snmp_cache, 'host_snmp_cache');

		// TODO: Make schema's equivalent renamed snmp_query_id to data_query_id everywhere
		$sql_where1 = str_replace('snmp_query_id', 'data_query_id', $sql_where1);

		$poller_reindex = db_fetch_assoc_prepared("SELECT *
			FROM poller_reindex
			$sql_where1",
			$sql_params1);

		replicate_table_to_poller($db_cnn_id, $poller_reindex, 'poller_reindex', array('assert_value'));
	}
}

/**
 * Handles the replicate table to poller. Used as part of Cacti's lib functionality.
 *
 * @param mixed $conn The conn.
 * @param mixed &$data The data.
 * @param string $table The table.
 * @param mixed $exclude Column name(s) that are written when a row is first
 *                       inserted, but never overwritten on an existing row.
 *
 * @return void No value is returned.
 */
function replicate_table_to_poller($conn, &$data, $table, $exclude = false) {
	$max_packet  = db_fetch_row("SHOW GLOBAL VARIABLES LIKE 'max_allowed_packet'", true, $conn);

	if (cacti_sizeof($max_packet)) {
		$max_packet = $max_packet['Value'];
	} else {
		$max_packet = 2500000;
	}

	if (cacti_sizeof($data)) {
		$prefix    = "INSERT INTO $table (";
		$suffix    = ' ON DUPLICATE KEY UPDATE ';
		$sql       = '';
		$colcnt    = 0;
		$updcnt    = 0;
		$rows_done = 0;
		$columns   = array_keys($data[0]);
		$skipcols  = array();

		$remote_rows = db_fetch_cell("SELECT COUNT(*) FROM $table", '', true, $conn);

		if ($exclude !== false && !is_array($exclude)) {
			$exclude = array($exclude);
		}

		if ($remote_rows == 0) {
			$exclude = false;
		}

		/**
		 * Columns missing on the remote are skipped entirely.  Excluded columns
		 * are still inserted for new rows, but are left out of the update list
		 * so the remote's value is kept, matching replicate_out_table().
		 */
		foreach($columns as $index => $c) {
			if (!db_column_exists($table, $c, false, $conn)) {
				$skipcols[$index] = $c;
			} else {
				$prefix .= ($colcnt > 0 ? ', ':'') . $c;
				$colcnt++;

				if ($exclude === false || array_search($c, $exclude, true) === false) {
					$suffix .= ($updcnt > 0 ? ', ':'') . "$c=VALUES($c)";
					$updcnt++;
				}
			}
		}
		$prefix .= ') VALUES ';

		if ($updcnt == 0) {
			$prefix = 'INSERT IGNORE' . substr($prefix, 6);
			$suffix = '';
		}

		$rowcnt = 0;
		$ohead  = strlen($prefix) + strlen($suffix);
		$sqllen = $ohead;

		foreach($data as $row) {
			$colcnt  = 0;
			$sql_row = '(';
			foreach($row as $col => $value) {
				if (array_search($col, $skipcols) === false) {
					$sql_row .= ($colcnt > 0 ? ', ':'') . db_qstr($value);
					$colcnt++;
				}
			}
			$sql_row .= ')';

			/* write the rows before this one, when this row does not fit into the same packet */
			if ($rowcnt > 0 && ($rowcnt >= 150000 || $sqllen + strlen($sql_row) + 1000 > $max_packet)) {
				db_execute($prefix . $sql . $suffix, true, $conn);
				$rows_done += db_affected_rows($conn);
				$sql = '';
				$rowcnt = 0;
				$sqllen = $ohead;
			}

			$sql_row = ($rowcnt > 0 ? ', ':'') . $sql_row;
			$sql    .= $sql_row;

			$rowcnt++;
			$sqllen += strlen($sql_row);
		}

		if ($rowcnt > 0) {
			db_execute($prefix . $sql . $suffix, true, $conn);
			$rows_done += db_affected_rows($conn);
		}

		cacti_log('NOTE: Table ' . $table . ' Replicated to Poller With ' . $rows_done . ' Rows Updated', true, 'REPLICATE', POLLER_VERBOSITY_MEDIUM);
	}
}

/**
 * Handles the poller recovery flush boost. Used as part of Cacti's lib functionality.
 *
 * @param int $poller_id The poller ID.
 *
 * @return void No value is returned.
 */
function poller_recovery_flush_boost($poller_id) {
	global $config;

	if ($poller_id > 1) {
		if ($config['connection'] == 'recovery') {
			$command_string = cacti_escapeshellcmd(read_config_option('path_php_binary'));
			$extra_args = '-q ' . cacti_escapeshellarg($config['base_path'] . '/poller_recovery.php');
			exec_background($command_string, $extra_args);
		}
	}
}

/**
 * Push the Remote Data Collector's device status columns back to the main
 * Cacti database.  poller_item.rrd_next_step is deliberately not pushed, the
 * Remote Data Collector owns its own poll schedule, and the replication paths
 * no longer overwrite it.  Pushing every poller_item row on every polling
 * cycle only generated traffic and load on the main database.
 *
 * @return void No value is returned.
 */
function poller_push_data_to_main() {
	global $config, $remote_db_cnn_id;

	if ($config['poller_id'] > 1) {
		$host_records = db_fetch_assoc_prepared('SELECT id, snmp_sysDescr, snmp_sysObjectID,
			snmp_sysUpTimeInstance, snmp_sysContact, snmp_sysName, snmp_sysLocation,
			status, status_event_count, status_fail_date, status_rec_date,
			status_last_error, min_time, max_time, cur_time, avg_time, polling_time,
			total_polls, failed_polls, availability, last_updated
			FROM host
			WHERE poller_id = ?',
			array($config['poller_id']));

		$updates = array(
			'snmp_sysDescr',
			'snmp_sysObjectID',
			'snmp_sysUpTimeInstance',
			'snmp_sysContact',
			'snmp_sysName',
			'snmp_sysLocation',
			'status',
			'status_event_count',
			'status_fail_date',
			'status_rec_date',
			'status_last_error',
			'min_time',
			'max_time',
			'cur_time',
			'avg_time',
			'polling_time',
			'total_polls',
			'failed_polls',
			'availability',
			'last_updated'
		);

		poller_push_table($remote_db_cnn_id, $host_records, 'host', true, $updates);
	}
}

/**
 * Handles the poller push table. Used as part of Cacti's lib functionality.
 *
 * @param object $db_cnn The DB cnn.
 * @param array $records The records.
 * @param string $table The table.
 * @param bool $ignore The ignore.
 * @param array $dupes The dupes.
 *
 * @return int The resulting integer value.
 */
function poller_push_table($db_cnn, $records, $table, $ignore = false, $dupes = array()) {
	$prefix = 'INSERT ' . ($ignore ? 'IGNORE':'') . ' INTO ' . $table . ' ';
	$first  = true;
	$dupe   = '';

	if (cacti_sizeof($records)) {
		foreach($records as $r) {
			if ($first) {
				$prefix .= '(`' . implode('`,`', array_keys($r)) . '`) VALUES ';
				$first = false;
			}

			$string = '(';
			foreach($r as $c) {
				$string .= ($string == '(' ? '':', ') . db_qstr($c);
			}
			$string .= ')';

			$sql[] = $string;
		}

		if (cacti_sizeof($dupes)) {
			$dupe = ' ON DUPLICATE KEY UPDATE ';
			$i = 0;
			foreach($dupes as $item) {
				$dupe .= ($i == 0 ? '':', ') . "$item=VALUES($item)";
				$i++;
			}
		}

		$sqln = array_chunk($sql, 1000);

		foreach($sqln as $sql) {
			$osql = implode(',', $sql);
			db_execute($prefix . $osql . $dupe, true, $db_cnn);
		}
	}

	return cacti_sizeof($records);
}

/**
 * Given a remote poller id, check if it has responded recently, and if so, return true else
 * return false. Used as part of Cacti's lib functionality.
 *
 * @param int $poller_id The remote poller id.
 *
 * @return bool True if up else false.
 */
function remote_poller_up($poller_id) {
	$gone_time = 2 * read_poller_interval();

	if (empty($poller_id) || $poller_id <= 1) {
		return false;
	}

	$up_poller = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM poller
		WHERE UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) < ?
		AND id = ?
		AND disabled = ""',
		array($gone_time, $poller_id));

	if ($up_poller) {
		return true;
	} else {
		return false;
	}
}

/**
 * Handles the should ignore from replication. Used as part of Cacti's lib functionality.
 *
 * @param string $path The path.
 *
 * @return bool True on success, false otherwise.
 */
function should_ignore_from_replication($path) {
	global $config;

	$entry = basename($path);

	if ($entry == '.' || $entry == '..' || $entry == '.git' || $entry == '') {
		return true;
	}

	// Never replicate repository and tooling metadata files that may live in
	// Cacti's base directory or any other cached directory (scripts, resource,
	// plugins, etc.). These are development artifacts with no runtime purpose
	// on a remote data collector.
	if (in_array($entry, array('.gitignore', '.htaccess.dist', '.mdl_style.rb', '.mdlrc'), true)) {
		return true;
	}

	$normalized = str_replace('\\', '/', $path);

	// update_db_from_path() consults this helper with absolute file paths, so
	// strip the installation root first. Otherwise an ancestor directory that
	// merely happens to be named 'tests' (e.g. Cacti installed under
	// /srv/tests/cacti) would reject every ordinary file. Cache-relative
	// paths (plugins/foo/tests/Bar.php) do not start with the root and are
	// left unchanged.
	if (isset($config['base_path']) && $config['base_path'] != '') {
		$base = rtrim(str_replace('\\', '/', $config['base_path']), '/');

		if ($base != '' && strpos($normalized, $base . '/') === 0) {
			$normalized = substr($normalized, strlen($base) + 1);
		}
	}

	// Never replicate 'tests' directories - Cacti's own tests/ or any
	// plugin's tests/ - or anything beneath them, in either direction. The
	// argument may be a bare entry name (change detection / cache-in) or a
	// cache-relative path such as plugins/foo/tests/Bar.php (cache-out), so
	// match a 'tests' segment anywhere in the path.
	$segments = explode('/', $normalized);

	if (in_array('tests', $segments, true)) {
		return true;
	}

	return false;
}

/**
 * Retrieves the remote poller IDS from graphs. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$graphs The graphs.
 *
 * @return array An array of results.
 */
function get_remote_poller_ids_from_graphs(&$graphs) {
	if (is_array($graphs)) {
		$graphs = implode(', ', $graphs);
	}

	if ($graphs != '') {
		$ids = array_map('trim', explode(',', $graphs));

		return array_rekey(
			db_fetch_assoc_prepared('SELECT DISTINCT poller_id
				FROM host AS h
				INNER JOIN graph_local AS gl
				ON h.id = gl.host_id
				WHERE poller_id != 1
				AND gl.id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')',
				$ids),
			'poller_id', 'poller_id'
		);
	} else {
		return array();
	}
}

/**
 * Retrieves the remote poller IDS from data sources. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$data_sources The data sources.
 *
 * @return array An array of results.
 */
function get_remote_poller_ids_from_data_sources(&$data_sources) {
	if (is_array($data_sources)) {
		$data_sources = implode(', ', $data_sources);
	}

	if ($data_sources != '') {
		$ids = array_map('trim', explode(',', $data_sources));

		return array_rekey(
			db_fetch_assoc_prepared('SELECT DISTINCT poller_id
				FROM host AS h
				INNER JOIN data_local AS dl
				ON h.id = dl.host_id
				WHERE poller_id != 1
				AND dl.id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')',
				$ids),
			'poller_id', 'poller_id'
		);
	} else {
		return array();
	}
}

/**
 * Retrieves the remote poller IDS from devices. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$devices The devices.
 *
 * @return array An array of results.
 */
function get_remote_poller_ids_from_devices(&$devices) {
	if (is_array($devices)) {
		$devices = implode(', ', $devices);
	}

	if ($devices != '') {
		$ids = array_map('trim', explode(',', $devices));

		return array_rekey(
			db_fetch_assoc_prepared('SELECT DISTINCT poller_id
				FROM host AS h
				WHERE poller_id != 1
				AND id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')',
				$ids),
			'poller_id', 'poller_id'
		);
	} else {
		return array();
	}
}

/**
 * Validate a database value before narrowing it to the signed pid_t range used by posix_kill().
 *
 * @param mixed $pid The process table value.
 *
 * @return bool True only for a positive process id representable by the platform signal adapter.
 */
function cacti_process_pid_is_valid($pid) {
	if (!is_int($pid) && !is_float($pid) && !is_string($pid)) {
		return false;
	}

	$value = (string) $pid;

	if (!preg_match('/\A[0-9]+\z/', $value)) {
		return false;
	}

	$value = ltrim($value, '0');
	$value = $value === '' ? '0' : $value;
	$max   = PHP_OS_FAMILY === 'Windows' && PHP_INT_SIZE >= 8 ? '4294967295' : '2147483647';

	if (strlen($value) > strlen($max) || (strlen($value) == strlen($max) && strcmp($value, $max) > 0)) {
		return false;
	}

	/* PID 0 addresses the caller's process group. PID 1 is a real process, but
	 * is_system_pid() prevents it from receiving a non-zero signal. */
	return (int) $value > 0;
}

/**
 * Render an untrusted process-table PID without allowing control characters or non-scalar
 * conversion warnings into logs. Used as part of Cacti's lib functionality.
 *
 * @param mixed $pid The process table value.
 *
 * @return string A single-line diagnostic value.
 */
function cacti_process_pid_for_log($pid) {
	if (is_int($pid) || is_float($pid) || is_string($pid)) {
		$value = (string) $pid;
	} elseif (is_bool($pid)) {
		$value = $pid ? 'true' : 'false';
	} elseif ($pid === null) {
		$value = 'null';
	} else {
		$value = gettype($pid);
	}

	return preg_replace('/[\x00-\x1f\x7f]/', '?', $value);
}

/**
 * Determine whether a registered pid is alive and has the same command identity as the caller.
 * The procfs cmdline comparison distinguishes unrelated PHP scripts that share one interpreter.
 * Executable identity is used only for non-PHP programs when cmdline is unavailable. This is a
 * best-effort PID-reuse guard, not an anti-impersonation boundary. Without procfs, preserve the
 * historical bare liveness behavior. The same fallback applies when procfs exists but its
 * identity files are hidden from this process.
 *
 * @param int $pid The pid recorded in the processes table.
 *
 * @return bool True if the pid is live and cannot be shown to be unrelated.
 */
function cacti_process_still_running($pid) {
	if (!cacti_process_pid_is_valid($pid)) {
		return false;
	}

	$pid = intval($pid);

	if (!function_exists('posix_kill') || !posix_kill($pid, 0)) {
		return false;
	}

	if (is_dir('/proc/' . getmypid()) && is_dir('/proc/' . $pid)) {
		$identity_matches = cacti_process_identity_matches($pid);

		if ($identity_matches !== null) {
			return $identity_matches;
		}
	}

	/* /proc is unavailable or identity is unreadable: fall back to the bare
	 * existence test, but re-check it here rather than trusting the result
	 * from the top of the function, which can now be stale if the pid exited
	 * in the window between that check and these file reads. */
	return posix_kill($pid, 0);
}

/**
 * Read the engine of the processes table, whether it has the unique task key, and whether it has
 * the hostname column, in one query and without the process-local schema cache.
 *
 * @return array The engine name, the number of columns in the task key, and the number of
 *   hostname columns, or an empty array when the table cannot be read.
 */
function cacti_process_registry_table_state() {
	/* literal schema and table predicates let the server open only this table's metadata;
	 * correlating on the outer row scans every table in the schema */
	$state = db_fetch_row("SELECT t.ENGINE AS engine,
		(SELECT COUNT(*)
			FROM information_schema.STATISTICS AS s
			WHERE s.TABLE_SCHEMA = SCHEMA()
			AND s.TABLE_NAME = 'processes'
			AND s.INDEX_NAME = 'task'
			AND s.NON_UNIQUE = 0) AS task_key,
		(SELECT COUNT(*)
			FROM information_schema.COLUMNS AS c
			WHERE c.TABLE_SCHEMA = SCHEMA()
			AND c.TABLE_NAME = 'processes'
			AND c.COLUMN_NAME = 'hostname') AS hostname_column
		FROM information_schema.TABLES AS t
		WHERE t.TABLE_SCHEMA = SCHEMA()
		AND t.TABLE_NAME = 'processes'");

	return cacti_sizeof($state) ? $state : array();
}

/**
 * Whether a state read by cacti_process_registry_table_state() describes the current shape of the
 * process registry table. Used as part of Cacti's lib functionality.
 *
 * @param array $state The engine, task key count and hostname column count of the table.
 *
 * @return bool True when the table is InnoDB, has the unique task key and the hostname column.
 */
function cacti_process_registry_table_is_current($state) {
	return cacti_sizeof($state)
		&& strcasecmp((string) $state['engine'], 'InnoDB') == 0
		&& $state['task_key'] > 0
		&& $state['hostname_column'] > 0;
}

/**
 * The statement that creates an empty process registry table in its current shape, matching
 * cacti.sql. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table to create.
 *
 * @return string The CREATE TABLE statement.
 */
function cacti_process_registry_table_sql($table) {
	return "CREATE TABLE IF NOT EXISTS `$table` (
		`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		`pid` int(10) unsigned NOT NULL DEFAULT 0,
		`tasktype` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
		`taskname` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
		`taskid` int(10) unsigned NOT NULL DEFAULT 0,
		`timeout` int(10) unsigned DEFAULT 300,
		`connection_id` bigint(20) unsigned NOT NULL DEFAULT 0,
		`started` timestamp NOT NULL DEFAULT current_timestamp(),
		`last_update` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
		`hostname` varchar(100) NOT NULL DEFAULT '',
		PRIMARY KEY (`pid`,`tasktype`,`taskname`,`taskid`),
		UNIQUE KEY `task` (`tasktype`,`taskname`,`taskid`),
		KEY `tasktype` (`tasktype`),
		KEY `id` (`id`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic
		COMMENT='Stores Process Status for Cacti Background Processes'";
}

/**
 * Make sure only one row can exist per task and that the registry is replicated on a database
 * cluster. The table shipped as a MEMORY table keyed on the pid, so two processes could both
 * register one task, and each node of a cluster kept its own copy. The table is converted here,
 * from the registration path, and not only by an upgrade step.
 *
 * A MEMORY table is not replicated on a Galera cluster, so every node holds its own rows. An
 * in-place ALTER would carry each node's rows into the replicated table, and the next
 * registration of one of those tasks on another node would fail there on the task key and evict
 * that node. Registrations are transient, so a MEMORY table is replaced by an empty InnoDB table
 * instead: the new table is created, swapped in with one RENAME, and the old table dropped. All
 * three are DDL, which a cluster replicates. An InnoDB table is already replicated, so it is
 * changed in place.
 *
 * A Boost master of the release upgraded from waits for its children by counting their rows, and
 * removes its archive tables once it counts none. Emptying the table under it would end that wait
 * while children still hold samples they have not written. So a MEMORY table is left as it is
 * while it holds a Boost registration that has not timed out, and a later call replaces it. Until
 * then registrations are made in the old table, as they are when the conversion fails. That table
 * has no unique task key, so during the wait a registration does not keep a second process from
 * registering the same task, as in the release upgraded from. Used as part of Cacti's lib
 * functionality.
 *
 * @return bool True when the table is InnoDB and has the unique task key and the hostname column.
 */
function cacti_process_registry_ensure_table() {
	static $ready = null;

	if ($ready !== null) {
		return $ready;
	}

	$state = cacti_process_registry_table_state();

	if (!cacti_sizeof($state)) {
		return false;
	}

	if (cacti_process_registry_table_is_current($state)) {
		$ready = true;

		cacti_process_registry_has_hostname(true);

		return true;
	}

	/* processes on this database server convert the table one at a time; where the lock is not
	 * available, as on some clusters, the conversion still runs and the result is judged below */
	$locked   = db_fetch_cell("SELECT GET_LOCK('cacti_process_registry_convert', 10)", '', false);
	$changed  = false;
	$deferred = false;

	/* another process may have converted the table while this one waited */
	$state = cacti_process_registry_table_state();

	if (cacti_sizeof($state) && !cacti_process_registry_table_is_current($state)) {
		if (strcasecmp((string) $state['engine'], 'InnoDB') != 0) {
			$boost = db_fetch_cell("SELECT COUNT(*)
				FROM processes
				WHERE tasktype = 'boost'
				AND UNIX_TIMESTAMP(started) + IFNULL(timeout, 300) > UNIX_TIMESTAMP()", '', false);

			/* a failed lookup returns false, so only a counted zero means Boost is idle */
			$deferred = !is_numeric($boost) || $boost > 0;
			$changed  = !$deferred;

			if ($changed) {
				/* a swap that was interrupted can leave either table behind */
				db_execute('DROP TABLE IF EXISTS processes_old', false);
				db_execute('DROP TABLE IF EXISTS processes_new', false);
				db_execute(cacti_process_registry_table_sql('processes_new'), false);
				db_execute('RENAME TABLE processes TO processes_old, processes_new TO processes', false);
				db_execute('DROP TABLE IF EXISTS processes_old', false);
			}
		} else {
			$changed = true;
			$changes = array();

			if ($state['task_key'] == 0) {
				/* the key cannot be added while two rows describe one task; keep the newest */
				db_execute('DELETE older
					FROM processes AS older
					INNER JOIN processes AS newer
						ON older.tasktype = newer.tasktype
						AND older.taskname = newer.taskname
						AND older.taskid = newer.taskid
						AND older.id < newer.id', false);

				$changes[] = 'ADD UNIQUE KEY `task` (`tasktype`, `taskname`, `taskid`)';
			}

			/* a pid only identifies a process on the host that registered it; rows that were
			 * written before the column existed keep an empty name and are read as local */
			if ($state['hostname_column'] == 0) {
				$changes[] = "ADD COLUMN `hostname` varchar(100) NOT NULL DEFAULT '' AFTER `last_update`";
			}

			db_execute('ALTER TABLE processes ' . implode(', ', $changes), false);
		}
	}

	if ($locked == 1) {
		db_fetch_cell("SELECT RELEASE_LOCK('cacti_process_registry_convert')", '', false);
	}

	/* nothing is kept, so the next call reads the table again */
	if ($deferred) {
		cacti_log('NOTE: Boost is running, the process registry table is converted once its run has ended', false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

		return false;
	}

	/* judge by the result, not by the statements, as another host may have made the change */
	$ready = cacti_process_registry_table_is_current(cacti_process_registry_table_state());

	if (!$ready) {
		cacti_log('WARNING: Unable to convert the process registry table to InnoDB with a unique task key and host name.  Two processes may register the same task.', false, 'POLLER');
	} else {
		cacti_process_registry_has_hostname(true);

		if ($changed) {
			cacti_log('NOTE: Process registry table converted to InnoDB with a unique task key and host name', false, 'POLLER');
		}
	}

	return $ready;
}

/**
 * Whether the process registry table has the hostname column. The table's shape is read here
 * rather than through db_column_exists(), whose cache keeps a negative answer for the life of the
 * process: a long-running process that read the table before another process converted it would
 * otherwise go on registering rows without its host name, and releasing rows another host
 * registered. Only a positive answer is kept, as the column is never removed. Used as part of
 * Cacti's lib functionality.
 *
 * @param bool $known True when the caller has just proven the column exists.
 *
 * @return bool True when the table has the hostname column.
 */
function cacti_process_registry_has_hostname($known = false) {
	static $present = false;

	if ($known) {
		$present = true;
	}

	if (!$present) {
		$state   = cacti_process_registry_table_state();
		$present = cacti_sizeof($state) > 0 && $state['hostname_column'] > 0;
	}

	return $present;
}

/**
 * Returns the name this host records against the process registrations it makes. A pid only
 * means something on the host that issued it, so a row registered by another host that shares
 * the database must not be read against this host's process table.
 *
 * The identity is the name gethostname() returns. Containers, or other hosts, that share a host
 * name are treated as one host and read each other's rows as local. Used as part of Cacti's lib
 * functionality.
 *
 * @return string The host name, truncated to the width of processes.hostname.
 */
function cacti_process_registry_hostname() {
	static $hostname = null;

	if ($hostname === null) {
		$name     = gethostname();
		$hostname = substr($name !== false && $name !== '' ? $name : php_uname('n'), 0, 100);
	}

	return $hostname;
}

/**
 * Whether a registry row was registered by this host, so that its pid can be tested or signalled
 * here. Rows written before the hostname column existed carry an empty name and are treated as
 * local, which is how every row was read before. Used as part of Cacti's lib functionality.
 *
 * @param array $r A row from the processes table.
 *
 * @return bool True when the row's pid belongs to this host.
 */
function cacti_process_registry_row_is_local($r) {
	$hostname = isset($r['hostname']) ? (string) $r['hostname'] : '';

	return $hostname === '' || $hostname === cacti_process_registry_hostname();
}

/**
 * Deletes exactly the registry row that was read, and no row that has replaced it since.
 * Retiring a row by task alone, or by task and pid, can delete a registration another process
 * made after the row was read, and pids can coincide across hosts. The row id cannot. Used as
 * part of Cacti's lib functionality.
 *
 * @param array $r A row read from the processes table, including its id.
 *
 * @return bool True when the row was deleted.
 */
function cacti_process_registry_retire($r) {
	$deleted = db_execute_prepared('DELETE FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?
		AND pid = ?',
		array($r['id'], $r['tasktype'], $r['taskname'], $r['taskid'], $r['pid']));

	/* a failed statement's error logging can overwrite the shared affected-row count */
	return $deleted !== false && db_affected_rows() > 0;
}

/**
 * Returns the rows of a cleanup loop that this host may test and signal, retiring another host's
 * rows once they have timed out. A pid registered on another host names a process there, so a
 * cleanup loop must not test or signal it here. Left in place for good, though, the row of a
 * child that died with its host would hold a task, or a parent waiting for its children to drain,
 * until someone retired it by hand. Once its timeout has passed it is retired by id, without a
 * signal. Used as part of Cacti's lib functionality.
 *
 * @param mixed $rows Rows read from the processes table, including their ids.
 *
 * @return array The rows registered by this host, or before hostnames were recorded.
 */
function cacti_process_registry_local_rows($rows) {
	$local = array();

	if (!is_array($rows)) {
		return $local;
	}

	foreach ($rows as $r) {
		if (cacti_process_registry_row_is_local($r)) {
			$local[] = $r;

			continue;
		}

		db_execute_prepared('DELETE FROM processes
			WHERE id = ?
			AND pid = ?
			AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
			array($r['id'], $r['pid']));
	}

	return $local;
}

/**
 * Retires the timed-out registrations for a task that this host did not make, without signalling
 * anything. That is another host's rows, and rows from before the hostname column existed, whose
 * pids may belong to another host too. For callers that count registrations rather than reading
 * them, such as a parent waiting for its children to drain after its poller moved host. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $tasktype The task type.
 * @param string $taskname The task name.
 *
 * @return int The number of rows retired.
 */
function cacti_process_registry_retire_expired_foreign($tasktype, $taskname) {
	if (!db_table_exists('processes') || !cacti_process_registry_has_hostname()) {
		return 0;
	}

	$deleted = db_execute_prepared('DELETE FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND hostname != ?
		AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
		array($tasktype, $taskname, cacti_process_registry_hostname()));

	return $deleted === false ? 0 : (int) db_affected_rows();
}

/**
 * Whether a registry row read earlier is still held, retiring it first if its timeout has passed.
 * For a caller that must wait for a process on another host, whose pid cannot be tested here, to
 * finish: the process releases its row when it ends, or its timeout retires the row. Used as part
 * of Cacti's lib functionality.
 *
 * @param array $r A row read from the processes table, including its id.
 *
 * @return bool True while the row remains, or when that cannot be read.
 */
function cacti_process_registry_row_held($r) {
	db_execute_prepared('DELETE FROM processes
		WHERE id = ?
		AND pid = ?
		AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
		array($r['id'], $r['pid']));

	$held = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM processes
		WHERE id = ?
		AND pid = ?',
		array($r['id'], $r['pid']));

	return $held === false || $held === null || $held > 0;
}

/**
 * Clears a task's registration by hand, for a command line script run with --clear-registration.
 * A process that crashed leaves its row behind, and register_process_start() keeps a row
 * registered under another host name until its timeout, as a pid cannot be tested on another
 * host. After a host is renamed, that keeps the task refused for the whole timeout. The operator
 * who asks for --clear-registration vouches that no other host runs the task, so a row from
 * another host is cleared without a test. --force does not clear a registration, as scripts that
 * start Cacti pass it on every start while another host may be installing. A row of this host,
 * or from before host names were recorded, is cleared only when its pid is not running here;
 * any running process keeps it, whatever program it runs, except this process, which has not
 * registered yet. Without the posix extension no pid can be tested, so such a row is cleared
 * too, as register_process_start() would reclaim it. Used as part of Cacti's lib functionality.
 *
 * @param string $tasktype The task type.
 * @param string $taskname The task name.
 * @param int $taskid The task id.
 *
 * @return bool True when a registration was cleared.
 */
function cacti_process_registry_clear_stale($tasktype, $taskname, $taskid = 0) {
	if (!db_table_exists('processes')) {
		return false;
	}

	$r = db_fetch_row_prepared('SELECT *
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		array($tasktype, $taskname, $taskid));

	if (!cacti_sizeof($r)) {
		return false;
	}

	$details = sprintf('(%s, %s, %s, Host %s, Process %s, Started %s)', $tasktype, $taskname, $taskid, $r['hostname'] ?? '', cacti_process_pid_for_log($r['pid']), $r['started'] ?? '');

	/* this process has not registered yet, so a row naming its pid was left by a process now gone */
	if (cacti_process_registry_row_is_local($r) && $r['pid'] != getmypid() && cacti_process_signalable($r['pid'])) {
		cacti_log('NOTE: Not clearing the process registration, its process is still running on this host! ' . $details, false, 'POLLER');

		return false;
	}

	if (!cacti_process_registry_retire($r)) {
		return false;
	}

	cacti_log('WARNING: Clearing a stale process registration by request! ' . $details, false, 'POLLER');

	return true;
}

/**
 * Remove registry rows whose process no longer exists on this host. A process that is killed, or
 * a host that restarts, leaves its rows behind now that they are no longer held in memory.
 *
 * Only rows this host registered are examined. A row from another host names a pid in that
 * host's process table, and testing it here would remove the registration of a task still
 * running there. Rows without a host name, from before the column existed, may name such a pid
 * too, so they are not tested either: once their task's timeout has passed they are retired
 * without a test, as nothing would retire a row whose task is not started again.
 *
 * Only the existence of the pid is tested. cacti_process_still_running() also compares the
 * target with the calling script, which suits a task checking its own previous run but would
 * report every other task's process as gone when called from here. A pid that has been reused
 * by an unrelated program keeps its row until the task's timeout retires it. Used as part of
 * Cacti's lib functionality.
 *
 * @return int The number of rows removed.
 */
function cacti_process_registry_prune() {
	/* without a way to test a pid, every row would look dead */
	if (!function_exists('posix_kill') || !db_table_exists('processes')) {
		return 0;
	}

	/* without the hostname column no row can be told apart from another host's */
	if (!cacti_process_registry_ensure_table() && !cacti_process_registry_has_hostname()) {
		return 0;
	}

	$removed = 0;
	$retired = db_execute('DELETE FROM processes
		WHERE hostname = \'\'
		AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()');

	if ($retired !== false) {
		$removed += (int) db_affected_rows();
	}

	$processes = db_fetch_assoc_prepared('SELECT *
		FROM processes
		WHERE hostname = ?',
		array(cacti_process_registry_hostname()));

	if (cacti_sizeof($processes)) {
		foreach ($processes as $r) {
			/* a pid this account may not signal still exists */
			if (cacti_process_signalable($r['pid'])) {
				continue;
			}

			cacti_log(sprintf('NOTE: Removing registered process that is no longer running! (%s, %s, %s, %s)', $r['tasktype'], $r['taskname'], $r['taskid'], cacti_process_pid_for_log($r['pid'])), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

			if (cacti_process_registry_retire($r)) {
				$removed++;
			}
		}
	}

	return $removed;
}

/**
 * Public function to register a process in Cacti's process table. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $tasktype Mandatory task type.
 * @param string $taskname Mandatory task name.
 * @param int $taskid Optional task id.
 * @param int $timeout Optional timeout.
 *
 * @return bool Success - true if you can start running, else false if another version is running
 *   and has not ended.
 */
function register_process_start($tasktype, $taskname, $taskid = 0, $timeout = 300) {
	$pid = getmypid();

	if (!db_table_exists('processes')) {
		// We return true here because we assume there is no process blocking start
		return true;
	}

	cacti_process_registry_ensure_table();

	$r = db_fetch_row_prepared('SELECT *,
		IF(UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP(), UNIX_TIMESTAMP(started), 0) AS timeout_exceeded,
		UNIX_TIMESTAMP() AS `current_timestamp`
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		array($tasktype, $taskname, $taskid));

	if (!cacti_sizeof($r)) {
		cacti_log(sprintf('NOTE: Registering process! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $pid), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

		$registered = register_process($tasktype, $taskname, $taskid, $pid, $timeout);
	} elseif ($r['timeout_exceeded']) {
		$timeout_pid = $r['pid'];
		$logged_timeout_pid = cacti_process_pid_for_log($timeout_pid);

		if (!cacti_process_registry_row_is_local($r)) {
			/* the pid names a process on the other host, which cannot be tested or signalled here */
			cacti_log(sprintf('WARNING: Retiring timed-out process registered on another host without signalling it! (%s, %s, %s, Process %s, Host %s)', $tasktype, $taskname, $taskid, $logged_timeout_pid, $r['hostname']), false, 'POLLER');

			cacti_process_registry_retire($r);
			$registered = register_process($tasktype, $taskname, $taskid, $pid, $timeout);
		} elseif (is_system_pid($timeout_pid)) {
			// Never signal a reserved PID. The row has exceeded its own timeout,
			// so retire it and register this invocation to keep the task recoverable.
			cacti_log(sprintf('WARNING: Refusing to kill registered process with a reserved system PID! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $logged_timeout_pid), false, 'POLLER');

			cacti_process_registry_retire($r);
			$registered = register_process($tasktype, $taskname, $taskid, $pid, $timeout);
		} elseif ($timeout_pid > 0) {
			if (cacti_process_still_running($timeout_pid)) {
				cacti_log(sprintf('ERROR: Process being killed due to timeout! (%s, %s, %s, Process %s, Time %s, Timeout %s, Timestamp %s)', $tasktype, $taskname, $taskid, $logged_timeout_pid, $r['timeout_exceeded'], $r['timeout'], $r['current_timestamp']), false, 'POLLER');

				cacti_process_kill($timeout_pid, SIGTERM);
			}

			/* a process killed by a signal can leave its statement running */
			cacti_process_kill_db_connection($r);

			cacti_process_registry_retire($r);
			$registered = register_process($tasktype, $taskname, $taskid, $pid, $timeout);
		} else {
			// Should never be reached
			cacti_log(sprintf('ERROR: Failed registering process.  Invalid pid found.  Unable to kill! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $r['pid']), false, 'POLLER');

			return false;
		}
	} elseif (!cacti_process_registry_row_is_local($r)) {
		cacti_log(sprintf('NOTE: Failed registering process.  Process is registered on another host and has not timed out! (%s, %s, %s, %s, Host %s)', $tasktype, $taskname, $taskid, $pid, $r['hostname']), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

		return false;
	} elseif (cacti_process_still_running($r['pid'])) {
		cacti_log(sprintf('NOTE: Failed registering process.  Old process still running and has not timed out! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $pid), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

		return false;
	} else {
		cacti_log(sprintf('WARNING: Detected process that is exited and did not unregister first! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $pid), false, 'POLLER');
		cacti_process_kill_db_connection($r);

		cacti_process_registry_retire($r);
		$registered = register_process($tasktype, $taskname, $taskid, $pid, $timeout);
	}

	if (!$registered) {
		cacti_log(sprintf('NOTE: Failed registering process.  Another process registered first! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $pid), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);
	}

	return $registered;
}

/**
 * Register a process in Cacti's process table, against the name of this host. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $tasktype Mandatory task type.
 * @param string $taskname Mandatory task name.
 * @param int $taskid Mandatory task id.
 * @param int $pid Mandatory pid.
 * @param int $timeout Mandatory timeout.
 *
 * @return bool True when this process now holds the task, false when another process holds it.
 */
function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
	if (!db_table_exists('processes')) {
		return true;
	}

	$columns = 'tasktype, taskname, taskid, pid, timeout';
	$values  = '?, ?, ?, ?, ?';
	$params  = array($tasktype, $taskname, $taskid, $pid, $timeout);

	/* a pid only identifies a process on the host that registered it */
	if (cacti_process_registry_has_hostname()) {
		$columns .= ', hostname';
		$values  .= ', ?';
		$params[] = cacti_process_registry_hostname();
	}

	/* record this process's database connection, so a process that kills it for running too
	 * long can end the connection too; see cacti_process_kill_db_connection(). Only a command
	 * line process does: a web request's connection can outlive it in a pooled worker. */
	if (PHP_SAPI == 'cli' && db_column_exists('processes', 'connection_id')) {
		$columns .= ', connection_id';
		$values  .= ', CONNECTION_ID()';
	}

	$inserted = db_execute_prepared("INSERT IGNORE INTO processes ($columns, started, last_update)
		VALUES ($values, NOW(), NOW())",
		$params);

	/* the unique task key lets one insert through when two processes register together;
	 * a failed statement's error logging can overwrite the shared affected-row count */
	return $inserted !== false && db_affected_rows() > 0;
}

/**
 * Remove a process from Cacti's process table. Only rows this host registered, or rows from
 * before the hostname column existed, are removed. A worker left running on a host its poller
 * has moved away from would otherwise release the registration its replacement made. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $tasktype Mandatory task type.
 * @param string $taskname Mandatory task name.
 * @param int $taskid Optional task id.
 * @param int $pid Optional task pid.
 *
 * @return void Bool.
 */
function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
	if (!db_table_exists('processes')) {
		return true;
	}

	if (cacti_process_registry_has_hostname()) {
		$hostname = cacti_process_registry_hostname();

		if ($pid == -1) {
			db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND hostname IN (\'\', ?)',
				array($tasktype, $taskname, $taskid, $hostname));
		} else {
			db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND pid = ?
				AND hostname IN (\'\', ?)',
				array($tasktype, $taskname, $taskid, $pid, $hostname));
		}
	} elseif ($pid == -1) {
		db_execute_prepared('DELETE FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?',
			array($tasktype, $taskname, $taskid));
	} else {
		db_execute_prepared('DELETE FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?
			AND pid = ?',
			array($tasktype, $taskname, $taskid, $pid));
	}
}

/**
 * Update the process table last_update timestamp. Used as part of Cacti's lib functionality.
 *
 * @param string $tasktype Mandatory task type.
 * @param string $taskname Mandatory task name.
 * @param int $taskid Optional task id.
 *
 * @return void Bool.
 */
function heartbeat_process($tasktype, $taskname, $taskid = 0) {
	if (!db_table_exists('processes')) {
		return true;
	}

	db_execute_prepared('UPDATE processes
		SET last_update = NOW()
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		array($tasktype, $taskname, $taskid));
}

/**
 * Determine whether an executable path names a supported PHP interpreter. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $path Executable path obtained from procfs.
 *
 * @return bool True for PHP CLI, CGI, FPM, and phpdbg variants.
 */
function cacti_process_executable_is_php_interpreter($path) {
	return preg_match('/^php(?:(?:-fpm|-cgi|dbg)?[0-9.]*)$/i', basename($path)) === 1;
}

/**
 * Whether $pid runs the same program we do PHP commands are compared by script path while native
 * commands are compared by their kernel-resolved executable. A visible caller script and native
 * target are a mismatch. If only the target exposes a PHP script, wrappers such as
 * PHP-FPM/mod_php make the result inconclusive. An unreadable identity is reported separately
 * from a positive mismatch. Liveness callers may then preserve the process row. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $pid The process id to compare against this one.
 *
 * @return bool|null True for the same command, false for a positive mismatch, or null when procfs
 *   cannot establish identity.
 */
function cacti_process_identity_matches($pid) {
	global $config;

	$pid           = (int) $pid;

	if ($pid === getmypid()) {
		return true;
	}

	$self_cmdline  = @file_get_contents('/proc/' . getmypid() . '/cmdline');
	$other_cmdline = @file_get_contents('/proc/' . $pid . '/cmdline');

	/* PHP's executable path alone cannot distinguish two unrelated scripts.
	 * Compare script paths while ignoring flags that legitimately differ
	 * between master and worker instances of the same Cacti command. */
	if ($self_cmdline !== false && $self_cmdline !== '' && $other_cmdline !== false && $other_cmdline !== '') {
		$script = static function ($cmdline) {
			$skip_value = false;

			foreach (array_slice(explode("\0", $cmdline), 1) as $argument) {
				if ($skip_value) {
					$skip_value = false;

					continue;
				}

				// A PHP ini value can itself end in .php, such as an
				// auto_prepend_file. It is not the running script.
				if (in_array($argument, array('-d', '--define', '-c', '--php-ini'), true)) {
					$skip_value = true;

					continue;
				}

				if ($argument === '' || $argument[0] === '-') {
					continue;
				}

				if (preg_match('/\.php\z/i', $argument)) {
					$resolved = realpath($argument);

					return $resolved !== false ? $resolved : $argument;
				}
			}

			return false;
		};
		$mine_script   = $script($self_cmdline);
		$theirs_script = $script($other_cmdline);

		if ($mine_script !== false && $theirs_script !== false) {
			if (hash_equals($mine_script, $theirs_script)) {
				return true;
			}

			// These entry points share the install/master lock. Different
			// installer scripts must not look like a recycled, unrelated PID.
			if (isset($config['base_path'])) {
				$installers = array(
					realpath($config['base_path'] . '/cli/install_cacti.php'),
					realpath($config['base_path'] . '/cli/upgrade_database.php'),
					realpath($config['base_path'] . '/install/background.php'),
				);

				return in_array($mine_script, $installers, true) && in_array($theirs_script, $installers, true);
			}

			return false;
		}

		if (($mine_script === false) !== ($theirs_script === false)) {
			$hidden_pid = $mine_script === false ? getmypid() : $pid;
			$hidden_exe = @readlink('/proc/' . $hidden_pid . '/exe');

			/* A PHP wrapper may omit its script from argv, which is inconclusive.
			 * A readable native executable, however, is a positive mismatch. */
			if ($hidden_exe === false || cacti_process_executable_is_php_interpreter($hidden_exe)) {
				return null;
			}

			return false;
		}
	}

	$self_exe  = '/proc/' . getmypid() . '/exe';
	$other_exe = '/proc/' . $pid . '/exe';

	if (!is_link($self_exe) || !is_link($other_exe)) {
		return null;
	}

	$mine   = @readlink($self_exe);
	$theirs = @readlink($other_exe);

	if ($mine === false || $theirs === false) {
		return null;
	}

	if ($mine !== $theirs) {
		return false;
	}

	/* If argv is unavailable, matching PHP interpreters do not establish that
	 * the registered process runs the same Cacti script. */
	return cacti_process_executable_is_php_interpreter($mine) ? null : true;
}

/**
 * Returns how many seconds ago a process started, from its start time in /proc. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $pid The pid of the process.
 * @param string $proc_root The root of the process file system.
 *
 * @return float|null The age of the process in seconds, or null when /proc cannot tell.
 */
function cacti_process_age($pid, $proc_root = '/proc') {
	$stat   = is_readable($proc_root . '/' . (int) $pid . '/stat') ? @file_get_contents($proc_root . '/' . (int) $pid . '/stat') : false;
	$uptime = is_readable($proc_root . '/uptime') ? @file_get_contents($proc_root . '/uptime') : false;

	if ($stat === false || $uptime === false || strrpos($stat, ')') === false) {
		return null;
	}

	/* the command name in field 2 can hold spaces and parentheses; the fields after it cannot */
	$fields = preg_split('/\s+/', trim(substr($stat, strrpos($stat, ')') + 1)));
	$uptime = explode(' ', trim($uptime))[0];

	/* field 22, the start time in clock ticks after boot, is the 20th after the command name */
	if (!isset($fields[19]) || !ctype_digit($fields[19]) || !is_numeric($uptime)) {
		return null;
	}

	$ticks = 100;

	if (function_exists('posix_sysconf') && defined('POSIX_SC_CLK_TCK') && posix_sysconf(POSIX_SC_CLK_TCK) > 0) {
		$ticks = (int) posix_sysconf(POSIX_SC_CLK_TCK);
	}

	$process_age = (float) $uptime - (int) $fields[19] / $ticks;

	/* LXCFS virtualizes /proc/uptime but not the start times, which count from the host's boot */
	return $process_age < 0 ? null : $process_age;
}

/**
 * Whether a live pid is still the process that registered a task. That process was running when
 * the row was written, so it is at least as old as the row. A pid the kernel has given to a newer
 * process since then fails the test, whatever the newer process runs. Ages are compared rather
 * than clock times, so a database server whose clock differs from this host's does not matter.
 * register_process_start() records the pid of the PHP process that calls it, so a process whose
 * executable is not a PHP interpreter is not the registrant either. That includes a web server
 * worker running mod_php, which this sweep therefore never signals; a PHP-FPM worker passes. A
 * negative process age means the two clocks do not match, as in a container whose uptime is
 * virtualized, so the answer is left to the caller. Used as part of Cacti's lib functionality.
 *
 * @param mixed $pid The pid recorded in the processes table.
 * @param float $registered_age Seconds since the row's started time, as the database counts them.
 * @param string $proc_root The procfs mount point.
 *
 * @return bool|null True for the registrant, false for another process, or null when procfs
 *   cannot tell.
 */
function cacti_process_is_registrant($pid, $registered_age, $proc_root = '/proc') {
	if (!cacti_process_pid_is_valid($pid)) {
		return false;
	}

	$pid         = (int) $pid;
	$process_age = cacti_process_age($pid, $proc_root);

	if ($process_age === null) {
		return null;
	}

	/* NOW() drops the fraction of a second, and the two ages are read a moment apart */
	if ($process_age + 2 < (float) $registered_age) {
		return false;
	}

	$program = @readlink($proc_root . '/' . $pid . '/exe');

	if ($program === false || $program === '') {
		$cmdline = @file_get_contents($proc_root . '/' . $pid . '/cmdline');
		$program = $cmdline === false ? '' : explode("\0", $cmdline)[0];
	}

	if ($program === '') {
		return null;
	}

	/* a binary replaced while the process runs, as by a PHP upgrade, reads as "path (deleted)" */
	return cacti_process_executable_is_php_interpreter(preg_replace('/ \(deleted\)\z/', '', $program));
}

/**
 * Whether the process that registered a timed-out row is still running. The sweep runs from a
 * different script than the task it ends, so cacti_process_still_running(), which compares the
 * target with the caller's own script, would report every other task as gone.
 * cacti_process_is_registrant() asks instead whether the pid still belongs to the process that
 * wrote the row. Without procfs, the comparison and bare liveness test used before are kept. Used
 * as part of Cacti's lib functionality.
 *
 * @param array $process The process table row, with its registered_age.
 * @param string $proc_root The procfs mount point.
 *
 * @return bool True when the registrant is running and this process may signal it.
 */
function cacti_process_registrant_running($process, $proc_root = '/proc') {
	if (!isset($process['registered_age'])) {
		return cacti_process_still_running($process['pid']);
	}

	if (!cacti_process_signalable($process['pid'], false)) {
		return false;
	}

	$registrant = cacti_process_is_registrant($process['pid'], $process['registered_age'], $proc_root);

	return $registrant ?? cacti_process_still_running($process['pid']);
}

/**
 * Whether this process could deliver a signal to $pid This deliberately skips /proc identity,
 * because its callers read false as "stale, clear the row and run". An identity check that
 * answered no for a live process could clear a row out from under a running collector and let a
 * second one start. EPERM therefore counts as proof that the PID exists. Bounded first, so a
 * value pid_t cannot hold never reaches the kernel as -1. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $pid The pid recorded in a table.
 * @param bool $permission_denied_is_alive Treat EPERM as proof of life.
 *
 * @return bool True when the pid exists, including an EPERM refusal.
 */
function cacti_process_signalable($pid, $permission_denied_is_alive = true) {
	if (!cacti_process_pid_is_valid($pid) || !function_exists('posix_kill')) {
		return false;
	}

	$pid = (int) $pid;

	if (posix_kill($pid, 0)) {
		return true;
	}

	/* EPERM proves the process exists even though this account cannot signal
	 * it. Callers must preserve that process's registry row. */
	return $permission_denied_is_alive && function_exists('posix_get_last_error') && posix_get_last_error() === 1;
}

/**
 * Signal a pid that was read from a process table A stored pid can hold a value the kernel will
 * not read as the caller means it. processes.pid is int(10) unsigned, so a corrupted row can
 * carry 4294967295, and posix_kill() narrows that to a 32 bit pid_t of -1, which kill(2) reads as
 * every process the caller is permitted to signal. Refusing it here logs the row so an operator
 * can find it. is_system_pid() decides what is out of range: PID 1, anything that cannot name a
 * process, and anything wider than pid_t. The wrapper deliberately does not inspect /proc
 * ownership. Spine is commonly setuid, so its executable link may be unreadable even though it is
 * the task registered in the row. The registry is the ownership record; PID 1 and the pid_t
 * bounds are the platform-independent signal guards. Used as part of Cacti's lib functionality.
 *
 * @param int $pid The pid read from a process table.
 * @param int $signal The signal to send.
 * @param string $environ Log environment to record a refusal under.
 *
 * @return bool True when the signal was sent.
 */
function cacti_process_kill($pid, $signal = SIGTERM, $environ = 'POLLER') {
	if (!cacti_process_pid_is_valid($pid) || is_system_pid($pid)) {
		$logged_pid = cacti_process_pid_for_log($pid);
		cacti_log(sprintf('WARNING: Refusing to signal PID %s from a process table, which does not name a process a Cacti task can own!', $logged_pid), false, $environ);

		return false;
	}

	if (!function_exists('posix_kill')) {
		return false;
	}

	$pid = (int) $pid;

	return posix_kill($pid, $signal);
}

/**
 * End the database connection of a registered process that was just signaled or found gone. A
 * signal does not stop a statement the process is running: the server keeps running it and
 * holding its locks until it finishes, and PHP does not run the process's signal handler until
 * then. The running statement is killed first, then the connection, which rolls back any
 * transaction it left open and releases its locks. Only another connection of this database
 * user is ended. Used as part of Cacti's lib functionality.
 *
 * @param array $process The process table row, with the connection it recorded.
 * @param string $environ Log environment to record the action under.
 *
 * @return bool True when the statement or the connection was ended.
 */
function cacti_process_kill_db_connection($process, $environ = 'POLLER') {
	$connection_id = (int) ($process['connection_id'] ?? 0);

	if ($connection_id <= 0 || empty($process['started'])) {
		return false;
	}

	/* connection ids start over when the server restarts, so the recorded id still names this
	 * process's connection only if the server has been up since the process registered */
	$uptime = db_fetch_row("SHOW GLOBAL STATUS LIKE 'Uptime'", false);

	if (!isset($uptime['Value'])) {
		return false;
	}

	/* every column, since QUERY_ID exists only on MariaDB */
	$thread = db_fetch_row_prepared('SELECT *
		FROM information_schema.PROCESSLIST
		WHERE ID = ?
		AND ID != CONNECTION_ID()
		AND USER = SUBSTRING_INDEX(CURRENT_USER(), "@", 1)
		AND UNIX_TIMESTAMP() - ? <= UNIX_TIMESTAMP(?)',
		array($connection_id, (int) $uptime['Value'], $process['started']));

	if (!cacti_sizeof($thread)) {
		return false;
	}

	cacti_log(sprintf('WARNING: Ending database connection %d of the killed process, busy for %d seconds.', $connection_id, $thread['TIME']), false, $environ);

	/* MariaDB kills a statement by its own query id, which is not the connection id, so a
	 * statement that has already finished is never mistaken for the next one. MySQL has no
	 * query id and kills the statement the connection is running. */
	$query_killed = false;

	if (($thread['COMMAND'] ?? '') != 'Sleep') {
		if (isset($thread['QUERY_ID'])) {
			$query_killed = (bool) db_execute_prepared('KILL QUERY ID ?', array((int) $thread['QUERY_ID']), false);
		} else {
			$query_killed = (bool) db_execute_prepared('KILL QUERY ?', array($connection_id), false);
		}
	}

	/* the process may already have closed the connection once its statement ended */
	$connection_killed = (bool) db_execute_prepared('KILL CONNECTION ?', array($connection_id), false);

	return $query_killed || $connection_killed;
}

/**
 * Test whether a PID is one Cacti must never signal from the registry. init owns pid 1 on every
 * platform, so a tampered or reused pid column could otherwise take down the host's own service
 * manager. PID 1 remains reserved on every platform. Other low process IDs are valid in PID
 * namespaces and must not be treated as system processes merely due to their number. A pid wider
 * than the platform process-id type is refused for a different reason. posix_kill() narrows its
 * argument to a 32 bit pid_t, so 4294967295, the largest value the pid column holds, reaches the
 * kernel as -1, which signals every process the poller is permitted to signal. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $pid The process id to test.
 *
 * @return bool True when the PID must be skipped.
 */
function is_system_pid($pid) {
	if (!cacti_process_pid_is_valid($pid)) {
		return true;
	}

	$pid = (int) $pid;

	return $pid === 1;
}

/**
 * Allow a Cacti plugin or scheduled task to be bulk cleaned. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $tasktype Optional task type.
 * @param string $taskname Optional task name.
 * @param string $taskid Optional task id.
 * @param string $pid Optional pid.
 *
 * @return void Bool.
 */
function timeout_kill_registered_processes($tasktype = '', $taskname = '', $taskid = 0, $pid = -1) {
	if (!db_table_exists('processes')) {
		return true;
	}

	$sql_where = '';
	$params    = array();

	if ($tasktype != '') {
		$sql_where .= ' AND tasktype = ?';
		$params[] = $tasktype;
	}

	if ($taskname != '') {
		$sql_where .= ' AND taskname = ?';
		$params[] = $taskname;
	}

	if ($taskid != 0) {
		$sql_where .= ' AND taskid = ?';
		$params[] = $taskid;
	}

	if ($pid != -1) {
		$sql_where .= ' AND pid = ?';
		$params[] = $pid;
	}

	$processes = db_fetch_assoc_prepared("SELECT *, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started) AS registered_age
		FROM processes
		WHERE UNIX_TIMESTAMP() > UNIX_TIMESTAMP(started) + timeout
		$sql_where", $params);

	if (cacti_sizeof($processes)) {
		foreach($processes as $r) {
			$pid = $r['pid'];
			$logged_pid = cacti_process_pid_for_log($pid);

			if (!cacti_process_registry_row_is_local($r)) {
				/* the pid names a process on the other host, which cannot be tested or signalled here */
				cacti_log(sprintf('ERROR: Process registered on another host timed out and was not signalled! (%s, %s, %s, %s, Host %s)', $r['tasktype'], $r['taskname'], $r['taskid'], $logged_pid, $r['hostname']), false, 'POLLER');
			} elseif (is_system_pid($pid)) {
				cacti_log(sprintf('WARNING: Refusing to kill registered process with a reserved system PID! (%s, %s, %s, %s)', $r['tasktype'], $r['taskname'], $r['taskid'], $logged_pid), false, 'POLLER');

			} elseif (cacti_process_registrant_running($r)) {
				cacti_log(sprintf('ERROR: Process killed due to timeout! (%s, %s, %s, %s)', $r['tasktype'], $r['taskname'], $r['taskid'], $logged_pid), false, 'POLLER');
				cacti_process_kill($pid, SIGTERM);
				cacti_process_kill_db_connection($r);
			} else {
				cacti_log(sprintf('ERROR: Detected process that is gone and did not unregister first! (%s, %s, %s, %s)', $r['tasktype'], $r['taskname'], $r['taskid'], $logged_pid), false, 'POLLER');
				cacti_process_kill_db_connection($r);
			}

			cacti_process_registry_retire($r);
		}
	}
}
