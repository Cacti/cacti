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

define('RRD_NL', " \\\n");
define('MAX_FETCH_CACHE_SIZE', 5);

if (read_config_option('storage_location')) {
	global $encryption;
	$encryption = true;
}

/**
 * Handles the escape command. Used as part of Cacti's lib functionality.
 *
 * @param mixed $command The command.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function escape_command($command) {
	// The rrdtool remote protocol (rrdtool -) is newline-delimited. RRD_NL
	// line-continuations are already collapsed to spaces before this point, so
	// any CR/LF remaining here comes from interpolated data (e.g. an
	// SNMP-substituted value) and would inject a second rrdtool command. Strip
	// them. GHSA-hcj6-pmvx-fwgr / GHSA-967c-6qj7-q7rh.
	return str_replace(array("\r", "\n"), ' ', (string) $command);
	#return preg_replace("/(\\\$|`)/", "", $command); # current cacti code
	#TODO return preg_replace((\\\$(?=\w+|\*|\@|\#|\?|\-|\\\$|\!|\_|[0-9]|\(.*\))|`(?=.*(?=`)))","$2", $command);  #suggested by ldevantier to allow for a single $
}

/**
 * Set the language environment variable for rrdtool functions. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $lang The desired language to set.
 *
 * @return void Null.
 */
function rrdtool_set_language($lang = -1) {
	global $prev_lang, $prev_lc_numeric;

	$prev_lang       = getenv('LANG');
	$prev_lc_numeric = getenv('LC_NUMERIC');

	if ($lang == -1) {
		putenv('LANG=' . str_replace('-', '_', CACTI_LOCALE) . '.UTF-8');
	} else {
		putenv('LANG=C.UTF-8');
		putenv('LC_NUMERIC=C');
	}
}

/**
 * Restore the default language environment variable after rrdtool functions. Used as part of
 * Cacti's lib functionality.
 *
 * @return void Null.
 */
function rrdtool_reset_language() {
	global $prev_lang, $prev_lc_numeric;

	if ($prev_lang === false || $prev_lang === null) {
		putenv('LANG');
	} else {
		putenv('LANG=' . $prev_lang);
	}

	if ($prev_lc_numeric === false || $prev_lc_numeric === null) {
		putenv('LC_NUMERIC');
	} else {
		putenv('LC_NUMERIC=' . $prev_lc_numeric);
	}
}

/**
 * Handles the RRD init. Used as part of Cacti's lib functionality.
 *
 * @param bool $output_to_term The output to term.
 * @param bool $read_response Whether the caller requires one RRDtool response per command.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function rrd_init($output_to_term = true, $read_response = false) {
	global $config;

	$force_storage_location_local = (isset($config['force_storage_location_local']) && $config['force_storage_location_local'] === true ) ? true : false;
	$function = ($force_storage_location_local === false && read_config_option('storage_location')) ? '__rrd_proxy_init' : '__rrd_init';

	if ($read_response && $function === '__rrd_init') {
		return __rrd_init_acknowledged();
	}

	/* the proxy takes a log context, not the output flag */
	return $function === '__rrd_init' ? __rrd_init($output_to_term) : __rrd_proxy_init();
}

/**
 * Handles the RRD init. Used as part of Cacti's lib functionality.
 *
 * @param bool $output_to_term The output to term.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function __rrd_init($output_to_term = true) {
	global $config;

	/* set the rrdtool default font */
	if (read_config_option('path_rrdtool_default_font')) {
		putenv('RRD_DEFAULT_FONT=' . read_config_option('path_rrdtool_default_font'));
	}

	rrdtool_set_language();

	$rrdtool = cacti_escapeshellarg(read_config_option('path_rrdtool'));

	if ($output_to_term) {
		$command = $rrdtool . ' - ';
	} elseif ($config['cacti_server_os'] == 'win32') {
		$command = $rrdtool . ' - > nul';
	} else {
		$command = $rrdtool . ' - > /dev/null 2>&1';
	}

	return popen($command, 'w');
}

/**
 * Open a reusable local RRDtool process whose command pipe carries response metadata.
 *
 * RRDtool emits exactly one terminal OK or ERROR line for each command written to its
 * standard input. Keeping stdout and stderr together lets Boost acknowledge a command
 * before it advances an archive cursor without launching a process per update.
 *
 * @return resource|false Writable RRDtool command pipe, or false when startup fails.
 */
function __rrd_init_acknowledged() {
	$binary = read_config_option('path_rrdtool');

	if (!is_file($binary) || !is_executable($binary)) {
		return false;
	}

	if (read_config_option('path_rrdtool_default_font')) {
		putenv('RRD_DEFAULT_FONT=' . read_config_option('path_rrdtool_default_font'));
	}

	rrdtool_set_language();

	$descriptors = array(
		0 => array('pipe', 'r'),
		1 => array('pipe', 'w'),
		2 => array('redirect', 1),
	);
	$output_file = false;

	/**
	 * Windows cannot select on proc_open pipes and non-blocking pipe reads are unreliable, so a
	 * blocking read could wait on a hung RRDtool forever. RRDtool writes its responses to a private
	 * file instead, which __rrd_read_acknowledgement() polls without blocking until its deadline.
	 */
	if (PHP_OS_FAMILY === 'Windows') {
		$output_file = tempnam(sys_get_temp_dir(), 'cacti_rrd');

		if ($output_file === false) {
			rrdtool_reset_language();

			return false;
		}

		$descriptors[1] = array('file', $output_file, 'w');
	}

	$process = proc_open(array($binary, '-'), $descriptors, $pipes);

	if (!is_resource($process)) {
		if ($output_file !== false) {
			@unlink($output_file);
		}

		rrdtool_reset_language();

		return false;
	}

	if ($output_file !== false) {
		$pipes[1] = fopen($output_file, 'rb');

		if ($pipes[1] === false) {
			fclose($pipes[0]);
			proc_terminate($process, 9);
			proc_close($process);
			@unlink($output_file);
			rrdtool_reset_language();

			return false;
		}

		stream_context_set_option($pipes[0], 'cacti', 'rrd_output_file', $output_file);
	}

	if (PHP_OS_FAMILY !== 'Windows') {
		stream_set_blocking($pipes[1], false);
	}

	stream_context_set_option($pipes[0], 'cacti', 'rrd_output', $pipes[1]);
	stream_context_set_option($pipes[0], 'cacti', 'rrd_process', $process);

	return $pipes[0];
}

/**
 * Read one bounded response from an acknowledged RRDtool worker.
 *
 * A timed-out or oversized response permanently poisons the worker. The caller must close it;
 * silently falling back to a write-only process would acknowledge data that RRDtool may reject.
 *
 * @param resource $input Writable command pipe returned by __rrd_init_acknowledged().
 * @param int $timeout Maximum seconds to wait for one complete response.
 *
 * @return string|false Complete RRDtool response, or false on protocol/worker failure.
 */
function __rrd_read_acknowledgement($input, $timeout = 30) {
	$options = stream_context_get_options($input);

	if (!isset($options['cacti']['rrd_output'], $options['cacti']['rrd_process'])) {
		return false;
	}

	$output   = $options['cacti']['rrd_output'];
	$process  = $options['cacti']['rrd_process'];
	$windows  = PHP_OS_FAMILY === 'Windows';
	$deadline = microtime(true) + max(1, (int) $timeout);
	$buffer   = '';

	while (strlen($buffer) <= 65536) {
		$remaining = $deadline - microtime(true);

		/* the Windows response file reaches EOF between responses; process exit is checked below */
		if ($remaining <= 0 || (!$windows && feof($output))) {
			break;
		}

		if ($windows) {
			while (true) {
				/* sample the status before reading so output written before an exit is not lost */
				$status  = proc_get_status($process);
				$running = is_array($status) && $status['running'];

				/* seeking in place clears the EOF flag left by the previous empty read */
				fseek($output, 0, SEEK_CUR);
				$chunk = fread($output, 65537 - strlen($buffer));

				if ($chunk === false || $chunk !== '' || !$running || microtime(true) >= $deadline) {
					break;
				}

				usleep(10000);
			}
		} else {
			$read    = array($output);
			$write   = null;
			$except  = null;
			$seconds = (int) $remaining;
			$micros  = (int) (($remaining - $seconds) * 1000000);
			$ready   = stream_select($read, $write, $except, $seconds, $micros);

			if ($ready === false || $ready === 0) {
				break;
			}

			$chunk = stream_get_contents($output);
		}

		if ($chunk === false || $chunk === '') {
			break;
		}

		$buffer .= $chunk;

		if (strlen($buffer) > 65536) {
			break;
		}

		if (preg_match('/(?:^|\n)(?:OK(?:[ \t][^\r\n]*)?|ERROR:[^\r\n]*)\r?$/m', $buffer) === 1 &&
			preg_match('/\r?\n$/', $buffer) === 1) {
			return $buffer;
		}
	}

	stream_context_set_option($input, 'cacti', 'rrd_failed', true);
	proc_terminate($process, 9);

	return false;
}

/**
 * Write a complete RRDtool protocol frame to a pipe.
 *
 * A blocking pipe may still accept fewer bytes than requested. Treating any positive partial
 * write as success can leave RRDtool waiting for the rest of a command while Boost waits for an
 * acknowledgement that can never arrive.
 *
 * @param resource $stream Writable RRDtool pipe.
 * @param string $payload Complete newline-terminated protocol frame.
 *
 * @return bool True only when every byte was written.
 */
function __rrd_write_all($stream, $payload) {
	$length = strlen($payload);
	$offset = 0;

	while ($offset < $length) {
		$written = @fwrite($stream, substr($payload, $offset));

		if ($written === false || $written === 0) {
			return false;
		}

		$offset += $written;
	}

	return true;
}

/**
 * Validate a local RRD path against a configured storage root.
 *
 * Missing descendants are allowed only when every lexical component is ordinary and their
 * nearest existing ancestor resolves inside the configured root. Existing symlink pivots that
 * leave the root are rejected.
 *
 * @param string $base_path Configured RRA root.
 * @param string $path Existing or proposed path below the root.
 * @param bool $must_exist Whether the complete path must already exist.
 *
 * @return bool True when the path is contained by the configured root.
 */
function rrdtool_local_path_is_valid($base_path, $path, $must_exist = false) {
	if (!is_string($base_path) || !is_string($path) || $base_path === '' || $path === '' ||
		strpos($base_path, "\0") !== false || strpos($path, "\0") !== false) {
		return false;
	}

	$base_input = rtrim(str_replace('\\', '/', $base_path), '/');
	$path_input = rtrim(str_replace('\\', '/', $path), '/');
	$comparison_base = PHP_OS_FAMILY === 'Windows' ? strtolower($base_input) : $base_input;
	$comparison_path = PHP_OS_FAMILY === 'Windows' ? strtolower($path_input) : $path_input;

	if ($comparison_path !== $comparison_base &&
		strpos($comparison_path . '/', $comparison_base . '/') !== 0) {
		return false;
	}

	$relative = ltrim(substr($path_input, strlen($base_input)), '/');

	foreach(preg_split('~[\\\\/]+~', $relative, -1, PREG_SPLIT_NO_EMPTY) as $component) {
		if ($component === '.' || $component === '..') {
			return false;
		}
	}

	$base_real = realpath($base_path);

	if ($base_real === false || !is_dir($base_real)) {
		return false;
	}

	$candidate = $must_exist ? realpath($path) : false;

	if ($must_exist && $candidate === false) {
		return false;
	}

	if ($candidate === false) {
		$candidate = $path;

		while (!file_exists($candidate) && dirname($candidate) !== $candidate) {
			$candidate = dirname($candidate);
		}

		$candidate = realpath($candidate);
	}

	if ($candidate === false) {
		return false;
	}

	$base_real = rtrim(str_replace('\\', '/', $base_real), '/');
	$candidate = rtrim(str_replace('\\', '/', $candidate), '/');

	if (PHP_OS_FAMILY === 'Windows') {
		$base_real = strtolower($base_real);
		$candidate = strtolower($candidate);
	}

	return $candidate === $base_real || strpos($candidate . '/', $base_real . '/') === 0;
}

/**
 * Log a warning when an RRDfile that is about to be updated is outside the RRA folder. The update
 * still runs; a later release refuses it. Each folder is checked once per process, because a poller
 * run can update thousands of files in the same one. Structured paths use a folder for each Device,
 * so a process names only the first few folders. Realtime graphs keep their files in their own cache
 * folder, so those are left out.
 *
 * @param string $path The RRDfile path.
 * @param string $logopt Cacti log facility.
 *
 * @return bool True when a warning was logged.
 */
function rrdtool_warn_outside_rra($path, $logopt = 'POLLER') {
	global $config;

	static $checked = array();
	static $logged  = 0;

	/* the RRDtool proxy keeps the files on its own server */
	if (empty($config['rra_path']) || read_config_option('storage_location') > 0) {
		return false;
	}

	$folder = dirname($path);
	$key    = is_link($path) ? $path : $folder;

	if (isset($checked[$key])) {
		return false;
	}

	$checked[$key] = true;

	$base   = realpath($config['rra_path']);
	$actual = is_link($path) ? realpath($path) : realpath($folder);

	/* a folder that does not exist yet is checked when the file is created */
	if ($base === false || $actual === false || rrdtool_local_path_is_valid($base, $actual, true)) {
		return false;
	}

	if ($actual === realpath((string) read_config_option('realtime_cache_path')) && preg_match('/^user_[a-zA-Z0-9_-]+_[0-9]+\.rrd\z/', basename($path)) === 1) {
		return false;
	}

	if (++$logged > 5) {
		return false;
	}

	cacti_log("WARNING: Updating RRDfiles in '" . $folder . "', which is outside the RRA folder '" . $config['rra_path'] . "'.  Cacti 1.3 will not update them unless the folder is allowed in its settings." . ($logged == 5 ? '  This process does not list any further folders.' : ''), false, $logopt);

	return true;
}

/**
 * Create a local structured RRD directory while preserving inherited group collaboration.
 *
 * The nearest existing ancestor supplies owner, group, permission bits, and setgid. An explicit
 * chmod after mkdir restores bits that the process umask may remove. Existing directories are
 * never rewritten, so administrator-managed ACLs and modes remain authoritative.
 *
 * @param string $base_path Configured RRA root.
 * @param string $directory Structured directory to create below the root.
 * @param string $logopt Cacti log facility.
 * @param bool|null &$permissions_ok Set false when creation succeeds but ownership/mode repair
 *   or verification fails.
 *
 * @return bool True when the directory exists after the operation, false on creation failure.
 */
function rrdtool_create_structured_directory($base_path, $directory, $logopt = 'POLLER', &$permissions_ok = null) {
	$permissions_ok = true;
	$base_path      = rtrim($base_path, DIRECTORY_SEPARATOR);
	$directory      = rtrim($directory, DIRECTORY_SEPARATOR);

	if (!rrdtool_local_path_is_valid($base_path, $directory, is_dir($directory))) {
		cacti_log("ERROR: Refusing to create structured RRD path outside '$base_path': '$directory'", false, $logopt);

		return false;
	}

	if (is_dir($directory)) {
		return true;
	}

	$ancestor = $directory;

	while (!is_dir($ancestor) && $ancestor !== $base_path) {
		$parent = dirname($ancestor);

		if ($parent === $ancestor) {
			break;
		}

		$ancestor = $parent;
	}

	if (!is_dir($ancestor)) {
		cacti_log("ERROR: Unable to find an existing parent for structured RRD path '$directory'", false, $logopt);

		return false;
	}

	$owner_id = fileowner($ancestor); // NOSONAR existing ancestor containment was validated above
	$group_id = filegroup($ancestor); // NOSONAR existing ancestor containment was validated above
	$mode     = fileperms($ancestor) & 07777; // NOSONAR existing ancestor containment was validated above

	$new_paths = array();
	$path      = $directory;

	while ($path !== $ancestor && strpos($path . DIRECTORY_SEPARATOR, $ancestor . DIRECTORY_SEPARATOR) === 0) {
		$new_paths[] = $path;
		$parent = dirname($path);

		if ($parent === $path) {
			break;
		}

		$path = $parent;
	}

	foreach(array_reverse($new_paths) as $path) {
		$parent = dirname($path);

		if (!rrdtool_local_path_is_valid($base_path, $parent, true) ||
			(!is_dir($path) && !@mkdir($path, $mode & 0777) && !is_dir($path)) || // NOSONAR parent containment is validated immediately before creation
			!rrdtool_local_path_is_valid($base_path, $path, true)) { // NOSONAR validated parent and post-create containment
			cacti_log("ERROR: Unable to safely create structured RRD path '$path'", false, $logopt);

			return false;
		}

		$path = realpath($path);

		if ($path === false) {
			return false;
		}

		$path_ok = true;

		if (function_exists('posix_getuid') && posix_getuid() == 0) {
			$path_ok = chown($path, $owner_id) && chgrp($path, $group_id); // NOSONAR canonical path validated above
		}

		$path_ok = chmod($path, $mode) && $path_ok; // NOSONAR canonical path validated above
		clearstatcache(true, $path); // NOSONAR canonical path validated above
		$actual_mode  = fileperms($path) & 07777; // NOSONAR canonical path validated above
		$actual_group = filegroup($path); // NOSONAR canonical path validated above
		$expected_setgid = $mode & 02000;

		if (($actual_mode & 02000) !== $expected_setgid || $actual_group !== $group_id) {
			$path_ok = false;
		}

		if (!$path_ok) {
			$permissions_ok = false;
			cacti_log("WARNING: Structured RRD path '$path' was created but its inherited owner/group/setgid arrangement could not be fully applied.", false, $logopt);
		}
	}

	return true;
}

/**
 * Apply the structured directory's collaborative group policy to a newly created RRD file.
 *
 * A group-writable parent makes the file group-readable and group-writable so a writer whose
 * identity differs from the file owner can update it. Failure is reported separately and does
 * not rewrite the RRDtool create acknowledgement.
 *
 * @param string $file Newly created RRD file.
 * @param string $logopt Cacti log facility.
 * @param string $base_path Configured RRA root.
 *
 * @return bool True when owner/group/mode verification succeeds.
 */
function rrdtool_apply_file_permissions($file, $logopt = 'POLLER', $base_path = '') {
	if ($base_path === '') {
		cacti_log("WARNING: No RRA path was given for permission assignment of RRD file '$file'.", false, $logopt);

		return false;
	}

	if (is_link($file)) {
		cacti_log("WARNING: RRD file '$file' is a symbolic link and was not assigned permissions.", false, $logopt);

		return false;
	}

	/* Validate without requiring the file to exist first, so a traversal or
	 * out-of-tree path is reported at the normal level even when missing. */
	if (!rrdtool_local_path_is_valid($base_path, $file)) {
		cacti_log("WARNING: RRD file '$file' is not a valid path below the RRA path '$base_path' and was not assigned permissions.", false, $logopt);

		return false;
	}

	/* An RRD that has not been created yet (e.g. a first poll) is benign, so
	 * only report it at medium poller verbosity. */
	if (!file_exists($file)) {
		cacti_log("WARNING: RRD file '$file' does not exist for permission assignment.", false, $logopt, POLLER_VERBOSITY_MEDIUM);

		return false;
	}

	if (!is_file($file) || !rrdtool_local_path_is_valid($base_path, $file, true)) {
		cacti_log("WARNING: RRD file '$file' is not a regular file below the RRA path '$base_path' and was not assigned permissions.", false, $logopt);

		return false;
	}

	$file = realpath($file);

	if ($file === false) {
		return false;
	}

	$directory = dirname($file);
	$owner_id  = fileowner($directory); // NOSONAR canonical file path is contained by base_path
	$group_id  = filegroup($directory); // NOSONAR canonical file path is contained by base_path
	$dir_mode  = fileperms($directory) & 07777; // NOSONAR canonical file path is contained by base_path
	$file_mode = fileperms($file) & 0777; // NOSONAR canonical file path is contained by base_path
	$mode      = $file_mode;
	$success   = true;

	if ($dir_mode & 0020) {
		$mode |= 0060;
	}

	if (function_exists('posix_getuid') && posix_getuid() == 0) {
		$success = chown($file, $owner_id) && chgrp($file, $group_id); // NOSONAR canonical path validated above
	}

	$success = chmod($file, $mode) && $success; // NOSONAR canonical path validated above
	clearstatcache(true, $file); // NOSONAR canonical path validated above
	$success = filegroup($file) === $group_id && // NOSONAR canonical path validated above
		((fileperms($file) & 0060) === ($mode & 0060)) && $success;

	if (!$success) {
		cacti_log("WARNING: RRD file '$file' was created but its collaborative owner/group/mode arrangement could not be fully applied.", false, $logopt);
	}

	return $success;
}

/**
 * Connects to RRDtool proxy server 1, or to the backup server for any other id. An IPv6
 * address, bracketed or not, needs an IPv6 socket, so each attempt creates the socket for
 * its own server.
 *
 * @param int $rrdp_id The proxy server id, 1 for the primary server.
 * @param string $logopt The logopt.
 *
 * @return mixed The connected socket, or false on failure.
 */
function __rrd_proxy_connect($rrdp_id, $logopt) {
	$server = trim((string) read_config_option($rrdp_id == 1 ? 'rrdp_server' : 'rrdp_server_backup'), '[]');
	$port   = read_config_option($rrdp_id == 1 ? 'rrdp_port' : 'rrdp_port_backup');
	$family = filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? AF_INET6 : AF_INET;

	$rrdp_socket = @socket_create($family, SOCK_STREAM, SOL_TCP);
	if ($rrdp_socket === false) {
		cacti_log('CACTI2RRDP ERROR: Unable to create socket to connect to RRDtool Proxy Server', false, $logopt, POLLER_VERBOSITY_LOW);
		return false;
	}

	if (@socket_connect($rrdp_socket, $server, (int) $port) === false) {
		cacti_log('CACTI2RRDP ERROR: Unable to connect to RRDtool Proxy Server #' . $rrdp_id, false, $logopt, POLLER_VERBOSITY_LOW);
		@socket_close($rrdp_socket);
		return false;
	}

	return $rrdp_socket;
}

/**
 * Handles the RRD proxy init. Used as part of Cacti's lib functionality.
 *
 * @param string $logopt The logopt.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function __rrd_proxy_init($logopt = 'WEBLOG') {
	global $encryption;
	$terminator = "_EOT_\r\n";
	$encryption = true;

	if ( read_config_option('rrdp_load_balancing') == 'on' ) {
		$rrdp_id = random_int(1, 2);
	} else {
		$rrdp_id = 1;
	}

	$rrdp_socket = __rrd_proxy_connect($rrdp_id, $logopt);

	if ($rrdp_socket === false) {
		/* try to use backup path */
		$rrdp_id = ($rrdp_id + 1) % 2;
		$rrdp_socket = __rrd_proxy_connect($rrdp_id, $logopt);

		if ($rrdp_socket === false) {
			return false;
		}
	}

	$rrdp_fingerprint = ($rrdp_id == 1 ) ? read_config_option('rrdp_fingerprint') : read_config_option('rrdp_fingerprint_backup');

	socket_write($rrdp_socket, read_config_option('rsa_public_key') . $terminator);

	/* read public key being returned by the proxy server */
	$rrdp_public_key = '';
	while(1) {
		$recv = socket_read($rrdp_socket, 1000, PHP_BINARY_READ );
		if ($recv === false) {
			/* timeout  */
			cacti_log('CACTI2RRDP ERROR: Public RSA Key Exchange - Time-out while reading', false, $logopt, POLLER_VERBOSITY_LOW);
			$rrdp_public_key = false;
			break;
		} elseif ($recv == '') {
			cacti_log('CACTI2RRDP ERROR: Session closed by Proxy.', false, $logopt, POLLER_VERBOSITY_LOW);
			/* session closed by Proxy */
			break;
		} else {
			$rrdp_public_key .= $recv;
			if (strpos($rrdp_public_key, $terminator) !== false) {
				$rrdp_public_key = trim(trim($rrdp_public_key, $terminator));
				break;
			}
		}
	}

	try {
		$rsa = \phpseclib4\Crypt\PublicKeyLoader::loadPublicKey($rrdp_public_key);
		$fingerprint = $rsa->getFingerprint();
	} catch (Throwable $e) {
		cacti_log('CACTI2RRDP ERROR: Invalid RSA public key returned by proxy.', false, $logopt, POLLER_VERBOSITY_LOW);
		@socket_shutdown($rrdp_socket, 2);
		@socket_close($rrdp_socket);

		return false;
	}

	if ($rrdp_fingerprint != $fingerprint) {
		cacti_log('CACTI2RRDP ERROR: Mismatch RSA Fingerprint.', false, $logopt, POLLER_VERBOSITY_LOW);
		@socket_shutdown($rrdp_socket, 2);
		@socket_close($rrdp_socket);
		return false;
	} else {
		$rrdproxy = array($rrdp_socket, $rrdp_public_key);
		/* set the rrdtool default font */
		if (read_config_option('path_rrdtool_default_font')) {
			rrdtool_execute('setenv RRD_DEFAULT_FONT ' . cacti_escapeshellarg(read_config_option('path_rrdtool_default_font')), false, RRDTOOL_OUTPUT_NULL, $rrdproxy, $logopt = 'WEBLOG');
		}

		/* the RRDtool Proxy Server always encrypts, so there is no encryption setting to negotiate */
		return $rrdproxy;
	}
}

/**
 * Handles the RRD close. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function rrd_close() {
	global $config;
	$args = func_get_args();
	$force_storage_location_local = (isset($config['force_storage_location_local']) && $config['force_storage_location_local'] === true) ? true : false;
	$function = ($force_storage_location_local === false && read_config_option('storage_location')) ? '__rrd_proxy_close' : '__rrd_close';
	return call_user_func_array($function, $args);
}

/**
 * Handles the RRD close. Used as part of Cacti's lib functionality.
 *
 * @param mixed $rrdtool_pipe The rrdtool pipe.
 *
 * @return void No value is returned.
 */
function __rrd_close($rrdtool_pipe) {
	/* close the rrdtool file descriptor */
	if (is_resource($rrdtool_pipe)) {
		$options = stream_context_get_options($rrdtool_pipe);

		if (isset($options['cacti']['rrd_process'], $options['cacti']['rrd_output'])) {
			fclose($rrdtool_pipe);
			fclose($options['cacti']['rrd_output']);
			proc_close($options['cacti']['rrd_process']);

			if (isset($options['cacti']['rrd_output_file'])) {
				@unlink($options['cacti']['rrd_output_file']);
			}
		} else {
			pclose($rrdtool_pipe);
		}
	}

	rrdtool_reset_language();
}

/**
 * Handles the RRD proxy close. Used as part of Cacti's lib functionality.
 *
 * @param mixed $rrdp The rrdp.
 *
 * @return void No value is returned.
 */
function __rrd_proxy_close($rrdp) {
	/* close the rrdtool proxy server connection */
	$terminator = "_EOT_\r\n";
	if ($rrdp) {
		$packet = encrypt('quit', $rrdp[1]);
		if ($packet !== false) {
			socket_write($rrdp[0], $packet . $terminator);
		}
		@socket_shutdown($rrdp[0], 2);
		@socket_close($rrdp[0]);
		return;
	}
}

/**
 * Handles the encrypt. Used as part of Cacti's lib functionality.
 *
 * @param string $output The output.
 * @param string $rsa_key The RSA key.
 *
 * @return string The resulting string.
 */
function encrypt($output, $rsa_key) {
	global $encryption;

	if ($encryption) {
		try {
			/* Preserve the RRDproxy protocol's phpseclib 2 OAEP/SHA-1 wire
			 * format while using the maintained Composer dependency. */
			$rsa = \phpseclib4\Crypt\PublicKeyLoader::loadPublicKey($rsa_key)
				->withPadding(\phpseclib4\Crypt\RSA::ENCRYPTION_OAEP)
				->withHash('sha1')
				->withMGFHash('sha1');
			$aes = new \phpseclib4\Crypt\Rijndael('cbc');
			$aes_key = random_bytes(32);

			$aes->setKey($aes_key);
			$aes->setIV(str_repeat("\0", 16));
			$ciphertext = base64_encode($aes->encrypt($output));
			$encrypted_key = base64_encode($rsa->encrypt($aes_key));
			$aes_key_length = str_pad(dechex(strlen($encrypted_key)), 3, '0', STR_PAD_LEFT);

			return $aes_key_length . $encrypted_key . $ciphertext;
		} catch (Throwable $e) {
			return false;
		}
	} else {
		return $output;
	}
}

/**
 * Handles the decrypt. Used as part of Cacti's lib functionality.
 *
 * @param string $input The input.
 *
 * @return string|false The resulting string.
 */
function decrypt($input) {
	global $encryption;

	if ($encryption) {
		if (!is_string($input) || strlen($input) < 4 || !ctype_xdigit(substr($input, 0, 3))) {
			return false;
		}

		$aes_key_length = hexdec(substr($input, 0, 3));
		if ($aes_key_length <= 0 || $aes_key_length > strlen($input) - 3) {
			return false;
		}

		$encrypted_key = base64_decode(substr($input, 3, $aes_key_length), true);
		$ciphertext = base64_decode(substr($input, 3 + $aes_key_length), true);
		if ($encrypted_key === false || $ciphertext === false) {
			return false;
		}

		try {
			$rsa = \phpseclib4\Crypt\PublicKeyLoader::loadPrivateKey(read_config_option('rsa_private_key'))
				->withPadding(\phpseclib4\Crypt\RSA::ENCRYPTION_OAEP)
				->withHash('sha1')
				->withMGFHash('sha1');
			$aes_key = $rsa->decrypt($encrypted_key);
			if (!is_string($aes_key) || strlen($aes_key) < 16) {
				return false;
			}

			$aes = new \phpseclib4\Crypt\Rijndael('cbc');
			/* phpseclib 2 silently truncated oversized Rijndael keys to 32 bytes.
			 * Retain compatibility with packets produced by existing proxies. */
			$aes->setKey(substr($aes_key, 0, 32));
			$aes->setIV(str_repeat("\0", 16));

			return $aes->decrypt($ciphertext);
		} catch (Throwable $e) {
			return false;
		}
	} else {
		return $input;
	}
}

/**
 * Handles the rrdtool execute. Used as part of Cacti's lib functionality.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function rrdtool_execute() {
	global $config;

	$args = func_get_args();
	$force_storage_location_local = (isset($config['force_storage_location_local']) && $config['force_storage_location_local'] === true) ? true : false;
	$function = ($force_storage_location_local === false && read_config_option('storage_location')) ? '__rrd_proxy_execute' : '__rrd_execute';

	return call_user_func_array($function, $args);
}

/**
 * Execute an RRDtool command and return the output. Used as part of Cacti's lib functionality.
 *
 * @param string|array $command_line The RRDtool command to execute. An array is quoted here, one
 *   element per argument. A caller passing a string quotes each variable argument with
 *   cacti_escapeshellarg() as it builds the line; the assembled line is never quoted.
 * @param bool $log_to_stdout Whether to echo output to stdout.
 * @param int $output_flag Output format constant (RRDTOOL_OUTPUT_*).
 * @param mixed $rrdtool_pipe An open RRDtool pipe resource, or null.
 * @param string $logopt Logging context identifier.
 *
 * @return mixed The command output in the requested format.
 */
function __rrd_execute($command_line, $log_to_stdout, $output_flag, $rrdtool_pipe = false, $logopt = 'WEBLOG') {
	global $config;

	if (is_array($command_line)) {
		$cmd = array_shift($command_line);
		$command_line = $cmd . ' ' . implode(' ', array_map('cacti_escapeshellarg', $command_line));
	}

	static $last_command;
	$pipe_options = is_resource($rrdtool_pipe) ? stream_context_get_options($rrdtool_pipe) : array();
	$read_response = isset($pipe_options['cacti']['rrd_output']);

	if (!empty($pipe_options['cacti']['rrd_failed'])) {
		return false;
	}

	if (!is_numeric($output_flag)) {
		$output_flag = RRDTOOL_OUTPUT_STDOUT;
	}

	/* WIN32: before sending this command off to rrdtool, get rid
	of all of the backslash (\) characters. Unix does not care; win32 does.
	Also make sure to replace all of the backslashes at the end of the line,
	but make sure not to get rid of newlines (\n) that are supposed to be
	in there (text format) */
	$command_line = str_replace("\\\n", ' ', $command_line);

	/* output information to the log file if appropriate */
	cacti_log('CACTI2RRD: ' . read_config_option('path_rrdtool') . " $command_line", $log_to_stdout, $logopt, POLLER_VERBOSITY_DEBUG);

	$debug = '';
	/* if we want to see the error output from rrdtool; make sure to specify this */
	if ($config['cacti_server_os'] != 'win32') {
		if (($output_flag == RRDTOOL_OUTPUT_STDERR || $output_flag == RRDTOOL_OUTPUT_RETURN_STDERR) && !is_resource($rrdtool_pipe)) {
			$debug .= ' 2>&1';
		}
	}

	/* use popen to eliminate the zombie issue */
	if ($config['cacti_server_os'] == 'unix') {
		$pipe_mode = 'r';
	} else {
		$pipe_mode = 'rb';
	}

	/* an empty $rrdtool_pipe array means no fp is available */
	if (!is_resource($rrdtool_pipe)) {
		if (substr($command_line, 0, 5) == 'fetch' || substr($command_line, 0, 4) == 'info') {
			rrdtool_set_language('en');
		} else {
			rrdtool_set_language();
		}

		cacti_session_close();

		if (is_file(read_config_option('path_rrdtool')) && is_executable(read_config_option('path_rrdtool'))) {
			$descriptorspec = array(
				0 => array('pipe', 'r'),
				1 => array('pipe', 'w')
			);

            if ($config['is_web']) {
                if (isset($_COOKIE['CactiTimeZone'])) {
                    $gmt_offset = $_COOKIE['CactiTimeZone'];
                    cacti_time_zone_set($gmt_offset);
                }
            }

			$process = proc_open(cacti_escapeshellarg(read_config_option('path_rrdtool')) . ' - ' . $debug, $descriptorspec, $pipes);

			if (!is_resource($process)) {
				unset($process);
			} else {
				__rrd_write_all($pipes[0], escape_command($command_line) . "\r\nquit\r\n");
				fclose($pipes[0]);
				$fp = $pipes[1];
			}
		} else {
			cacti_log("ERROR: RRDtool executable not found, not executable or error in path '" . read_config_option('path_rrdtool') . "'.  No output written to RRDfile.");
		}

		rrdtool_reset_language();
	} else {
		$i = 0;
		while (1) {
			if (!__rrd_write_all($rrdtool_pipe, escape_command(" $command_line") . "\r\n")) {
				cacti_log("ERROR: Detected RRDtool Crash on '$command_line'.  Last command was '$last_command'");

				if ($read_response) {
					stream_context_set_option($rrdtool_pipe, 'cacti', 'rrd_failed', true);

					return false;
				}

				/* close the invalid pipe */
				rrd_close($rrdtool_pipe);

				/* open a new rrdtool process */
				$rrdtool_pipe = rrd_init();

				if (!is_resource($rrdtool_pipe)) {
					cacti_log("FATAL: RRDtool could not be restarted. Giving up on '$command_line'.");

					return false;
				}

				if ($i > 4) {
					cacti_log("FATAL: RRDtool Restart Attempts Exceeded. Giving up on '$command_line'.");

					/* the process just started is not used, so close it */
					rrd_close($rrdtool_pipe);

					return false;
				} else {
					$i++;
				}

				continue;
			} else {
				fflush($rrdtool_pipe);

				break;
			}
		}
	}

	/* store the last command to provide rrdtool segfault diagnostics */
	$last_command = $command_line;

	if ($read_response) {
		$response = __rrd_read_acknowledgement($rrdtool_pipe);

		if ($response === false || $output_flag == RRDTOOL_OUTPUT_RETURN_STDERR) {
			return $response;
		}

		if ($output_flag == RRDTOOL_OUTPUT_BOOLEAN) {
			return preg_match('/(?:^|\n)OK(?: |\r?\n|$)/', $response) === 1;
		}

		if ($output_flag == RRDTOOL_OUTPUT_NULL) {
			return;
		}

		rrdtool_trim_output($response);

		return $response;
	}

	if (!isset($fp)) {
		return;
	}

	switch ($output_flag) {
		case RRDTOOL_OUTPUT_STDOUT:
		case RRDTOOL_OUTPUT_GRAPH_DATA:
			$output = '';
			while (!feof($fp)) {
				$output .= fgets($fp, 4096);
			}

			if (isset($process)) {
				fclose($fp);
				proc_close($process);
			}

			rrdtool_trim_output($output);

			return $output;
			break;
		case RRDTOOL_OUTPUT_STDERR:
		case RRDTOOL_OUTPUT_RETURN_STDERR:
			$output = '';
			while (!feof($fp)) {
				$output .= fgets($fp, 4096);
			}

			if (isset($process)) {
				fclose($fp);
				proc_close($process);
			}

			rrdtool_trim_output($output);

			if (substr($output, 1, 3) == 'PNG') {
				return 'OK';
			}

			if (substr($output, 0, 5) == '<?xml') {
				return 'SVG/XML Output OK';
			}

			if ($output_flag == RRDTOOL_OUTPUT_RETURN_STDERR) {
				return $output;
			} else {
				print $output;
			}

			break;
		case RRDTOOL_OUTPUT_BOOLEAN:
			/* RRDtool acknowledges a command only once it is complete */
			$output = stream_get_contents($fp);

			if (isset($process)) {
				fclose($fp);
				proc_close($process);
			}

			return preg_match('/(?:^|\n)OK(?: |\r?\n|$)/', (string) $output) === 1;
			break;
		case RRDTOOL_OUTPUT_NULL:
		default:
			/* the output is not wanted, but RRDtool may finish writing it before the process is reaped */
			if (isset($process)) {
				while (!feof($fp)) {
					if (fread($fp, 65536) === false) {
						break;
					}
				}

				fclose($fp);
				proc_close($process);
			}

			return;
			break;
	}
}

/**
 * Handles the rrdtool trim output. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$output The output.
 *
 * @return void No value is returned.
 */
function rrdtool_trim_output(&$output) {
	global $config;

	/* When using RRDtool with proc_open for long strings
	 * and using the '-' to handle standard in from inside
	 * the process, RRDtool automatically appends stderr
	 * to stdout for batch programs to parse the output
	 * string.  So, therefore, we have to prune that
	 * output.
	 */
	if ($config['cacti_server_os'] == 'win32') {
		$output = rtrim($output, "OK \n\r");
		$okpos  = strlen($output);
	} else {
		$okpos = strrpos($output, 'OK u:');
		if ($okpos !== false) {
			$output = substr($output, 0, $okpos);
		}
	}
}

/**
 * Execute an RRDtool command through the remote proxy. Used as part of Cacti's lib functionality.
 *
 * @param string|array $command_line RRDtool command string, or one string argument per array
 *   element.
 * @param bool $log_to_stdout Whether to echo log output.
 * @param int $output_flag Requested RRDTOOL_OUTPUT_* result mode.
 * @param mixed $rrdp Existing proxy connection tuple, or an empty value.
 * @param string $logopt Logging context identifier.
 *
 * @return mixed Output in the requested mode, or false when transport/protocol validation fails.
 */
function __rrd_proxy_execute($command_line, $log_to_stdout, $output_flag, $rrdp='', $logopt = 'WEBLOG') {
	global $config, $encryption;

	static $last_command;
	$end_of_packet = "_EOP_\r\n";
	$end_of_sequence = "_EOT_\r\n";

	if (!is_numeric($output_flag)) {
		$output_flag = RRDTOOL_OUTPUT_STDOUT;
	}

	/* quote an argument list the same way as __rrd_execute() */
	if (is_array($command_line)) {
		$cmd = array_shift($command_line);
		$command_line = $cmd . ' ' . implode(' ', array_map('cacti_escapeshellarg', $command_line));
	}

	/* WIN32: before sending this command off to rrdtool, get rid
	of all of the '\' characters. Unix does not care; win32 does.
	Also make sure to replace all of the fancy "\"s at the end of the line,
	but make sure not to get rid of the "\n"s that are supposed to be
	in there (text format) */
	$command_line = str_replace(array($config['rra_path'], "\\\n"), array('.', ' '), $command_line);

	/* output information to the log file if appropriate */
	cacti_log('CACTI2RRDP: ' . read_config_option('path_rrdtool') . " $command_line", $log_to_stdout, $logopt, POLLER_VERBOSITY_DEBUG);

	/* store the last command to provide rrdtool segfault diagnostics */
	$last_command = $command_line;
	$rrdp_auto_close = false;

	if (!$rrdp) {
		$rrdp = __rrd_proxy_init($logopt);
		$rrdp_auto_close = true;
	}

	if (!$rrdp) {
		cacti_log('CACTI2RRDP ERROR: Unable to connect to RRDtool proxy.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
		return null;
	} else {
		cacti_log('CACTI2RRDP NOTE: Connection to RRDtool proxy has already been established.', $log_to_stdout, $logopt, POLLER_VERBOSITY_DEBUG);
	}

	$rrdp_socket = $rrdp[0];
	$rrdp_public_key = $rrdp[1];

	if (strlen($command_line) >= 8192) {
		$command_line = gzencode($command_line, 1);
	}
	$packet = encrypt($command_line, $rrdp_public_key);
	if ($packet === false) {
		cacti_log('CACTI2RRDP ERROR: Proxy message encryption failed.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);

		if ($rrdp_auto_close) {
			__rrd_proxy_close($rrdp);
		}

		return null;
	}

	socket_write($rrdp_socket, $packet . $end_of_sequence);

	$input = '';
	$output = '';

	while(1) {
		$recv = socket_read($rrdp_socket, 100000, PHP_BINARY_READ );
		if ($recv === false) {
			cacti_log('CACTI2RRDP ERROR: Data Transfer - Time-out while reading.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
			break;
		} elseif ($recv == '') {
			/* session closed by Proxy */
			if ($output) {
				cacti_log('CACTI2RRDP ERROR: Session closed by Proxy.', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);
			}
			break;
		} else {
			$input .= $recv;
			if (strpos($input, $end_of_sequence) !== false) {
				$input = str_replace($end_of_sequence, '', $input);
				$transactions = explode($end_of_packet, $input);
				foreach ($transactions as $transaction) {
					$packet = $transaction;
					$transaction = decrypt($transaction);
					if ($transaction === false) {
						cacti_log('CACTI2RRDP ERROR: Proxy message decryption failed: ###' . $packet . '###', $log_to_stdout, $logopt, POLLER_VERBOSITY_LOW);

						break 2;
					}
					if (strpos($transaction, "\x1f\x8b") === 0) {
						$transaction = gzdecode($transaction);
					}
					$output .= $transaction;
					if (substr_count($output, 'OK u') || substr_count($output, 'ERROR:')) {
						cacti_log('RRDP: ' . $output, $log_to_stdout, $logopt, POLLER_VERBOSITY_DEBUG);
						break 2;
					}
				}
			}
		}
	}

	if ($rrdp_auto_close) {
		__rrd_proxy_close($rrdp);
	}

	switch ($output_flag) {
		case RRDTOOL_OUTPUT_NULL:
			return;
		case RRDTOOL_OUTPUT_STDOUT:
		case RRDTOOL_OUTPUT_GRAPH_DATA:
			return rtrim(substr($output, 0, strpos($output, 'OK u')));
			break;
		case RRDTOOL_OUTPUT_STDERR:
		case RRDTOOL_OUTPUT_RETURN_STDERR:
			if (substr($output, 1, 3) == 'PNG') {
				return 'OK';
			}
			if (substr($output, 0, 5) == 'GIF87') {
				return 'OK';
			}
			if (substr($output, 0, 5) == '<?xml') {
			    return 'SVG/XML Output OK';
            }
			if ($output_flag == RRDTOOL_OUTPUT_RETURN_STDERR) {
				return $output;
			} else {
				print $output;
			}
			break;
		case RRDTOOL_OUTPUT_BOOLEAN :
			return (substr_count($output, 'OK u')) ? true : false;
			break;
	}
}

/**
 * Handles the rrdtool function interface speed. Used as part of Cacti's lib functionality.
 *
 * @param array $data_local The data local.
 *
 * @return string The resulting string.
 */
function rrdtool_function_interface_speed($data_local) {
	/* a Data Source without a row has no interface, so the lookups find nothing and the default speed applies */
	$data_local = (is_array($data_local) ? $data_local : array()) + array('host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '');

	$ifHighSpeed = db_fetch_cell_prepared('SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name="ifHighSpeed"',
		array($data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index'])
	);

	$ifSpeed = db_fetch_cell_prepared('SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name="ifSpeed"',
		array($data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index'])
	);

	if (!empty($ifHighSpeed)) {
		$speed = $ifHighSpeed * 1000000;
	} elseif (!empty($ifSpeed)) {
		$speed = $ifSpeed;
	} else {
		$speed = read_config_option('default_interface_speed');

		if (empty($speed)) {
			$speed = '10000000000000';
		} else {
			$speed = $speed * 1000000;
		}
	}

	return $speed;
}

/**
 * Handles the rrdtool function create. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The local data ID.
 * @param bool $show_source The show source.
 * @param mixed $rrdtool_pipe The rrdtool pipe.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function rrdtool_function_create($local_data_id, $show_source, $rrdtool_pipe = false) {
	global $config, $data_source_types, $consolidation_functions, $encryption;

	include ($config['include_path'] . '/global_arrays.php');

	$data_source_path = get_data_source_path($local_data_id, true);

	if (!cacti_rrdtool_valid_path($data_source_path)) {
		cacti_log("ERROR: Invalid RRD file path for local_data_id: $local_data_id.", false, 'POLLER');

		return false;
	}

	/* ok, if that passes lets check to make sure an rra does not already
	exist, the last thing we want to do is overright data! */
	if ($show_source != true) {
		if (read_config_option('storage_location')) {
			if (rrdtool_execute_path_command('file_exists', $data_source_path, '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER')) {
				return -1;
			}
		} elseif (file_exists($data_source_path)) {
			return -1;
		}
	}

	/* the first thing we must do is make sure there is at least one
	rra associated with this data source... *
	UPDATE: As of version 0.6.6, we are splitting this up into two
	SQL strings because of the multiple DS per RRD support. This is
	not a big deal however since this function gets called once per
	data source */

	$rras = db_fetch_assoc_prepared('SELECT dtd.rrd_step, dsp.x_files_factor,
		dspr.steps, dspr.rows, dspc.consolidation_function_id,
		(dspr.rows*dspr.steps) AS rra_order
		FROM data_template_data AS dtd
		LEFT JOIN data_source_profiles AS dsp
		ON dtd.data_source_profile_id=dsp.id
		LEFT JOIN data_source_profiles_rra AS dspr
		ON dsp.id=dspr.data_source_profile_id
		LEFT JOIN data_source_profiles_cf AS dspc
		ON dsp.id=dspc.data_source_profile_id
		WHERE dtd.local_data_id = ?
		AND (dspr.steps IS NOT NULL OR dspr.rows IS NOT NULL)
		ORDER BY dspc.consolidation_function_id, rra_order, dspr.steps',
		array($local_data_id)
	);

	/* if we find that this DS has no RRA associated; get out */
	if (cacti_sizeof($rras) <= 0) {
		cacti_log("ERROR: There are no RRA's assigned to local_data_id: $local_data_id.");
		return false;
	}

	/* create the "--step" line */
	$create_ds = RRD_NL . '--start 0 --step '. $rras[0]['rrd_step'] . ' ' . RRD_NL;

	/**
	 * We have to check for Non-Templated Data Source first as they may not include
	 * a graph.  So, for that case, we need the RRDfile to include all data sources
	 */
	$data_template_id = db_fetch_cell_prepared('SELECT data_template_id
		FROM data_local
		WHERE id = ?',
		array($local_data_id));

	if ($data_template_id > 0) {
		$data_sources = db_fetch_assoc_prepared('SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.rrd_heartbeat,
			dtr.rrd_minimum, dtr.rrd_maximum, dtr.data_source_type_id
			FROM data_template_rrd AS dtr
			INNER JOIN graph_templates_item AS gti
			ON dtr.id = gti.task_item_id
			WHERE local_data_id = ?
			ORDER BY local_data_template_rrd_id',
			array($local_data_id)
		);
	} else {
		$data_sources = array();
	}

	/* a Data Source no Graph uses yet, or one without a Data Template, keeps every item */
	if (!cacti_sizeof($data_sources)) {
		$data_sources = db_fetch_assoc_prepared('SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.rrd_heartbeat,
			dtr.rrd_minimum, dtr.rrd_maximum, dtr.data_source_type_id
			FROM data_template_rrd AS dtr
			WHERE local_data_id = ?
			ORDER BY local_data_template_rrd_id',
			array($local_data_id)
		);
	}

	if (!cacti_sizeof($data_sources)) {
		cacti_log("ERROR: There are no Data Source items for local_data_id: $local_data_id.", false, 'POLLER');

		return false;
	}

	/**
	 * ONLY make a new DS entry if:
	 *
	 * - There are multiple data sources and this item is not the main one.
	 * - There are only one data source (then use it)
	 */
	if (cacti_sizeof($data_sources)) {
		$data_local = db_fetch_row_prepared('SELECT host_id,
			snmp_query_id, snmp_index
			FROM data_local
			WHERE id = ?',
			array($local_data_id)
		);

		$speed = rrdtool_function_interface_speed($data_local);

		foreach ($data_sources as $data_source) {
			/* use the cacti ds name by default or the user defined one, if entered */
			$data_source_name = get_data_source_item_name($data_source['id']);

			if (!cacti_rrdtool_valid_ds_name($data_source_name)) {
				cacti_log("ERROR: Invalid RRD data source name for local_data_id: $local_data_id.", false, 'POLLER');

				return false;
			}

			// Trim the data source maximum
			$data_source['rrd_maximum'] = trim($data_source['rrd_maximum']);

			if ($data_source['rrd_maximum'] == 'U') {
				/* in case no maximum is given, use "Undef" value */
				$data_source['rrd_maximum'] = 'U';
			} elseif (strpos($data_source['rrd_maximum'], '|query_') !== false) {
				/* in case a query variable is given, evaluate it */
				if ($data_source['rrd_maximum'] == '|query_ifSpeed|' || $data_source['rrd_maximum'] == '|query_ifHighSpeed|') {
					$data_source['rrd_maximum'] = $speed;
				} else {
					$data_source['rrd_maximum'] = substitute_snmp_query_data($data_source['rrd_maximum'], $data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index']);
				}
			} elseif ($data_source['rrd_maximum'] != 'U' && (float)$data_source['rrd_maximum'] <= (float)$data_source['rrd_minimum']) {
				/* max > min required, but take care of an "Undef" value */
				if ($data_source['data_source_type_id'] == 1 || $data_source['data_source_type_id'] == 4) {
					$data_source['rrd_maximum'] = 'U';
				} else {
					$data_source['rrd_maximum'] = (float)$data_source['rrd_minimum'] + 1;
				}
			}

			/* min==max==0 won't work with rrdtool */
			if ($data_source['rrd_minimum'] == 0 && $data_source['rrd_maximum'] == 0) {
				$data_source['rrd_maximum'] = 'U';
			}

			if (!cacti_rrdtool_valid_bound($data_source['rrd_minimum']) || !cacti_rrdtool_valid_bound($data_source['rrd_maximum'])) {
				cacti_log("ERROR: Invalid RRD data source bounds for local_data_id: $local_data_id.", false, 'POLLER');

				return false;
			}

			$create_ds .= "DS:$data_source_name:" . $data_source_types[$data_source['data_source_type_id']] . ':' . $data_source['rrd_heartbeat'] . ':' . $data_source['rrd_minimum'] . ':' . $data_source['rrd_maximum'] . RRD_NL;
		}
	}

	$create_rra = '';
	/* loop through each available RRA for this DS */
	foreach ($rras as $rra) {
		$create_rra .= 'RRA:' . $consolidation_functions[$rra['consolidation_function_id']] . ':' . $rra['x_files_factor'] . ':' . $rra['steps'] . ':' . $rra['rows'] . RRD_NL;
	}

	/**
	 * check for structured path configuration, if in place verify directory
	 * exists and if not create it.
	 */
	if (read_config_option('extended_paths') == 'on') {
		if (read_config_option('storage_location')) {
			if (rrdtool_execute_path_command('is_dir', dirname($data_source_path), '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER') === false) {
				if (rrdtool_execute_path_command('mkdir', dirname($data_source_path), '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER') === false) {
					cacti_log("ERROR: Unable to create directory '" . dirname($data_source_path) . "'", false);
				}
			}
		} elseif (!is_dir(dirname($data_source_path))) {
			if ($config['is_web'] == false || is_writable($config['rra_path'])) {
				$permissions_ok = true;

				if (!rrdtool_create_structured_directory($config['rra_path'], dirname($data_source_path), 'POLLER', $permissions_ok)) {
					cacti_log("ERROR: Unable to create directory '" . dirname($data_source_path) . "'", false);
				}
			} else {
				cacti_log("WARNING: Poller has not created structured path '" . dirname($data_source_path) . "' yet.", false);
			}
		}
	}

	if ($show_source == true) {
		return read_config_option('path_rrdtool') . ' create' . RRD_NL . "$data_source_path$create_ds$create_rra";
	} else {
		$success = rrdtool_execute("create $data_source_path $create_ds$create_rra", true, RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe, 'POLLER');

		if ($config['cacti_server_os'] != 'win32' && !read_config_option('storage_location')) {
			rrdtool_apply_file_permissions($data_source_path, 'POLLER', $config['rra_path']);
		}

		return $success;
	}
}

/**
 * Handles the rrdtool function update. Used as part of Cacti's lib functionality.
 *
 * @param array $update_cache_array The update cache array.
 * @param mixed $rrdtool_pipe The rrdtool pipe.
 * @param array $unused_data_source_names_by_id Optional local_data_id => unused
 *   data-source-name map, prefetched by poller_prefetch_rrd_field_names() in
 *   process_poller_output(). Avoids a per-item query for the common case where the caller
 *   already resolved this; falls back to a live per-item query for any local_data_id not
 *   present in the map (e.g. a caller that didn't prefetch).
 * @param array|null &$updated Acknowledged timestamps, keyed by local_data_id.
 *
 * @return int The resulting integer value.
 */
function rrdtool_function_update($update_cache_array, $rrdtool_pipe = false, $unused_data_source_names_by_id = array(), &$updated = null) {
	/* lets count the number of rrd files processed */
	$rrds_processed            = 0;
	$supports_skip_past_updates = null;
	$updated                   = array();

	/* rrd_init() without $read_response opens a pipe that discards RRDtool's replies, as
	 * realtime graphs do. No acknowledgement can be read from it, so a sent update counts. */
	$write_only_pipe = is_resource($rrdtool_pipe) && !isset(stream_context_get_options($rrdtool_pipe)['cacti']['rrd_output']);

	foreach ($update_cache_array as $rrd_path => $rrd_fields) {
		$create_rrd_file = false;

		if (!cacti_rrdtool_valid_path($rrd_path)) {
			cacti_log("ERROR: Invalid RRD file path in poller cache for local_data_id: {$rrd_fields['local_data_id']}.", false, 'POLLER');

			continue;
		}

		rrdtool_warn_outside_rra($rrd_path);

		if (is_array($rrd_fields['times']) && cacti_sizeof($rrd_fields['times'])) {
			/* create the rrd if one does not already exist */
			if (read_config_option('storage_location') > 0) {
				$file_exists = rrdtool_execute_path_command('file_exists', $rrd_path, '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER');
			} else {
				$file_exists = file_exists($rrd_path);
			}

			ksort($rrd_fields['times']);

			if ($file_exists === false) {
				$times = array_keys($rrd_fields['times']);
				rrdtool_function_create($rrd_fields['local_data_id'], false, $rrdtool_pipe);
				$create_rrd_file = true;
			}

			if (isset($rrd_fields['data_template_id'])) {
				$data_template_id = $rrd_fields['data_template_id'];
			} else {
				$data_template_id = db_fetch_cell_prepared('SELECT data_template_id
					FROM data_local
					WHERE id = ?',
					array($rrd_fields['local_data_id']));
			}

			if ($data_template_id > 0) {
				if (isset($unused_data_source_names_by_id[$rrd_fields['local_data_id']])) {
					$unused_data_source_names = $unused_data_source_names_by_id[$rrd_fields['local_data_id']];
				} else {
					$unused_data_source_names = array_rekey(
						db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dtr.data_source_name
							FROM data_template_rrd AS dtr
							LEFT JOIN graph_templates_item AS gti
							ON dtr.id = gti.task_item_id
							WHERE dtr.local_data_id = ?
							AND gti.task_item_id IS NULL',
							array($rrd_fields['local_data_id'])),
						'data_source_name', 'data_source_name'
					);
				}
			} else {
				$unused_data_source_names = array();
			}

			foreach ($rrd_fields['times'] as $update_time => $field_array) {
				if (empty($update_time)) {
					/* default the rrdupdate time to now */
					$rrd_update_values = 'N:';
				} elseif (is_numeric($update_time)) {
					$rrd_update_values = $update_time . ':';
				} else {
					cacti_log("ERROR: Invalid RRD update time for local_data_id: {$rrd_fields['local_data_id']}.", false, 'POLLER');

					continue;
				}

				$rrd_update_template = '';

				foreach ($field_array as $field_name => $value) {
					if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field_name])) {
						continue;
					}

					if ($rrd_update_template != '') {
						$rrd_update_template .= ':';
						$rrd_update_values   .= ':';
					}

					if (!cacti_rrdtool_valid_ds_name($field_name)) {
						cacti_log("ERROR: Invalid RRD update data source name for local_data_id: {$rrd_fields['local_data_id']}.", false, 'POLLER');

						continue 2;
					}

					$rrd_update_template .= $field_name;

					/* Sanitize control characters that poison the rrdtool IPC pipe */
					if (is_string($value)) {
						$value = trim($value);
					}

					/* Enforce strict fail-closed NaN propagation */
					if ($value === null || $value === '' || !is_numeric($value)) {
						$rrd_update_values .= 'U';
					} else {
						/* Force standard decimal separator to bypass LC_NUMERIC locale
						   bugs without truncating 64-bit counter precision */
						$rrd_update_values .= str_replace(',', '.', (string)$value);
					}
				}

				if (($supports_skip_past_updates ??= cacti_version_compare(get_rrdtool_version(), '1.5', '>='))) {
					$update_options = '--skip-past-updates';
				} else {
					$update_options = '';
				}

				if (isset($rrd_fields['template']) && $rrd_update_template == '') {
					$rrd_update_template = $rrd_fields['template'];
				}

				if (!cacti_rrdtool_valid_ds_template($rrd_update_template) || cacti_has_control_chars($rrd_update_values)) {
					cacti_log("ERROR: Invalid RRD update template or value set for local_data_id: {$rrd_fields['local_data_id']}.", false, 'POLLER');

					continue;
				}

				$result = rrdtool_execute("update $rrd_path $update_options --template $rrd_update_template $rrd_update_values", true, RRDTOOL_OUTPUT_RETURN_STDERR, $rrdtool_pipe, 'POLLER');
				if ($write_only_pipe) {
					$accepted = $result === null;
				} else {
					$accepted = rrdtool_response_ok($result);

					if (!$accepted && rrdtool_add_missing_ds($rrd_fields['local_data_id'], $rrd_path, $rrd_update_template, $result, 'POLLER')) {
						$result   = rrdtool_execute("update $rrd_path $update_options --template $rrd_update_template $rrd_update_values", true, RRDTOOL_OUTPUT_RETURN_STDERR, $rrdtool_pipe, 'POLLER');
						$accepted = rrdtool_response_ok($result);
					}
				}

				if (!$accepted) {
					cacti_log('ERROR: RRDtool did not acknowledge the update for local_data_id: ' . $rrd_fields['local_data_id'], false, 'POLLER');

					// Do not advance this RRD past a sample that must be retried.
					break;
				}

				$updated[$rrd_fields['local_data_id']][$update_time] = true;
				$rrds_processed++;
			}
		}
	}

	return $rrds_processed;
}

/**
 * Return whether an RRDtool command response acknowledges success: an 'OK' line and no error.
 * Used as part of Cacti's lib functionality.
 *
 * @param mixed $result The response returned by rrdtool_execute() with RRDTOOL_OUTPUT_RETURN_STDERR.
 *
 * @return bool True when RRDtool acknowledged the command.
 */
function rrdtool_response_ok($result) {
	return is_string($result) &&
		preg_match('/(?:^|\n)OK(?: |\r?\n|$)/', $result) === 1 &&
		!preg_match('/(?:^|\b)(?:ERROR|Error)(?::|\b)/', trim($result));
}

/**
 * Return whether an RRDtool update error means the update template names a Data Source the
 * RRDfile does not contain: either "unknown DS name" or, when the template names more Data
 * Sources than the RRDfile holds, "tmplt contains more DS definitions than RRD". Used as part of
 * Cacti's lib functionality.
 *
 * @param mixed $error The RRDtool update response.
 *
 * @return bool True for a missing Data Source error.
 */
function rrdtool_is_missing_ds_error($error) {
	return is_string($error) && preg_match('/unknown DS name|tmplt contains more DS definitions than RRD/i', $error) === 1;
}

/**
 * Return the Data Source names an RRDfile contains, read with 'rrdtool info'. The info output of
 * a large RRDfile can exceed what a shared update pipe accepts, so it is read through a separate
 * RRDtool invocation. Used as part of Cacti's lib functionality.
 *
 * @param string $rrd_path The RRDfile path.
 * @param string $logopt Optional. The log category.
 *
 * @return array The Data Source names, empty when the RRDfile could not be read.
 */
function rrdtool_file_ds_names($rrd_path, $logopt = 'POLLER') {
	$info = rrdtool_execute("info $rrd_path", false, RRDTOOL_OUTPUT_STDOUT, false, $logopt);

	if (!is_string($info) || !preg_match_all('/^ds\[([^\]]+)\]\.type\s*=/m', $info, $matches)) {
		return array();
	}

	return array_values(array_unique($matches[1]));
}

/**
 * Build the 'rrdtool tune' DS specification for a Data Source that Cacti defines for a local Data
 * Source, resolving the maximum the same way rrdtool_function_create() does: a query maximum is
 * substituted and not adjusted, and any other maximum at or below the minimum is corrected. The
 * heartbeat and bounds must match RRDtool's grammar, and a COMPUTE Data Source, which needs its
 * formula, is not added. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The local Data Source id.
 * @param string $ds_name The Data Source name.
 *
 * @return string|false The 'DS:name:type:heartbeat:min:max' specification, or false when Cacti
 *   does not define a Data Source that can be added for the local Data Source.
 */
function rrdtool_missing_ds_spec($local_data_id, $ds_name) {
	global $data_source_types;

	$ds = db_fetch_row_prepared('SELECT data_source_type_id, rrd_heartbeat, rrd_minimum, rrd_maximum
		FROM data_template_rrd
		WHERE local_data_id = ?
		AND data_source_name = ?
		LIMIT 1',
		array($local_data_id, $ds_name));

	if (!cacti_sizeof($ds) || !isset($data_source_types[$ds['data_source_type_id']]) || $ds['data_source_type_id'] == 5) {
		return false;
	}

	$heartbeat = trim((string) $ds['rrd_heartbeat']);
	$minimum   = trim((string) $ds['rrd_minimum']);
	$maximum   = trim((string) $ds['rrd_maximum']);

	if (strpos($maximum, '|query_') !== false) {
		$data_local = db_fetch_row_prepared('SELECT host_id, snmp_query_id, snmp_index
			FROM data_local
			WHERE id = ?',
			array($local_data_id));

		if ($maximum == '|query_ifSpeed|' || $maximum == '|query_ifHighSpeed|') {
			$maximum = rrdtool_function_interface_speed($data_local);
		} elseif (cacti_sizeof($data_local)) {
			$maximum = substitute_snmp_query_data($maximum, $data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index']);
		}

		$maximum = trim((string) $maximum);
	} elseif (is_numeric($minimum) && is_numeric($maximum) && (float) $maximum <= (float) $minimum) {
		/* max > min is required, as in rrdtool_function_create() */
		if ($ds['data_source_type_id'] == 1 || $ds['data_source_type_id'] == 4) {
			$maximum = 'U';
		} else {
			$maximum = (float) $minimum + 1;
		}
	}

	$spec  = rrdtool_tune_ds_add_spec($ds_name, $data_source_types[$ds['data_source_type_id']], $heartbeat, $minimum, $maximum);
	$parts = explode(':', $spec);

	if (!ctype_digit($heartbeat) || !cacti_rrdtool_valid_bound($parts[4]) || !cacti_rrdtool_valid_bound($parts[5])) {
		return false;
	}

	return $spec;
}

/**
 * Restore the owner, group and mode an RRDfile had before 'rrdtool tune' replaced it with a new
 * file, which RRDtool creates as the poller's user and primary group. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $rrd_path The RRDfile path.
 * @param array $before The stat() of the RRDfile before it was tuned.
 * @param string $logopt Optional. The log category.
 *
 * @return bool True when the owner, group and mode match what the RRDfile had before.
 */
function rrdtool_restore_file_ownership($rrd_path, $before, $logopt = 'POLLER') {
	clearstatcache(true, $rrd_path);

	// the RRDfile was replaced, so check again that it is a single-link regular file before changing it
	$stat = is_link($rrd_path) ? false : @lstat($rrd_path);

	if ($stat === false || !is_file($rrd_path) || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
		cacti_log("WARNING: Data Sources were added to RRDfile '$rrd_path', but it is no longer a regular file, so its owner, group and mode were not restored.", false, $logopt);

		return false;
	}

	$success = true;

	// only root can give the RRDfile back to another owner, so a failed chown() is reported
	if (fileowner($rrd_path) !== $before['uid']) {
		$success = @lchown($rrd_path, $before['uid']); // NOSONAR restores the RRDfile's own previous owner, without following a symbolic link
	}

	if (filegroup($rrd_path) !== $before['gid']) {
		$success = @lchgrp($rrd_path, $before['gid']) && $success; // NOSONAR restores the RRDfile's own previous group, without following a symbolic link
	}

	if ((fileperms($rrd_path) & 0777) !== ($before['mode'] & 0777)) {
		// PHP has no lchmod(), and chmod() follows a symbolic link, so check the path once more
		clearstatcache(true, $rrd_path);

		if (is_link($rrd_path)) {
			cacti_log("WARNING: Data Sources were added to RRDfile '$rrd_path', but it is no longer a regular file, so its owner, group and mode were not restored.", false, $logopt);

			return false;
		}

		$success = chmod($rrd_path, $before['mode'] & 0777) && $success; // NOSONAR restores the RRDfile's own previous permission bits
	}

	if (!$success) {
		cacti_log("WARNING: Data Sources were added to RRDfile '$rrd_path', but its previous owner, group or mode could not be restored.", false, $logopt);
	}

	return $success;
}

/**
 * When the 'Add Missing Data Sources' setting is enabled and an RRDtool update failed because the
 * update template names Data Sources the RRDfile does not contain, add each of those Data Sources
 * that Cacti defines to the RRDfile with 'rrdtool tune', so the caller can retry the update. The
 * RRDfile is read and tuned through separate RRDtool invocations rather than the caller's update
 * pipe, and a Data Source counts as added only once the RRDfile reports it. Each RRDfile and Data
 * Source is attempted once per process, and every Data Source added is logged as a WARNING. Used
 * as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The local Data Source id that owns the RRDfile.
 * @param string $rrd_path The RRDfile path.
 * @param string $template The update template, the Data Source names separated by ':'.
 * @param mixed $error The failed RRDtool update response.
 * @param string $logopt Optional. The log category.
 *
 * @return bool True when at least one Data Source was added and the update should be retried.
 */
function rrdtool_add_missing_ds($local_data_id, $rrd_path, $template, $error, $logopt = 'POLLER') {
	static $attempted = array();

	if ($template == '' || !rrdtool_is_missing_ds_error($error) || read_config_option('rrd_add_missing_ds') != 'on') {
		return false;
	}

	/* each RRDfile and Data Source is checked once per process, before the RRDfile is read */
	$candidates = array();

	foreach (array_unique(explode(':', $template)) as $ds_name) {
		$ds_name = (string) $ds_name;

		if (cacti_rrdtool_valid_ds_name($ds_name) && !isset($attempted[$rrd_path . '|' . $ds_name])) {
			$attempted[$rrd_path . '|' . $ds_name] = true;
			$candidates[] = $ds_name;
		}
	}

	if (!cacti_sizeof($candidates)) {
		return false;
	}

	$file_ds = rrdtool_file_ds_names($rrd_path, $logopt);

	if (!cacti_sizeof($file_ds)) {
		return false;
	}

	$missing = array_values(array_diff($candidates, $file_ds));

	if (!cacti_sizeof($missing)) {
		return false;
	}

	if (cacti_version_compare(get_rrdtool_version(), '1.5', '<')) {
		cacti_log("WARNING: Unable to add missing Data Source(s) '" . implode("', '", $missing) . "' to RRDfile '$rrd_path' for Local Data ID $local_data_id.  Adding a Data Source requires RRDtool 1.5 or later.", false, $logopt);

		return false;
	}

	$local = read_config_option('storage_location') <= 0;

	/* 'rrdtool tune' would replace a symbolic link with a regular file and leave its target unchanged */
	if ($local && is_link($rrd_path)) {
		cacti_log("WARNING: Unable to add missing Data Source(s) '" . implode("', '", $missing) . "' to RRDfile '$rrd_path' for Local Data ID $local_data_id.  The RRDfile is a symbolic link.", false, $logopt);

		return false;
	}

	$tuned  = array();
	$before = $local ? @stat($rrd_path) : false;

	foreach ($missing as $ds_name) {
		$spec = rrdtool_missing_ds_spec($local_data_id, $ds_name);

		if ($spec === false) {
			cacti_log("WARNING: Unable to add missing Data Source '$ds_name' to RRDfile '$rrd_path' for Local Data ID $local_data_id.  Cacti does not define that Data Source, or it cannot be added.", false, $logopt);

			continue;
		}

		$tuned[$ds_name] = array('spec' => $spec, 'output' => rrdtool_execute("tune $rrd_path $spec", false, RRDTOOL_OUTPUT_RETURN_STDERR, false, $logopt));
	}

	if (!cacti_sizeof($tuned)) {
		return false;
	}

	$file_ds = rrdtool_file_ds_names($rrd_path, $logopt);
	$added   = false;

	foreach ($tuned as $ds_name => $tune) {
		if (!in_array((string) $ds_name, $file_ds, true)) {
			cacti_log("ERROR: Unable to add missing Data Source '$ds_name' to RRDfile '$rrd_path' for Local Data ID $local_data_id: " . trim((string) $tune['output']), false, $logopt);

			continue;
		}

		cacti_log("WARNING: Data Source '$ds_name' was missing from RRDfile '$rrd_path' for Local Data ID $local_data_id and was automatically added ({$tune['spec']})", false, $logopt);

		$added = true;
	}

	if ($added && is_array($before)) {
		rrdtool_restore_file_ownership($rrd_path, $before, $logopt);
	}

	return $added;
}

/**
 * Handles the rrdtool function tune. Used as part of Cacti's lib functionality.
 *
 * @param array $rrd_tune_array The RRD tune array.
 *
 * @return void No value is returned.
 */
function rrdtool_function_tune($rrd_tune_array) {
	global $config, $data_source_types;

	include($config['include_path'] . '/global_arrays.php');

	$data_source_name = get_data_source_item_name($rrd_tune_array['data_source_id']);
	$data_source_type = $data_source_types[$rrd_tune_array['data-source-type']] ?? '';
	$data_source_path = get_data_source_path($rrd_tune_array['data_source_id'], true);

	$rrd_tune = '';
	if ($rrd_tune_array['heartbeat'] != '') {
		$rrd_tune .= ' --heartbeat ' . cacti_escapeshellarg($data_source_name . ':' . $rrd_tune_array['heartbeat']);
	}

	if ($rrd_tune_array['minimum'] != '') {
		$rrd_tune .= ' --minimum ' . cacti_escapeshellarg($data_source_name . ':' . $rrd_tune_array['minimum']);
	}

	if ($rrd_tune_array['maximum'] != '') {
		$rrd_tune .= ' --maximum ' . cacti_escapeshellarg($data_source_name . ':' . $rrd_tune_array['maximum']);
	}

	if ($data_source_type != '') {
		$rrd_tune .= ' --data-source-type ' . cacti_escapeshellarg($data_source_name . ':' . $data_source_type);
	}

	if ($rrd_tune_array['data-source-rename'] != '') {
		$rrd_tune .= ' --data-source-rename ' . cacti_escapeshellarg($data_source_name . ':' . $rrd_tune_array['data-source-rename']);
	}

	if ($rrd_tune != '') {
		if (file_exists($data_source_path) == true) {
			if (is_file(read_config_option('path_rrdtool')) && is_executable(read_config_option('path_rrdtool'))) {
				$rrdtool_cmd = cacti_escapeshellcmd(read_config_option('path_rrdtool')) . ' tune ' . cacti_escapeshellarg($data_source_path) . $rrd_tune;
				$fp = popen($rrdtool_cmd, 'r');

				if (is_resource($fp)) {
					pclose($fp);
				}

				cacti_log('CACTI2RRD: ' . $rrdtool_cmd, false, 'WEBLOG', POLLER_VERBOSITY_DEBUG);
			} else {
				cacti_log("ERROR: RRDtool executable not found, not executable or error in path '" . read_config_option('path_rrdtool') . "'.  No output written to RRDfile.");
			}
		}
	}
}

/**
 * Convert RRDtool fetch output into Cacti's timestamp-indexed representation. * RRDtool emits one
 * bucket after the requested end; keep consumers on (start, end]. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $output Raw RRDtool fetch output.
 * @param int $normalized_end_time Absolute requested end timestamp.
 * @param bool $show_unknown Preserve unknown values as 'U'.
 *
 * @return array Parsed data source names, timestamps, effective step, and values.
 */
function rrdtool_parse_fetch_output($output, $normalized_end_time, $show_unknown = false) {
	$fetch_array        = array();
	$lines              = explode("\n", $output);
	$first              = true;
	$previous_timestamp = null;
	$last_timestamp     = null;
	$effective_step     = 0;

	foreach ($lines as $line) {
		$line = trim($line);

		if ($first) {
			if ($line == '') {
				continue;
			}

			$names = preg_split('/\s+/', $line);

			if ($names === false) {
				return array();
			}

			$fetch_array['data_source_names'] = $names;
			$first = false;

			continue;
		}

		if ($line == '' || strpos($line, ':') === false) {
			continue;
		}

		[$raw_timestamp, $raw_data] = explode(':', $line, 2);

		if (!is_numeric(trim($raw_timestamp))) {
			continue;
		}

		$timestamp = (int) trim($raw_timestamp);

		if ($timestamp > $normalized_end_time) {
			continue;
		}

		if ($previous_timestamp !== null) {
			$observed_step = $timestamp - $previous_timestamp;

			if ($observed_step > 0 && ($effective_step == 0 || $observed_step < $effective_step)) {
				$effective_step = $observed_step;
			}
		}

		$previous_timestamp = $timestamp;
		$last_timestamp     = $timestamp;
		$data               = preg_split('/\s+/', trim($raw_data));

		if ($data === false) {
			continue;
		}

		if (!isset($fetch_array['timestamp']['start_time'])) {
			$fetch_array['timestamp']['start_time'] = $timestamp;
		}

		foreach ($data as $index => $number) {
			if (strtolower($number) == 'nan' || strtolower($number) == '-nan') {
				if ($show_unknown) {
					$fetch_array['values'][$index][$timestamp] = 'U';
				}
			} elseif (is_numeric($number)) {
				$fetch_array['values'][$index][$timestamp] = $number;
			} elseif ($show_unknown) {
				$fetch_array['values'][$index][$timestamp] = 'U';
			}
		}
	}

	if ($last_timestamp !== null) {
		$fetch_array['timestamp']['end_time'] = $last_timestamp;
		$fetch_array['timestamp']['step']     = $effective_step;
	}

	return $fetch_array;
}

/**
 * Given a data source, return all of its data in an array. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_data_id The data source to fetch data for.
 * @param int $start_time The start time to use for the data calculation. this value can either be
 *   absolute (unix timestamp) or relative (to now).
 * @param int $end_time The end time to use for the data calculation. this value can either be
 *   absolute (unix timestamp) or relative (to now).
 * @param int $resolution The accuracy of the data measured in seconds.
 * @param bool $show_unknown Show unknown 'NAN' values in the output as 'U'.
 * @param string $rrdtool_file Don't force Cacti to calculate the file.
 * @param string $cf Specify the consolidation function to use.
 * @param mixed $rrdtool_pipe A pipe to an rrdtool command.
 *
 * @return array (array) an array containing all data in this data source broken down by each data
 *   source item. the maximum of all data source items is included in an item called
 *   'nth_percentile_maximum'. The array will look as follows: $fetch_array['data_source_names'][0]
 *   = 'ds1' $fetch_array['data_source_names'][1] = 'ds2' $fetch_array['data_source_names'][2] =
 *   'nth_percentile_maximum' $fetch_array['start_time'] = $timestamp; $fetch_array['end_time'] =
 *   $timestamp; $fetch_array['values'][$dsindex1][...] = $value;
 *   $fetch_array['values'][$dsindex2][...] = $value; $fetch_array['values'][$nth_index][...] =
 *   $value; Again, the 'nth_percentile_maximum' will have the maximum value amongst all the data
 *   sources for each set of data. So, if you have traffic_in and traffic_out, each member element
 *   in the array will have the maximum of traffic_in and traffic_out in it.
 */
function rrdtool_function_fetch($local_data_id, $start_time, $end_time, $resolution = 0, $show_unknown = false, $rrdtool_file = null, $cf = 'AVERAGE', $rrdtool_pipe = false) {
	global $config;

	include_once($config['library_path'] . '/boost.php');

	/* validate local data id */
	if (empty($local_data_id) && is_null($rrdtool_file)) {
		return array();
	}

	$time = time();

	/* initialize fetch array */
	$fetch_array = array();

	/* check if we have been passed a file instead of local data source to look up */
	if (is_null($rrdtool_file)) {
		$data_source_path = get_data_source_path($local_data_id, true);
	} else {
		$data_source_path = $rrdtool_file;
	}

	if (!cacti_rrdtool_valid_path($data_source_path) || !in_array($cf, ['AVERAGE', 'MIN', 'MAX', 'LAST'], true) || !is_numeric($start_time) || !is_numeric($end_time)) {
		return [];
	}

	$normalized_start_time = $start_time < 0 ? $time + $start_time : $start_time;
	$normalized_end_time   = $end_time < 0 ? $time + $end_time : $end_time;

	// Find the correct resolution
	if ($resolution == 0) {
		$resolution = rrdtool_function_get_resstep($local_data_id, $normalized_start_time, $normalized_end_time, 'res');
	}

	/* update the rrdfile if performing a fetch */
	boost_fetch_cache_check($local_data_id, $rrdtool_pipe);

	/* build and run the rrdtool fetch command with all of our data */
	$cmd_line = 'fetch ' . cacti_escapeshellarg($data_source_path) . " $cf -s $normalized_start_time -e $normalized_end_time";
	if ($resolution > 0) {
		$cmd_line .= " -r $resolution";
	}

	$output = rrdtool_execute($cmd_line, false, RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe);

	if (!is_string($output)) {
		return $fetch_array;
	}

	return rrdtool_parse_fetch_output($output, $normalized_end_time, $show_unknown);
}

/**
 * Tells if a Unit Grid Value is one that RRDtool accepts for --y-grid: 'none', or a grid step
 * above zero and a label factor of at least one, as in '10:2'. RRDtool refuses to draw the
 * graph for any other value, such as the '0' of some shipped templates.
 *
 * @param string $value The Unit Grid Value of the graph.
 *
 * @return bool True if RRDtool accepts the value.
 */
function rrdtool_y_grid_is_valid($value) {
	$value = trim((string) $value);

	if ($value === 'none') {
		return true;
	}

	$parts = explode(':', $value);

	return cacti_sizeof($parts) == 2 && is_numeric($parts[0]) && $parts[0] > 0 && ctype_digit($parts[1]) && $parts[1] > 0;
}

/**
 * Handles the RRD function process graph options. Used as part of Cacti's lib functionality.
 *
 * @param int $graph_start The graph start.
 * @param int $graph_end The graph end.
 * @param mixed &$graph The graph.
 * @param mixed &$graph_data_array The graph data array.
 *
 * @return string The resulting string.
 */
function rrd_function_process_graph_options($graph_start, $graph_end, &$graph, &$graph_data_array) {
	global $config, $image_types;

	include($config['include_path'] . '/global_arrays.php');

	/* define some variables */
	$scale                     = '';
	$rigid                     = '';
	$unit_value                = '';
	$version                   = get_rrdtool_version();
	$supports_graph_formatters = null;
	$unit_exponent_value       = '';

	if ($graph['auto_scale'] == 'on') {
		switch ($graph['auto_scale_opts']) {
			case '1': // autoscale ignores lower, upper limit
				$scale = '--alt-autoscale' . RRD_NL;
				break;
			case '2': // autoscale-max, accepts a given lower limit
				$scale = '--alt-autoscale-max' . RRD_NL;
				if (is_numeric($graph['lower_limit'])) {
					$scale .= '--lower-limit=' . cacti_escapeshellarg($graph['lower_limit']) . RRD_NL;
				}
				break;
			case '3': // autoscale-min, accepts a given upper limit
				$scale = '--alt-autoscale-min' . RRD_NL;
				if ( is_numeric($graph['upper_limit'])) {
					$scale .= '--upper-limit=' . cacti_escapeshellarg($graph['upper_limit']) . RRD_NL;
				}
				break;
			case '4': // auto_scale with limits
				$scale = '--alt-autoscale' . RRD_NL;
				if ( is_numeric($graph['upper_limit'])) {
					$scale .= '--upper-limit=' . cacti_escapeshellarg($graph['upper_limit']) . RRD_NL;
				}
				if ( is_numeric($graph['lower_limit'])) {
					$scale .= '--lower-limit=' . cacti_escapeshellarg($graph['lower_limit']) . RRD_NL;
				}
				break;
		}
	} else {
		if ($graph['upper_limit'] != '') {
			$scale =  '--upper-limit=' . cacti_escapeshellarg($graph['upper_limit']) . RRD_NL;
		}
		if ($graph['lower_limit'] != '') {
			$scale .= '--lower-limit=' . cacti_escapeshellarg($graph['lower_limit']) . RRD_NL;
		}
	}

	if ($graph['auto_scale_log'] == 'on') {
		$scale .= '--logarithmic' . RRD_NL;
	}

	/* --units=si only defined for logarithmic y-axis scaling, even if it doesn't hurt on linear graphs */
	if ($graph['scale_log_units'] == 'on' && $graph['auto_scale_log'] == 'on') {
		$scale .= '--units=si' . RRD_NL;
	}

	if ($graph['auto_scale_rigid'] == 'on') {
		$rigid = '--rigid' . RRD_NL;
	}

	if (rrdtool_y_grid_is_valid($graph['unit_value'])) {
		$unit_value = '--y-grid=' . cacti_escapeshellarg(trim($graph['unit_value'])) . RRD_NL;
	}

	if (preg_match('/^-?[0-9]+$/', $graph['unit_exponent_value'])) {
		$unit_exponent_value = '--units-exponent=' . cacti_escapeshellarg($graph['unit_exponent_value']) . RRD_NL;
	}

	/*
	 * optionally you can specify and array that overrides some of the db's values, lets set
	 * that all up here
	 */

	/* override: graph height (in pixels) */
	if (isset($graph_data_array['graph_height'])) {
		$graph_height = $graph_data_array['graph_height'];
	} else {
		$graph_height = $graph['height'];
	}

	/* override: graph width (in pixels) */
	if (isset($graph_data_array['graph_width'])) {
		$graph_width = $graph_data_array['graph_width'];
	} else {
		$graph_width = $graph['width'];
	}

	/* override: skip drawing the legend? */
	if (isset($graph_data_array['graph_nolegend'])) {
		$graph_legend = '--no-legend' . RRD_NL;
	} else {
		$graph_legend = '';
	}

	/* export options */
	if (isset($graph_data_array['export'])) {
		$graph_opts = $graph_data_array['export_filename'] . RRD_NL;
	} else {
		if (empty($graph_data_array['output_filename'])) {
				$graph_opts = '-' . RRD_NL;
		} else {
			$graph_opts = $graph_data_array['output_filename'] . RRD_NL;
		}
	}

	if (isset($graph_data_array['image_format']) && $graph_data_array['image_format'] == 'png') {
		$graph['image_format_id'] = 1;
	} elseif (isset($graph_data_array['image_format']) && $graph_data_array['image_format'] == 'svg+xml') {
		$graph['image_format_id'] = 3;
	}

	/* basic graph options */
	$graph_opts .=
		'--imgformat=' . $image_types[$graph['image_format_id']] . RRD_NL .
		'--start=' . cacti_escapeshellarg($graph_start) . RRD_NL .
		'--end=' . cacti_escapeshellarg($graph_end) . RRD_NL;

	$graph_opts .= '--pango-markup ' . RRD_NL;

	if (read_config_option('rrdtool_watermark') == 'on') {
		$graph_opts .= '--disable-rrdtool-tag ' . RRD_NL;
	}

	foreach($graph as $key => $value) {
		switch($key) {
		case 'title_cache':
			if (!empty($value)) {
				$graph_opts .= '--title=' . cacti_escapeshellarg(rrd_substitute_host_query_data(html_escape($value), $graph, array())) . RRD_NL;
			}

			break;
		case 'alt_y_grid':
			if ($value == CHECKED)  {
				$graph_opts .= '--alt-y-grid' . RRD_NL;
			}

			break;
		case 'unit_value':
			if (rrdtool_y_grid_is_valid($value)) {
				$graph_opts .= '--y-grid=' . cacti_escapeshellarg(trim($value)) . RRD_NL;
			}

			break;
		case 'unit_exponent_value':
			if (preg_match('/^-?[0-9]+$/', $value)) {
				$graph_opts .= '--units-exponent=' . $value . RRD_NL;
			}

			break;
		case 'height':
			if (isset($graph_data_array['graph_height']) && preg_match('/^[0-9]+$/', $graph_data_array['graph_height'])) {
				$graph_opts .= '--height=' . $graph_data_array['graph_height'] . RRD_NL;
			} else {
				$graph_opts .= '--height=' . $value . RRD_NL;
			}

			break;
		case 'width':
			if (isset($graph_data_array['graph_width']) && preg_match('/^[0-9]+$/', $graph_data_array['graph_width'])) {
				$graph_opts .= '--width=' . $graph_data_array['graph_width'] . RRD_NL;
			} else {
				$graph_opts .= '--width=' . $value . RRD_NL;
			}

			break;
		case 'graph_nolegend':
			if (isset($graph_data_array['graph_nolegend'])) {
				$graph_opts .= '--no-legend' . RRD_NL;
			} else {
				$graph_opts .= '';
			}

			break;
		case 'base_value':
			if ($value == 1000 || $value == 1024) {
			$graph_opts .= '--base=' . $value . RRD_NL;
			}

			break;
		case 'vertical_label':
			if (!empty($value)) {
				$graph_opts .= '--vertical-label=' . cacti_escapeshellarg(rrd_substitute_host_query_data(html_escape($value), $graph, array())) . RRD_NL;
			}

			break;
		case 'slope_mode':
			if ($value == CHECKED) {
				$graph_opts .= '--slope-mode' . RRD_NL;
			}

			break;
		case 'right_axis':
			if (!empty($value)) {
				$graph_opts .= '--right-axis ' . cacti_escapeshellarg($value) . RRD_NL;
			}

			break;
		case 'right_axis_label':
			if (!empty($value)) {
				$graph_opts .= '--right-axis-label=' . cacti_escapeshellarg(rrd_substitute_host_query_data($value, $graph, array())) . RRD_NL;
			}

			break;
		case 'right_axis_format':
			if (!empty($value)) {
				$format = db_fetch_cell_prepared('SELECT gprint_text from graph_templates_gprint WHERE id = ?', [$value]);
				$graph_opts .= '--right-axis-format ' . cacti_escapeshellarg(trim(str_replace('%s', '', $format))) . RRD_NL;
			}

			break;
		case 'no_gridfit':
			if ($value == CHECKED) {
				$graph_opts .= '--no-gridfit' . RRD_NL;
			}

			break;
		case 'unit_length':
			if (!empty($value)) {
				$graph_opts .= '--units-length ' . cacti_escapeshellarg($value) . RRD_NL;
			}

			break;
		case 'tab_width':
			if (!empty($value)) {
				$graph_opts .= '--tabwidth ' . cacti_escapeshellarg($value) . RRD_NL;
			}

			break;
		case 'dynamic_labels':
			if ($value == CHECKED) {
				$graph_opts .= '--dynamic-labels' . RRD_NL;
			}

			break;
		case 'force_rules_legend':
			if ($value == CHECKED) {
				$graph_opts .= '--force-rules-legend' . RRD_NL;
			}

			break;
		case 'legend_position':
			if (($supports_graph_formatters ??= cacti_version_compare($version, '1.4', '>='))) {
				if (!empty($value)) {
					$graph_opts .= '--legend-position ' . cacti_escapeshellarg($value) . RRD_NL;
				}
			}

			break;
		case 'legend_direction':
			if (($supports_graph_formatters ??= cacti_version_compare($version, '1.4', '>='))) {
				if (!empty($value)) {
					$graph_opts .= '--legend-direction ' . cacti_escapeshellarg($value) . RRD_NL;
				}
			}

			break;
		case 'left_axis_formatter':
			if (($supports_graph_formatters ??= cacti_version_compare($version, '1.4', '>='))) {
				if (!empty($value)) {
					$graph_opts .= '--left-axis-formatter ' . cacti_escapeshellarg($value) . RRD_NL;
				}
			}

			break;
		case 'right_axis_formatter':
			if (($supports_graph_formatters ??= cacti_version_compare($version, '1.4', '>='))) {
				if (!empty($value)) {
					$graph_opts .= '--right-axis-formatter ' . cacti_escapeshellarg($value) . RRD_NL;
				}
			}

			break;
		}
	}

	$graph_opts .= "$rigid" . trim("$scale$unit_value$unit_exponent_value$graph_legend", "\n\r " . RRD_NL) . RRD_NL;

	/* add a date to the graph legend */
	$graph_opts .= rrdtool_function_format_graph_date($graph_data_array);

	/* process theme and font styling options */
	$graph_opts .= rrdtool_function_theme_font_options($graph_data_array);

	/* NOTE: title, vertical-label and right-axis-label perform |query_*|
	 * substitution before cacti_escapeshellarg above, so a device-supplied
	 * value cannot break out of the quoted RRDtool argument. */

	/* if the user desires a watermark set it */
	$watermark = str_replace("'", '"', read_config_option('graph_watermark'));
	if ($watermark != '') {
		$graph_opts .= '--watermark=' . cacti_escapeshellarg($watermark) . RRD_NL;
	}

	return $graph_opts;
}

/**
 * Return the established graph failure response for an invalid CDEF. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $graph_data_array The graph data array.
 * @param mixed $cdef_id The CDEF ID.
 * @param mixed $graph_id The graph ID.
 * @param mixed $error_image The error image.
 *
 * @return bool True on success, false otherwise.
 */
function rrdtool_invalid_cdef_response($graph_data_array, $cdef_id, $graph_id, $error_image = null) {
	$message = __('ERROR: Invalid CDEF %d for graph %d.', $cdef_id, $graph_id);

	if (isset($graph_data_array['export_csv'])) {
		return false;
	}

	if (isset($graph_data_array['get_error']) || isset($graph_data_array['print_source'])) {
		return $message;
	}

	if ($error_image === null) {
		$error_image = 'rrdtool_create_error_image';
	}

	return call_user_func($error_image, $message);
}

/**
 * Record, for each member of an aggregate graph, the DEFs that member's own graph defines, in
 * the order its DEF names (a, b, c, ...) are assigned. A CDEF written for the member graph names
 * its DEFs by those letters, but an aggregate assigns letters across all of its members.
 *
 * @param int $local_graph_id The aggregate graph.
 * @param int $rra_seconds The step of the RRA being graphed.
 *
 * @return array 'owner' maps a data_template_rrd id to its possible member indexes, and 'members' lists
 *               each member's DEFs as [data_template_rrd id, CF] pairs. Empty when the graph
 *               is not an aggregate.
 */
function rrdtool_aggregate_def_map($local_graph_id, $rra_seconds) {
	/* one query for every member's items, rather than one query per member */
	$items = db_fetch_assoc_prepared('SELECT agi.local_graph_id AS member_graph_id,
		gti.graph_type_id, gti.consolidation_function_id,
		dtr.id AS data_template_rrd_id, dtr.local_data_id, dtr.data_source_name,
		dtr.local_data_template_rrd_id
		FROM aggregate_graphs AS ag
		INNER JOIN aggregate_graphs_items AS agi
		ON ag.id = agi.aggregate_graph_id
		INNER JOIN graph_templates_item AS gti
		ON gti.local_graph_id = agi.local_graph_id
		LEFT JOIN data_template_rrd AS dtr
		ON gti.task_item_id = dtr.id
		WHERE ag.local_graph_id = ?
		ORDER BY agi.sequence, agi.local_graph_id, gti.sequence',
		array($local_graph_id));

	if (!cacti_sizeof($items)) {
		return array();
	}

	$map    = array('owner' => array(), 'members' => array());
	$index  = -1;
	$member = null;

	/* the same rule rrdtool_function_graph() uses to assign DEF names */
	foreach ($items as $item) {
		if ($item['member_graph_id'] !== $member) {
			$member        = $item['member_graph_id'];
			$last_graph_cf = array();
			$seen          = array();

			$index++;

			$map['members'][$index] = array();
		}

		$graph_cf = rrdtool_graph_item_cf($item, $rra_seconds, $last_graph_cf);

		if (empty($item['local_data_id']) || isset($seen[$item['data_template_rrd_id']][$graph_cf])) {
			continue;
		}

		$seen[$item['data_template_rrd_id']][$graph_cf] = true;

		$map['members'][$index][] = array($item['data_template_rrd_id'], $graph_cf);

		$map['owner'][$item['data_template_rrd_id']][$index] = $index;
	}

	return $map;
}

/**
 * Point the DEF names in an aggregate graph item's CDEF at the right DEFs. In a member's item, a
 * name refers to that member's own DEF. In a totalling item, it refers to the sum of that DEF
 * across all members. A name that is not a DEF of the member graph, such as a CDEF name, is left
 * unchanged; a member DEF that the aggregate does not draw, or cannot attribute to one member,
 * becomes unknown rather than another member's DEF.
 *
 * @param string $cdef_string The CDEF expression before Cacti's special data sources are expanded.
 * @param mixed $dtr_id The data_template_rrd id of the graph item.
 * @param array $map The result of rrdtool_aggregate_def_map().
 * @param array $cf_ds_cache The aggregate graph's DEF index per data_template_rrd id and CF.
 * @param int $rra_seconds The step of the RRA being graphed.
 *
 * @return string The CDEF expression.
 */
function rrdtool_aggregate_cdef_defs($cdef_string, $dtr_id, $map, $cf_ds_cache, $rra_seconds) {
	$tokens = explode(',', $cdef_string);

	foreach ($tokens as $key => $token) {
		if (!preg_match('/^[a-j]+$/', $token)) {
			continue;
		}

		/* only a name generate_graph_def_name() can produce; a CDEF name such as cdefe
		   decodes to an index far beyond any member's DEFs and is left alone below */
		$index = (int) strtr($token, 'abcdefghij', '0123456789');

		if (generate_graph_def_name(strval($index)) !== $token) {
			continue;
		}

		$member_item = isset($map['owner'][$dtr_id]);
		$members     = $map['members'];

		if ($member_item) {
			$members = array();

			foreach ($map['owner'][$dtr_id] as $member_index) {
				$members[] = $map['members'][$member_index];
			}
		}

		$names = array();
		$known = false;

		foreach ($members as $defs) {
			if (!isset($defs[$index])) {
				continue;
			}

			$known = true;

			if (isset($cf_ds_cache[$defs[$index][0]][$defs[$index][1]])) {
				$names[] = generate_graph_def_name(strval($cf_ds_cache[$defs[$index][0]][$defs[$index][1]]));
			}
		}

		/* not a DEF of any member graph, such as a CDEF name */
		if (!$known) {
			continue;
		}

		// Never point a name at a different DEF. A shared data source does
		// not identify which member an item came from, so resolve it only
		// when every possible member agrees, and a member's DEF is missing
		// when the aggregate skips the item that draws it. Keep a DEF
		// reference so RRDtool also accepts an otherwise constant CDEF.
		if (!cacti_sizeof($names) || ($member_item && (cacti_sizeof($names) != cacti_sizeof($members) || cacti_sizeof(array_unique($names)) != 1))) {
			$tokens[$key] = 'CURRENT_DATA_SOURCE,POP,UNKN';

			continue;
		}

		if ($member_item || cacti_sizeof($names) == 1) {
			$tokens[$key] = $names[0];
		} else {
			/* sum like ALL_DATA_SOURCES_NODUPS: unknown values count as 0 */
			$sum = array();

			foreach ($names as $name) {
				$sum[] = 'TIME,' . (time() - $rra_seconds) . ",GT,$name,$name,UN,0,$name,IF,IF";
			}

			$tokens[$key] = implode(',', $sum) . str_repeat(',+', cacti_sizeof($names) - 1);
		}
	}

	return implode(',', $tokens);
}

/**
 * Return the consolidation function a graph item's DEF uses.
 *
 * @param array $graph_item The graph item, as selected by rrdtool_function_graph().
 * @param int $rra_seconds The step of the RRA being graphed.
 * @param array &$last_graph_cf The CF last used per data source, so a GPRINT follows its graph item.
 *
 * @return int The consolidation function id.
 */
function rrdtool_graph_item_cf($graph_item, $rra_seconds, &$last_graph_cf) {
	/* mimic the old behavior: LINE[123], AREA and STACK items use the CF specified in the graph item */
	switch ($graph_item['graph_type_id']) {
		case GRAPH_ITEM_TYPE_LINE1:
		case GRAPH_ITEM_TYPE_LINE2:
		case GRAPH_ITEM_TYPE_LINE3:
		case GRAPH_ITEM_TYPE_LINESTACK:
		case GRAPH_ITEM_TYPE_TIC:
		case GRAPH_ITEM_TYPE_AREA:
		case GRAPH_ITEM_TYPE_STACK:
			$graph_cf = generate_graph_best_cf($graph_item['local_data_id'], $graph_item['consolidation_function_id'], $rra_seconds);

			/* remember the last CF for this data source for use with GPRINT
			 * if e.g. an AREA/AVERAGE and a LINE/MAX is used
			 * we will have AVERAGE first and then MAX, depending on GPRINT sequence */
			$last_graph_cf[$graph_item['data_source_name'] ?? ''][$graph_item['local_data_template_rrd_id'] ?? ''] = $graph_cf;

			break;
		case GRAPH_ITEM_TYPE_GPRINT:
			/* ATTENTION!
			 * the 'CF' given on graph_item edit screen for GPRINT is indeed NOT a real 'CF',
			 * but an aggregation function
			 * see 'man rrdgraph_data' for the correct VDEF based notation
			 * so our task now is to 'guess' the very graph_item, this GPRINT is related to
			 * and to use that graph_item's CF */
			if (isset($last_graph_cf[$graph_item['data_source_name'] ?? ''][$graph_item['local_data_template_rrd_id'] ?? ''])) {
				$graph_cf = $last_graph_cf[$graph_item['data_source_name'] ?? ''][$graph_item['local_data_template_rrd_id'] ?? ''];
			} else {
				$graph_cf = generate_graph_best_cf($graph_item['local_data_id'], $graph_item['consolidation_function_id'], $rra_seconds);
			}

			break;
		case GRAPH_ITEM_TYPE_GPRINT_AVERAGE:
			$graph_cf = $graph_item['consolidation_function_id'];
			break;
		case GRAPH_ITEM_TYPE_GPRINT_LAST:
			$graph_cf = $graph_item['consolidation_function_id'];
			break;
		case GRAPH_ITEM_TYPE_GPRINT_MAX:
			$graph_cf = $graph_item['consolidation_function_id'];
			break;
		case GRAPH_ITEM_TYPE_GPRINT_MIN:
			$graph_cf = $graph_item['consolidation_function_id'];
			break;
		default:
			/* all other types are based on the best matching CF */
			$graph_cf = generate_graph_best_cf($graph_item['local_data_id'], $graph_item['consolidation_function_id'], $rra_seconds);

			break;
	}

	return $graph_cf;
}

/**
 * Handles the rrdtool function graph. Used as part of Cacti's lib functionality.
 *
 * @param int $local_graph_id The local graph ID.
 * @param mixed $rra_id The RRA ID.
 * @param array $graph_data_array The graph data array.
 * @param mixed $rrdtool_pipe The rrdtool pipe.
 * @param mixed &$xport_meta The xport meta.
 * @param int $user The user.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function rrdtool_function_graph($local_graph_id, $rra_id, $graph_data_array, $rrdtool_pipe = false, &$xport_meta = array(), $user = 0) {
	global $config, $consolidation_functions, $graph_item_types, $encryption;

	include_once($config['library_path'] . '/cdef.php');
	include_once($config['library_path'] . '/vdef.php');
	include_once($config['library_path'] . '/graph_variables.php');
	include_once($config['library_path'] . '/boost.php');
	include_once($config['library_path'] . '/xml.php');
	include($config['include_path'] . '/global_arrays.php');

	/* prevent command injection
	 * This function prepares an rrdtool graph statement to be executed by the web server.
	 * We have to take care, that the attacker does not insert shell code.
	 * As some rrdtool parameters accept "Cacti variables", we have to perform the
	 * variable substitution prior to vulnerability checks.
	 * We will enclose all parameters in quotes and substitute quotation marks within
	 * those parameters.
	 */

	/* before we do anything; make sure the user has permission to view this graph,
	if not then get out */
	if ($user > 0) {
		if (!is_graph_allowed($local_graph_id, $user)) {
			return 'GRAPH ACCESS DENIED';
		}
	}

	if (getenv('LANG') == '') {
		putenv('LANG=' . str_replace('-', '_', CACTI_LOCALE) . '.UTF-8');
	}

	/* check the purge the boost poller output cache, and check for a live image file if caching is enabled */
	$graph_data = boost_graph_cache_check($local_graph_id, $rra_id, $rrdtool_pipe, $graph_data_array, false);
	if ($graph_data !== false) {
		return $graph_data;
	}

	if (empty($graph_data_array['graph_start'])) {
		$graph_data_array['graph_start'] = -86400;
	}

	if (empty($graph_data_array['graph_end'])) {
		/* Standalone graph requests may retain a last-poll value cached in the web session. */
		$main_last_run = read_config_option('poller_lastrun_1', true);
		$now_time      = time();
		$default_delta = (int) read_config_option('poller_interval') * -1;

		if (!empty($main_last_run)) {
			$delta_time = $main_last_run - $now_time;

			/* DST time change detected */
			if ($delta_time > 0) {
				$delta_time = $default_delta;
			}
		} else {
			$delta_time = $default_delta;
		}

		if ($delta_time <= $graph_data_array['graph_start']) {
			$delta_time = $now_time;
		}

		$graph_data_array['graph_end'] = $delta_time;
	}

	$local_data_ids = array_rekey(
		db_fetch_assoc_prepared('SELECT dtr.local_data_id
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr
			ON gti.task_item_id = dtr.id
			WHERE dtr.local_data_id > 0
			AND gti.local_graph_id = ?',
			array($local_graph_id)),
		'local_data_id', 'local_data_id'
	);

	$ds_step = rrdtool_function_get_resstep($local_data_ids, $graph_data_array['graph_start'], $graph_data_array['graph_end'], 'step');

	/* if no rra was specified, we need to figure out which one RRDtool will choose using
	 * "best-fit" resolution fit algorithm */
	if (empty($rra_id)) {
		if (empty($graph_data_array['graph_start']) || empty($graph_data_array['graph_end'])) {
			$rra['rows']     = 600;
			$rra['steps']    = 1;
			$rra['timespan'] = 86400;
		} else {
			/* get a list of RRAs related to this graph */
			$rras = get_associated_rras($local_graph_id);

			if (cacti_sizeof($rras)) {
				foreach ($rras as $unchosen_rra) {
					/* the timespan specified in the RRA "timespan" field may not be accurate */
					$real_timespan = ($ds_step * $unchosen_rra['steps'] * $unchosen_rra['rows']);

					/* make sure the current start/end times fit within each RRA's timespan */
					if ($graph_data_array['graph_end'] - $graph_data_array['graph_start'] <= $real_timespan && time() - $graph_data_array['graph_start'] <= $real_timespan) {
						/* is this RRA better than the already chosen one? */
						if (isset($rra) && $unchosen_rra['steps'] < $rra['steps']) {
							$rra = $unchosen_rra;
						} elseif (!isset($rra)) {
							$rra = $unchosen_rra;
						}
					}
				}
			}

			if (!isset($rra)) {
				$rra['rows']     = 600;
				$rra['steps']    = 1;
				$rra['timespan'] = 86400;
			}
		}
	} else {
		$rra = db_fetch_row_prepared('SELECT
			dspr.rows, dsp.step, dspr.steps
			FROM data_source_profiles_rra AS dspr
			INNER JOIN data_source_profiles AS dsp
			ON dspr.data_source_profile_id=dsp.id
			WHERE dspr.id = ?',
			array($rra_id)
		);

		if (isset($rra['steps'])) {
			$rra['timespan'] = $rra['rows'] * $rra['step'] * $rra['steps'];
		} else {
			$rra['timespan'] = 86400;
			$rra['steps']    = 1;
			$rra['rows']     = 600;
		}
	}

	if (!isset($graph_data_array['export_realtime']) && isset($rra['steps'])) {
		$rra_seconds = max(1, (int) $ds_step * (int) $rra['steps']);
	} else {
		$rra_seconds = 5;
	}

	$graph = db_fetch_row_prepared('SELECT gl.id AS local_graph_id, gl.host_id,
		gl.snmp_query_id, gl.snmp_index, gtg.title_cache, gtg.vertical_label,
		gtg.slope_mode, gtg.auto_scale, gtg.auto_scale_opts, gtg.auto_scale_log,
		gtg.scale_log_units, gtg.auto_scale_rigid, gtg.auto_padding, gtg.base_value,
		gtg.upper_limit, gtg.lower_limit, gtg.height, gtg.width, gtg.image_format_id,
		gtg.unit_value, gtg.unit_exponent_value, gtg.alt_y_grid,
		gtg.right_axis, gtg.right_axis_label, gtg.right_axis_format, gtg.no_gridfit,
		gtg.unit_length, gtg.tab_width, gtg.dynamic_labels, gtg.force_rules_legend,
		gtg.legend_position, gtg.legend_direction, gtg.right_axis_formatter,
		gtg.left_axis_formatter
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id=gtg.local_graph_id
		WHERE gtg.local_graph_id = ?',
		array($local_graph_id)
	);

	/* handle the case where the graph has been deleted */
	if (!cacti_sizeof($graph)) {
		return false;
	}

	/* lets make that sql query... */
	$graph_items = db_fetch_assoc_prepared('SELECT gti.id AS graph_templates_item_id,
		gti.cdef_id, gti.vdef_id, gti.text_format, gti.value, gti.hard_return,
		gti.consolidation_function_id, gti.graph_type_id, gtgp.gprint_text,
		colors.hex, gti.alpha, gti.line_width, gti.dashes, gti.shift,
		gti.dash_offset, gti.textalign, dl.snmp_query_id, dl.snmp_index,
		dtr.id AS data_template_rrd_id, dtr.local_data_id,
		dtr.rrd_minimum, dtr.rrd_maximum, dtr.data_source_name, dtr.local_data_template_rrd_id
		FROM graph_templates_item AS gti
		LEFT JOIN data_template_rrd AS dtr
		ON gti.task_item_id=dtr.id
		LEFT JOIN data_local AS dl
		ON dl.id = dtr.local_data_id
		LEFT JOIN colors
		ON gti.color_id=colors.id
		LEFT JOIN graph_templates_gprint AS gtgp
		ON gti.gprint_id=gtgp.id
		WHERE gti.local_graph_id = ?
		ORDER BY gti.sequence',
		array($local_graph_id)
	);

	/* variables for use below */
	$graph_defs       = '';
	$txt_graph_items  = '';
	$xport_legends    = array();
	$pad_number       = 0;

	/* override: graph start time */
	if (!isset($graph_data_array['graph_start']) || $graph_data_array['graph_start'] == '0') {
		$graph_start = -($rra['timespan']);
	} else {
		$graph_start = $graph_data_array['graph_start'];
	}

	/* override: graph end time */
	if (!isset($graph_data_array['graph_end']) || $graph_data_array['graph_end'] == '0') {
		$graph_end = -($rra_seconds);
	} else {
		$graph_end = $graph_data_array['graph_end'];
	}

	/* +++++++++++++++++++++++ GRAPH OPTIONS +++++++++++++++++++++++ */

	if (!isset($graph_data_array['export_csv'])) {
		$graph_opts = rrd_function_process_graph_options($graph_start, $graph_end, $graph, $graph_data_array);
	} else {
		/* basic export options */
		$export_now   = time();
		$export_start = $graph_start < 0 ? $export_now + $graph_start : $graph_start;
		$export_end   = $graph_end < 0 ? $export_now + $graph_end : $graph_end;
		$export_step  = max(1, $rra_seconds);
		$export_rows  = (int) ceil(abs($export_end - $export_start) / $export_step) + 10;
		$graph_opts =
			'--start=' . cacti_escapeshellarg($graph_start) . RRD_NL .
			'--end=' . cacti_escapeshellarg($graph_end) . RRD_NL .
			'--maxrows=' . max(10000, $export_rows) . RRD_NL;
	}

	/* +++++++++++++++++++++++ LEGEND: MAGIC +++++++++++++++++++++++ */

	$realtimeCachePath = read_config_option('realtime_cache_path');
	$dateTimeFormat    = read_config_option('graph_dateformat');
	$cactiLastDate     = read_config_option('date');

	if (empty($cactiLastDate)) {
		$cactiLastDate = date('Y-m-d H:i:s');
	}

	$dateTime = date($dateTimeFormat, strtotime($cactiLastDate));

	/* the following fields will be searched for graph variables */
	$variable_fields = array(
		'text_format' => array(
			'process_no_legend' => false
		),
		'value' => array(
			'process_no_legend' => true
		),
		'cdef_cache' => array(
			'process_no_legend' => true
		),
		'vdef_cache' => array(
			'process_no_legend' => true
		)
	);

	$i = 0;
	$j = 0;
	$nth = 0;
	$sum = 0;
	$last_graph_cf = array();
	if (cacti_sizeof($graph_items)) {
		/* we need to add a new column 'cf_reference', so unless PHP 5 is used, this foreach syntax is required */
		foreach ($graph_items as $key => $graph_item) {
			$dtr_id = $graph_item['data_template_rrd_id'] ?? '';

			$graph_cf = rrdtool_graph_item_cf($graph_item, $rra_seconds, $last_graph_cf);

			/* remember this for second foreach loop */
			$graph_items[$key]['cf_reference'] = $graph_cf;

			if (!empty($graph_item['local_data_id']) && !isset($cf_ds_cache[$dtr_id][$graph_cf])) {
				/* use a user-specified ds path if one is entered */
				if (isset($graph_data_array['export_realtime'])) {
					if (!isset($_SESSION['sess_realtime_hash'])) {
						cacti_log('WARNING: Unable to locate the Realtime Hash for Realtime Graph', false, 'REALTIME');
						return false;
					}

					$hash = $_SESSION['sess_realtime_hash'];

					$data_source_path = $realtimeCachePath . '/user_' . $hash . '_' . $graph_item['local_data_id'] . '.rrd';
				} else {
					$data_source_path = get_data_source_path($graph_item['local_data_id'], true);
				}

				if (!rrdtool_file_exists($data_source_path, $rrdtool_pipe)) {
					if (isset($graph_data_array['export_csv'])) {
						return false;
					}

					// Both get_error (STDERR output) and print_source (HTML debug view)
					// are text-output modes; returning PNG bytes in either would produce
					// garbage in the browser or CLI. Return a human-readable error instead.
					if (isset($graph_data_array['get_error']) || isset($graph_data_array['print_source'])) {
						return __('ERROR: RRD file does not exist: %s', html_escape($data_source_path));
					}

					return rrdtool_create_error_image(__('The Cacti Poller has not run yet.'));
				}

				/* FOR WIN32: Escape all colon for drive letters (ex. D\:/path/to/rra) */
				$data_source_path = rrdtool_escape_string($data_source_path);

				if (!empty($data_source_path)) {
					/* NOTE: (Update) Data source DEF names are created using the graph_item_id; then passed
					to a function that matches the digits with letters. rrdtool likes letters instead
					of numbers in DEF names; especially with CDEFs. CDEFs are created
					the same way, except a 'cdef' is put on the beginning of the hash */
					$graph_defs .= 'DEF:' . generate_graph_def_name(strval($i)) . '=' . cacti_escapeshellarg($data_source_path) . ':' . cacti_escapeshellarg($graph_item['data_source_name'], true) . ':' . $consolidation_functions[$graph_cf] . ':step=' . max(1, $rra_seconds) . RRD_NL;

					$cf_ds_cache[$dtr_id][$graph_cf] = "$i";

					$i++;
				}
			}

			/* cache cdef value here to support data query variables in the cdef string */
			$cdef = empty($graph_item['cdef_id']) ? '' : get_cdef($graph_item['cdef_id']);

			if ($cdef === null) {
				cacti_log('ERROR: Invalid CDEF ' . $graph_item['cdef_id'] . ' for graph ' . $local_graph_id . '; graph rendering aborted.', false, 'RRD');

				return rrdtool_invalid_cdef_response($graph_data_array, (int) $graph_item['cdef_id'], (int) $local_graph_id);
			}

			$graph_item['cdef_cache']      = $cdef;
			$graph_items[$j]['cdef_cache'] = $cdef;

			/* cache vdef value here */
			if (empty($graph_item['vdef_id'])) {
				$graph_item['vdef_cache'] = '';
				$graph_items[$j]['vdef_cache'] = '';
			} else {
				$vdef = get_vdef($graph_item['vdef_id']);

				$graph_item['vdef_cache'] = $vdef;
				$graph_items[$j]['vdef_cache'] = $vdef;
			}

			/* +++++++++++++++++++++++ LEGEND: TEXT SUBSTITUTION (<>) +++++++++++++++++++++++ */

			/* note the current item_id for easy access */
			$graph_item_id = $graph_item['graph_templates_item_id'];

			/* loop through each field that we want to substitute values for:
			currently: text format and value */
			foreach ($variable_fields as $field_name => $field_array) {
				/* certain fields do not require values when the legend is not to be shown */
				if ($field_array['process_no_legend'] == false && isset($graph_data_array['graph_nolegend'])) {
					continue;
				}

				$graph_variables[$field_name][$graph_item_id] = $graph_item[$field_name];

				$search  = array();
				$replace = array();

				/* date/time substitution */
				if (strstr($graph_variables[$field_name][$graph_item_id], '|date_time|')) {
					$search[]  = '|date_time|';
					$replace[] =  $dateTime;
				}

				/* data source title substitution */
				if (strstr($graph_variables[$field_name][$graph_item_id], '|data_source_title|')) {
					$search[]  = '|data_source_title|';
					$replace[] =  get_data_source_title($graph_item['local_data_id']);
				}

				/* data query variables */
				$graph_variables[$field_name][$graph_item_id] = rrd_substitute_host_query_data($graph_variables[$field_name][$graph_item_id], $graph, $graph_item);

				/* Nth percentile */
				if (preg_match_all('/\|([0-9]{1,2}):(bits|bytes):(\d):(current|total|max|total_peak|all_max_current|all_max_peak|aggregate_max|aggregate_sum|aggregate_sum_peak|aggregate_current|aggregate_current_peak|aggregate_peak|aggregate):(\d)?\|/', $graph_variables[$field_name][$graph_item_id], $matches, PREG_SET_ORDER)) {
					foreach ($matches as $match) {
						$search[]  = $match[0];
						$value     = variable_nth_percentile($match, $graph, $graph_item, $graph_items, $graph_start, $graph_end, $rra_seconds);
						$replace[] = $value;

						if ($field_name == 'value') {
							$xport_meta['NthPercentile'][$nth]['format'] = $match[0];
							$xport_meta['NthPercentile'][$nth]['value']  = str_replace($match[0], $value, $graph_variables[$field_name][$graph_item_id]);
							$nth++;
						}
					}
				}

				/* bandwidth summation */
				if (preg_match_all('/\|sum:(\d|auto):(current|total|atomic):(\d):(\d+|auto)\|/', $graph_variables[$field_name][$graph_item_id], $matches, PREG_SET_ORDER)) {
					foreach ($matches as $match) {
						$search[]  = $match[0];
						$value     = variable_bandwidth_summation($match, $graph, $graph_item, $graph_items, $graph_start, $graph_end, $rra['steps'], $ds_step);
						$replace[] = $value;

						if ($field_name == 'text_format') {
							$xport_meta['Summation'][$sum]['format'] = $match[0];
							$xport_meta['Summation'][$sum]['value']  = str_replace($match[0], $value, $graph_variables[$field_name][$graph_item_id]);
							$sum++;
						}
					}
				}

				if (cacti_count($search)) {
					$graph_variables[$field_name][$graph_item_id] = str_replace($search, $replace, $graph_variables[$field_name][$graph_item_id]);
				}
			}

			/* if we are not displaying a legend there is no point in us even processing the auto padding,
			text format stuff. */
			if (!isset($graph_data_array['graph_nolegend'])) {
				/* set hard return variable if selected (\n) */
				if ($graph_item['hard_return'] == 'on') {
					$hardreturn[$graph_item_id] = '\\n';
				} else {
					$hardreturn[$graph_item_id] = '';
				}
			}

			$j++;
		}
	}

	/* +++++++++++++++++++++++ LEGEND: AUTO PADDING (<>) +++++++++++++++++++++++ */
	if (cacti_sizeof($graph_items)) {
		/* we need to add a new column 'cf_reference', so unless PHP 5 is used, this foreach
		 * syntax is required
		 */
		foreach ($graph_items as $key => $graph_item) {
			/* note the current item_id for easy access */
			$graph_item_id = $graph_item['graph_templates_item_id'];

			/* if we are not displaying a legend there is no point in us even processing the
			 * auto padding, text format stuff.
			 */
			if (!isset($graph_data_array['graph_nolegend'])) {
				/* PADDING: remember this is not perfect! its main use is for the basic graph setup of:
				 * AREA - GPRINT-CURRENT - GPRINT-AVERAGE - GPRINT-MAXIMUM \n
				 * of course it can be used in other situations, however may not work as intended.
				 * If you have any additions to this small piece of code, feel free to send them to me.
				 */
				if ($graph['auto_padding'] == 'on') {
					/* only applies to AREA, STACK and LINEs */
					if (preg_match('/(AREA|STACK|LINE[123])/', $graph_item_types[$graph_item['graph_type_id']])) {
						$text_format_length = mb_strlen(trim($graph_variables['text_format'][$graph_item_id]), 'UTF-8');

						if ($text_format_length > $pad_number) {
							$pad_number = $text_format_length;
						}
					}
				}
			}
		}
	}
	/* +++++++++++++++++++++++ LEGEND: AUTO PADDING (<>) +++++++++++++++++++++++ */

	/* +++++++++++++++++++++++ GRAPH ITEMS: CDEF +++++++++++++++++++++++ */

	$i = 0;

	/* built when an aggregate graph's CDEF first names a DEF */
	$aggregate_def_map = null;

	/* hack for rrdtool 1.2.x support */
	$graph_item_stack_type = '';

	if (cacti_sizeof($graph_items)) {
		foreach ($graph_items as $graph_item) {
			$dtr_id = $graph_item['data_template_rrd_id'] ?? '';

			// ToDO: The code blcok appears to not be required as at the end of the block
			// we simply discard the $cf_id for the computed 'cf_reference' that was
			// computed previously.

			// Relative to the ToDo.  I believe that this was a hack put in where a user created a
			// Data Template that did not include the CF required to generate the graph.  The
			// cf_reference picks the CF of the previously visible graph item and uses it as the CF.  So,
			// instead of breaking these graphs, we use the cf_reference to ensure that RRDtool
			// get's a legit DEF that includes the CF.  In many cases, the Data Template, or in Cacti 1.2,
			// the Data Source Profile misses the LAST consolidatin function.  So, we have to use
			// either Average or Max depending on what showed up.  So, this code block can be discarded.
			// We will do this in the near future when we have more testers available.
			//
			// There are obvious logic flaws when I review ho the 'cf_reference' is calculated above.

			/* hack around RRDtool behavior in first RRA */
			$graph_cf = generate_graph_best_cf($graph_item['local_data_id'], $graph_item['consolidation_function_id'], $rra_seconds);

			/* first we need to check if there is a DEF for the current data source/cf combination. if so,
			we will use that */
			if (isset($cf_ds_cache[$dtr_id][$graph_cf])) {
				$cf_id = $graph_item['consolidation_function_id'];
			} else {
				/* if there is not a DEF defined for the current data source/cf combination, then we will have to
				improvise. choose the first available cf in the following order: AVERAGE, MAX, MIN, LAST */
				if (isset($cf_ds_cache[$dtr_id][1])) {
					$cf_id = 1; // CF: AVERAGE
				} elseif (isset($cf_ds_cache[$dtr_id][3])) {
					$cf_id = 3; // CF: MAX
				} elseif (isset($cf_ds_cache[$dtr_id][2])) {
					$cf_id = 2; // CF: MIN
				} elseif (isset($cf_ds_cache[$dtr_id][4])) {
					$cf_id = 4; // CF: LAST
				} else {
					$cf_id = 1; // CF: AVERAGE
				}
			}

			/* Compensate for RRDfiles that are missing CF's required for the Graph Template */
			$cf_id = $graph_item['cf_reference'] ?? 1;

			/* +++++++++++++++++++++++ GRAPH ITEMS: CDEF START +++++++++++++++++++++++ */

			/* make cdef string here; a note about CDEFs in cacti. A CDEF is neither unique to a
			data source of global cdef, but is unique when those two variables combine. */
			$cdef_graph_defs = '';

			if ((!empty($graph_item['cdef_id'])) && (!isset($cdef_cache[$graph_item['cdef_id']][$dtr_id][$cf_id]))) {
				$cdef_string 	= $graph_variables['cdef_cache'][$graph_item['graph_templates_item_id']];

				/* a CDEF can name DEFs directly (a,b,-), which in an aggregate graph are numbered
				   across every member graph rather than per member */
				if (preg_match('/(^|,)[a-j]+(,|$)/', $cdef_string)) {
					if ($aggregate_def_map === null) {
						$aggregate_def_map = rrdtool_aggregate_def_map($local_graph_id, $rra_seconds);
					}

					if (cacti_sizeof($aggregate_def_map)) {
						$cdef_string = rrdtool_aggregate_cdef_defs($cdef_string, $dtr_id, $aggregate_def_map, $cf_ds_cache, $rra_seconds);
					}
				}
				$magic_item 	= array();
				$already_seen	= array();
				$sources_seen	= array();

				$count_all_ds_dups       = 0;
				$count_all_ds_nodups     = 0;
				$count_similar_ds_dups   = 0;
				$count_similar_ds_nodups = 0;

				/* if any of those magic variables are requested ... */
				if (preg_match('/(ALL_DATA_SOURCES_(NO)?DUPS|SIMILAR_DATA_SOURCES_(NO)?DUPS)/', $cdef_string) ||
					preg_match('/(COUNT_ALL_DS_(NO)?DUPS|COUNT_SIMILAR_DS_(NO)?DUPS)/', $cdef_string)) {

					/* now walk through each case to initialize array*/
					if (preg_match('/ALL_DATA_SOURCES_DUPS/', $cdef_string)) {
						$magic_item['ALL_DATA_SOURCES_DUPS'] = '';
					}

					if (preg_match('/ALL_DATA_SOURCES_NODUPS/', $cdef_string)) {
						$magic_item['ALL_DATA_SOURCES_NODUPS'] = '';
					}

					if (preg_match('/SIMILAR_DATA_SOURCES_DUPS/', $cdef_string)) {
						$magic_item['SIMILAR_DATA_SOURCES_DUPS'] = '';
					}

					if (preg_match('/SIMILAR_DATA_SOURCES_NODUPS/', $cdef_string)) {
						$magic_item['SIMILAR_DATA_SOURCES_NODUPS'] = '';
					}

					if (preg_match('/COUNT_ALL_DS_DUPS/', $cdef_string)) {
						$magic_item['COUNT_ALL_DS_DUPS'] = '';
					}

					if (preg_match('/COUNT_ALL_DS_NODUPS/', $cdef_string)) {
						$magic_item['COUNT_ALL_DS_NODUPS'] = '';
					}

					if (preg_match('/COUNT_SIMILAR_DS_DUPS/', $cdef_string)) {
						$magic_item['COUNT_SIMILAR_DS_DUPS'] = '';
					}

					if (preg_match('/COUNT_SIMILAR_DS_NODUPS/', $cdef_string)) {
						$magic_item['COUNT_SIMILAR_DS_NODUPS'] = '';
					}

					/* loop over all graph items */
					foreach($graph_items as $gi_check) {
						/* only work on graph items, omit GRPINTs, COMMENTs and stuff */
						if ((preg_match('/(AREA|STACK|LINE[123])/', $graph_item_types[$gi_check['graph_type_id']])) && (!empty($gi_check['data_template_rrd_id']))) {
							/* if the user screws up CF settings, PHP will generate warnings if left unchecked */

							/* matching consolidation function? */
							if (isset($cf_ds_cache[$gi_check['data_template_rrd_id']][$cf_id])) {
								$def_name = generate_graph_def_name(strval($cf_ds_cache[$gi_check['data_template_rrd_id']][$cf_id]));

								/* do we need ALL_DATA_SOURCES_DUPS? */
								if (isset($magic_item['ALL_DATA_SOURCES_DUPS'])) {
									$magic_item['ALL_DATA_SOURCES_DUPS'] .= ($count_all_ds_dups == 0 ? '' : ',') . 'TIME,' . (time() - $rra_seconds) . ",GT,$def_name,$def_name,UN,0,$def_name,IF,IF"; // convert unknowns to '0' first
								}

								/* do we need COUNT_ALL_DS_DUPS? */
								if (isset($magic_item['COUNT_ALL_DS_DUPS'])) {
									$magic_item['COUNT_ALL_DS_DUPS'] .= ($count_all_ds_dups == 0 ? '' : ',') . 'TIME,' . (time() - $rra_seconds) . ",GT,1,$def_name,UN,0,1,IF,IF"; // convert unknowns to '0' first
								}

								$count_all_ds_dups++;

								/* check if this item also qualifies for NODUPS  */
								if (!isset($already_seen[$def_name])) {
									if (isset($magic_item['ALL_DATA_SOURCES_NODUPS'])) {
										$magic_item['ALL_DATA_SOURCES_NODUPS'] .= ($count_all_ds_nodups == 0 ? '' : ',') . 'TIME,' . (time() - $rra_seconds) . ",GT,$def_name,$def_name,UN,0,$def_name,IF,IF"; // convert unknowns to '0' first
									}

									if (isset($magic_item['COUNT_ALL_DS_NODUPS'])) {
										$magic_item['COUNT_ALL_DS_NODUPS'] .= ($count_all_ds_nodups == 0 ? '' : ',') . 'TIME,' . (time() - $rra_seconds) . ",GT,1,$def_name,UN,0,1,IF,IF"; // convert unknowns to '0' first
									}

									$count_all_ds_nodups++;
									$already_seen[$def_name] = true;
								}

								/* check for SIMILAR data sources */
								if ($graph_item['data_source_name'] == $gi_check['data_source_name']) {
									/* do we need SIMILAR_DATA_SOURCES_DUPS? */
									if (isset($magic_item['SIMILAR_DATA_SOURCES_DUPS']) && ($graph_item['data_source_name'] == $gi_check['data_source_name'])) {
										$magic_item['SIMILAR_DATA_SOURCES_DUPS'] .= ($count_similar_ds_dups == 0 ? '' : ',') . 'TIME,' . (time() - $rra_seconds) . ",GT,$def_name,$def_name,UN,0,$def_name,IF,IF"; // convert unknowns to '0' first
									}

									/* do we need COUNT_SIMILAR_DS_DUPS? */
									if (isset($magic_item['COUNT_SIMILAR_DS_DUPS']) && ($graph_item['data_source_name'] == $gi_check['data_source_name'])) {
										$magic_item['COUNT_SIMILAR_DS_DUPS'] .= ($count_similar_ds_dups == 0 ? '' : ',') . 'TIME,' . (time() - $rra_seconds) . ",GT,1,$def_name,UN,0,1,IF,IF"; // convert unknowns to '0' first
									}

									$count_similar_ds_dups++;

									/* check if this item also qualifies for NODUPS  */
									if (!isset($sources_seen[$gi_check['data_template_rrd_id']])) {
										if (isset($magic_item['SIMILAR_DATA_SOURCES_NODUPS'])) {
											$magic_item['SIMILAR_DATA_SOURCES_NODUPS'] .= ($count_similar_ds_nodups == 0 ? '' : ',') . 'TIME,' . (time() - $rra_seconds) . ",GT,$def_name,$def_name,UN,0,$def_name,IF,IF"; // convert unknowns to '0' first
										}

										if (isset($magic_item['COUNT_SIMILAR_DS_NODUPS']) && ($graph_item['data_source_name'] == $gi_check['data_source_name'])) {
											$magic_item['COUNT_SIMILAR_DS_NODUPS'] .= ($count_similar_ds_nodups == 0 ? '' : ',') . 'TIME,' . (time() - $rra_seconds) . ",GT,1,$def_name,UN,0,1,IF,IF"; // convert unknowns to '0' first
										}

										$count_similar_ds_nodups++;
										$sources_seen[$gi_check['data_template_rrd_id']] = true;
									}
								} # SIMILAR data sources
							} # matching consolidation function?
						} # only work on graph items, omit GRPINTs, COMMENTs and stuff
					} #  loop over all graph items

					/* if there is only one item to total, don't even bother with the summation.
					 * Otherwise cdef=a,b,c,+,+ is fine. */
					if ($count_all_ds_dups > 1 && isset($magic_item['ALL_DATA_SOURCES_DUPS'])) {
						$magic_item['ALL_DATA_SOURCES_DUPS'] .= str_repeat(',+', ($count_all_ds_dups - 2)) . ',+';
					}

					if ($count_all_ds_nodups > 1 && isset($magic_item['ALL_DATA_SOURCES_NODUPS'])) {
						$magic_item['ALL_DATA_SOURCES_NODUPS'] .= str_repeat(',+', ($count_all_ds_nodups - 2)) . ',+';
					}

					if ($count_similar_ds_dups > 1 && isset($magic_item['SIMILAR_DATA_SOURCES_DUPS'])) {
						$magic_item['SIMILAR_DATA_SOURCES_DUPS'] .= str_repeat(',+', ($count_similar_ds_dups - 2)) . ',+';
					}

					if ($count_similar_ds_nodups > 1 && isset($magic_item['SIMILAR_DATA_SOURCES_NODUPS'])) {
						$magic_item['SIMILAR_DATA_SOURCES_NODUPS'] .= str_repeat(',+', ($count_similar_ds_nodups - 2)) . ',+';
					}

					if ($count_all_ds_dups > 1 && isset($magic_item['COUNT_ALL_DS_DUPS'])) {
						$magic_item['COUNT_ALL_DS_DUPS'] .= str_repeat(',+', ($count_all_ds_dups - 2)) . ',+';
					}

					if ($count_all_ds_nodups > 1 && isset($magic_item['COUNT_ALL_DS_NODUPS'])) {
						$magic_item['COUNT_ALL_DS_NODUPS'] .= str_repeat(',+', ($count_all_ds_nodups - 2)) . ',+';
					}

					if ($count_similar_ds_dups > 1 && isset($magic_item['COUNT_SIMILAR_DS_DUPS'])) {
						$magic_item['COUNT_SIMILAR_DS_DUPS'] .= str_repeat(',+', ($count_similar_ds_dups - 2)) . ',+';
					}

					if ($count_similar_ds_nodups > 1 && isset($magic_item['COUNT_SIMILAR_DS_NODUPS'])) {
						$magic_item['COUNT_SIMILAR_DS_NODUPS'] .= str_repeat(',+', ($count_similar_ds_nodups - 2)) . ',+';
					}
				}

				/* allow automatic rate calculations on raw gauge data */
				if (isset($graph_item['local_data_id'])) {
					$cdef_string = str_replace('CURRENT_DATA_SOURCE_PI', db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id = ?', array($graph_item['local_data_id'])), $cdef_string);
				} else {
					$cdef_string = str_replace('CURRENT_DATA_SOURCE_PI', read_config_option('poller_interval'), $cdef_string);
				}

				if (isset($cf_ds_cache[$dtr_id][$cf_id])) {
					$cdef_string = str_replace('CURRENT_DATA_SOURCE', generate_graph_def_name(strval($cf_ds_cache[$dtr_id][$cf_id])), $cdef_string);
				} else {
					/* no data source: the item is unknown, not the first data source (a is read and dropped as RRDtool requires a DEF) */
					$cdef_string = str_replace('CURRENT_DATA_SOURCE', 'a,POP,UNKN', $cdef_string);
				}

				/* allow automatic rate calculations on raw gauge data */
				if (isset($graph_item['local_data_id'])) {
					$cdef_string = str_replace('ALL_DATA_SOURCES_DUPS_PI', db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id = ?', array($graph_item['local_data_id'])), $cdef_string);
				} else {
					$cdef_string = str_replace('ALL_DATA_SOURCES_DUPS_PI', read_config_option('poller_interval'), $cdef_string);
				}

				/* ALL|SIMILAR_DATA_SOURCES(NO)?DUPS are to be replaced here */
				if (isset($magic_item['ALL_DATA_SOURCES_DUPS'])) {
					$cdef_string = str_replace('ALL_DATA_SOURCES_DUPS', $magic_item['ALL_DATA_SOURCES_DUPS'], $cdef_string);
				}

				/* allow automatic rate calculations on raw gauge data */
				if (isset($graph_item['local_data_id'])) {
					$cdef_string = str_replace('ALL_DATA_SOURCES_NODUPS_PI', db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id = ?', array($graph_item['local_data_id'])), $cdef_string);
				} else {
					$cdef_string = str_replace('ALL_DATA_SOURCES_NODUPS_PI', read_config_option('poller_interval'), $cdef_string);
				}

				if (isset($magic_item['ALL_DATA_SOURCES_NODUPS'])) {
					$cdef_string = str_replace('ALL_DATA_SOURCES_NODUPS', $magic_item['ALL_DATA_SOURCES_NODUPS'], $cdef_string);
				}

				/* allow automatic rate calculations on raw gauge data */
				if (isset($graph_item['local_data_id'])) {
					$cdef_string = str_replace('SIMILAR_DATA_SOURCES_DUPS_PI', db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id = ?', array($graph_item['local_data_id'])), $cdef_string);
				} else {
					$cdef_string = str_replace('SIMILAR_DATA_SOURCES_DUPS_PI', read_config_option('poller_interval'), $cdef_string);
				}

				if (isset($magic_item['SIMILAR_DATA_SOURCES_DUPS'])) {
					$cdef_string = str_replace('SIMILAR_DATA_SOURCES_DUPS', $magic_item['SIMILAR_DATA_SOURCES_DUPS'], $cdef_string);
				}

				if (isset($graph_item['local_data_id'])) {
					$cdef_string = str_replace('SIMILAR_DATA_SOURCES_NODUPS_PI', db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id = ?', array($graph_item['local_data_id'])), $cdef_string);
				} else {
					$cdef_string = str_replace('SIMILAR_DATA_SOURCES_NODUPS_PI', read_config_option('poller_interval'), $cdef_string);
				}

				if (isset($magic_item['SIMILAR_DATA_SOURCES_NODUPS'])) {
					$cdef_string = str_replace('SIMILAR_DATA_SOURCES_NODUPS', $magic_item['SIMILAR_DATA_SOURCES_NODUPS'], $cdef_string);
				}

				/* COUNT_ALL|SIMILAR_DATA_SOURCES(NO)?DUPS are to be replaced here */
				if (isset($magic_item['COUNT_ALL_DS_DUPS'])) {
					$cdef_string = str_replace('COUNT_ALL_DS_DUPS', $magic_item['COUNT_ALL_DS_DUPS'], $cdef_string);
				}

				if (isset($magic_item['COUNT_ALL_DS_NODUPS'])) {
					$cdef_string = str_replace('COUNT_ALL_DS_NODUPS', $magic_item['COUNT_ALL_DS_NODUPS'], $cdef_string);
				}

				if (isset($magic_item['COUNT_SIMILAR_DS_DUPS'])) {
					$cdef_string = str_replace('COUNT_SIMILAR_DS_DUPS', $magic_item['COUNT_SIMILAR_DS_DUPS'], $cdef_string);
				}

				if (isset($magic_item['COUNT_SIMILAR_DS_NODUPS'])) {
					$cdef_string = str_replace('COUNT_SIMILAR_DS_NODUPS', $magic_item['COUNT_SIMILAR_DS_NODUPS'], $cdef_string);
				}

				/* data source item variables */
				$cdef_string = str_replace('CURRENT_DS_MINIMUM_VALUE', (empty($graph_item['rrd_minimum']) ? '0' : $graph_item['rrd_minimum']), $cdef_string);
				$cdef_string = str_replace('CURRENT_DS_MAXIMUM_VALUE', (empty($graph_item['rrd_maximum']) ? '0' : $graph_item['rrd_maximum']), $cdef_string);
				$cdef_string = str_replace('CURRENT_GRAPH_MINIMUM_VALUE', (empty($graph['lower_limit']) ? '0' : $graph['lower_limit']), $cdef_string);
				$cdef_string = str_replace('CURRENT_GRAPH_MAXIMUM_VALUE', (empty($graph['upper_limit']) ? '0' : $graph['upper_limit']), $cdef_string);

				if ((strpos($cdef_string, '|query_ifHighSpeed|') !== false) ||
					(strpos($cdef_string, '|query_ifSpeed|') !== false)) {
					$local_data = db_fetch_row_prepared('SELECT *
						FROM data_local
						WHERE id = ?',
						array($graph_item['local_data_id']));

					$speed = rrdtool_function_interface_speed($local_data);

					$cdef_string = str_replace(array('|query_ifHighSpeed|','|query_ifSpeed|'), array($speed, $speed), $cdef_string);
				}

				/* replace query variables in cdefs */
				$cdef_string = rrd_substitute_host_query_data($cdef_string, $graph, $graph_item);

				/* aggregate graphs can produce an empty RPN expression for GPRINT items
				   whose consolidation function does not match the data source; skip them
				   rather than emitting a bare "CDEF:cdefX=" which rrdtool rejects. */
				if ($cdef_string === '') {
					cacti_log('Empty CDEF string for graph ' . $graph['local_graph_id'] . '; skipping.', true, 'RRD', POLLER_VERBOSITY_DEBUG);

					continue;
				}

				/* make the initial 'virtual' cdef name: 'cdef' + [a,b,c,d...] */
				$cdef_graph_defs .= 'CDEF:cdef' . generate_graph_def_name(strval($i)) . '=';
				/* prohibit command injection and provide platform specific quoting */
				$cdef_graph_defs .= cacti_escapeshellarg(sanitize_cdef($cdef_string), true);
				$cdef_graph_defs .= " \\\n";

				/* the CDEF cache is so we do not create duplicate CDEF's on a graph */
				$cdef_cache[$graph_item['cdef_id']][$dtr_id][$cf_id] = $i;
			}

			/* add the cdef string to the end of the def string */
			$graph_defs .= $cdef_graph_defs;

			/* +++++++++++++++++++++++ GRAPH ITEMS: CDEFs END   +++++++++++++++++++++++ */

			/* +++++++++++++++++++++++ GRAPH ITEMS: VDEFs START +++++++++++++++++++++++ */

			/* make vdef string here, copied from cdef stuff */
			$vdef_graph_defs = '';

			if ((!empty($graph_item['vdef_id'])) && (!isset($vdef_cache[$graph_item['vdef_id']][$graph_item['cdef_id']][$dtr_id][$cf_id]))) {
				$vdef_string = $graph_variables['vdef_cache'][$graph_item['graph_templates_item_id']];
				/* do we refer to a CDEF within this VDEF? */
				if ($graph_item['cdef_id'] != '0') {
					/* 'calculated' VDEF: use (cached) CDEF as base, only way to get calculations into VDEFs */
					$vdef_string = 'cdef' . str_replace('CURRENT_DATA_SOURCE', generate_graph_def_name(strval(isset($cdef_cache[$graph_item['cdef_id']][$dtr_id][$cf_id]) ? $cdef_cache[$graph_item['cdef_id']][$dtr_id][$cf_id] : '0')), $vdef_string);
				} elseif (!isset($cf_ds_cache[$dtr_id][$cf_id])) {
					/* no data source: a VDEF needs a series name, so give it an unknown one */
					$vdef_graph_defs .= 'CDEF:nodata' . generate_graph_def_name(strval($i)) . '=a,POP,UNKN' . " \\\n";
					$vdef_string = str_replace('CURRENT_DATA_SOURCE', 'nodata' . generate_graph_def_name(strval($i)), $vdef_string);
				} else {
					/* 'pure' VDEF: use DEF as base */
					$vdef_string = str_replace('CURRENT_DATA_SOURCE', generate_graph_def_name(strval($cf_ds_cache[$dtr_id][$cf_id])), $vdef_string);
				}

				# TODO: It would be possible to refer to a CDEF, but that's all. So ALL_DATA_SOURCES_NODUPS and stuff can't be used directly!
				# $vdef_string = str_replace('ALL_DATA_SOURCES_NODUPS', $magic_item['ALL_DATA_SOURCES_NODUPS'], $vdef_string);
				# $vdef_string = str_replace('ALL_DATA_SOURCES_DUPS', $magic_item['ALL_DATA_SOURCES_DUPS'], $vdef_string);
				# $vdef_string = str_replace('SIMILAR_DATA_SOURCES_NODUPS', $magic_item['SIMILAR_DATA_SOURCES_NODUPS'], $vdef_string);
				# $vdef_string = str_replace('SIMILAR_DATA_SOURCES_DUPS', $magic_item['SIMILAR_DATA_SOURCES_DUPS'], $vdef_string);

				/* make the initial 'virtual' vdef name */
				$vdef_graph_defs .= 'VDEF:vdef' . generate_graph_def_name(strval($i)) . '=';
				$vdef_graph_defs .= cacti_escapeshellarg(sanitize_cdef($vdef_string));
				$vdef_graph_defs .= " \\\n";

				/* the VDEF cache is so we do not create duplicate VDEFs on a graph,
				* but take info account, that same VDEF may use different CDEFs
				* so index over VDEF_ID, CDEF_ID per DATA_TEMPLATE_RRD_ID, lvm */
				$vdef_cache[$graph_item['vdef_id']][$graph_item['cdef_id']][$dtr_id][$cf_id] = $i;
			}

			/* add the cdef string to the end of the def string */
			$graph_defs .= $vdef_graph_defs;

			/* +++++++++++++++++++++++ GRAPH ITEMS: VDEFs END +++++++++++++++++++++++ */

			/* note the current item_id for easy access */
			$graph_item_id = $graph_item['graph_templates_item_id'];

			/* we put this in a variable so it can be manipulated before mainly used
			if we want to skip it, like below */
			$current_graph_item_type = $graph_item_types[$graph_item['graph_type_id']];

			/* IF this graph item has a data source... get a DEF name for it, or the cdef if that applies
			to this graph item */
			if ($graph_item['cdef_id'] == '0') {
				if (isset($cf_ds_cache[$dtr_id][$cf_id])) {
					$data_source_name = generate_graph_def_name(strval($cf_ds_cache[$dtr_id][$cf_id]));
				} else {
					$data_source_name = '';
				}
			} else {
				$data_source_name = 'cdef' . generate_graph_def_name(strval($cdef_cache[$graph_item['cdef_id']][$dtr_id][$cf_id]));
			}

			/* IF this graph item has a data source... get a DEF name for it, or the vdef if that applies
			to this graph item */
			if ($graph_item['vdef_id'] == '0') {
				/* do not overwrite $data_source_name that stems from cdef above */
			} else {
				$data_source_name = 'vdef' . generate_graph_def_name(strval($vdef_cache[$graph_item['vdef_id']][$graph_item['cdef_id']][$dtr_id][$cf_id]));
			}

			/* to make things easier... if there is no text format set; set blank text */
			if (!isset($graph_variables['text_format'][$graph_item_id])) {
				$graph_variables['text_format'][$graph_item_id] = '';
			}

			if (!isset($hardreturn[$graph_item_id])) {
				$hardreturn[$graph_item_id] = '';
			}

			/* +++++++++++++++++++++++ GRAPH ITEMS +++++++++++++++++++++++ */

			/* most of the calculations have been done above. now we have for print everything out
			in an RRDtool-friendly fashion */

			$need_rrd_nl = true;

			/* initialize color support */
			$graph_item_color_code = rrd_graph_item_color_code($graph_item['hex'], $graph_item['alpha']);

			/* initialize dash support */
			$dash = '';
			if ($graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_LINE1 ||
				$graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_LINE2 ||
				$graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_LINE3 ||
				$graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_LINESTACK ||
				$graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_HRULE ||
				$graph_item['graph_type_id'] == GRAPH_ITEM_TYPE_VRULE) {
				// dashes / dash_offset are user-controlled and concatenated raw into the
				// shell command line (escape_command() is a no-op), so escape them.
				if (!empty($graph_item['dashes'])) {
					$dash .= ':dashes=' . cacti_escapeshellarg($graph_item['dashes']);
				}

				if (!empty($graph_item['dash_offset'])) {
					$dash .= ':dash-offset=' . cacti_escapeshellarg($graph_item['dash_offset']);
				}
			}

			if (!isset($graph_data_array['export_csv'])) {
				switch($graph_item['graph_type_id']) {
				case GRAPH_ITEM_TYPE_COMMENT:
					if (!isset($graph_data_array['graph_nolegend'])) {
						$comments = array();

						$comment_arg = $graph_variables['text_format'][$graph_item_id];

						// Check for a wrapping comment
						$max = read_config_option('max_title_length') - 20;

						if (strlen($comment_arg) > $max) {
							$comments = explode("\n", wordwrap($comment_arg, $max));
						} else {
							$comments[] = $comment_arg;
						}

						foreach ($comments as $comment) {
						// next, compute the argument of the COMMENT statement and perform injection counter measures
							if (trim($comment) == '') { // an empty COMMENT must be treated with care
								$comment = cacti_escapeshellarg(' ' . $hardreturn[$graph_item_id]);
							} else {
								$comment = cacti_escapeshellarg(rrdtool_escape_string(html_escape($comment)) . $hardreturn[$graph_item_id]);
							}

							// create rrdtool specific command line
							$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $comment . ' ';
						}
					}

					break;
				case GRAPH_ITEM_TYPE_TEXTALIGN:
					if (!isset($graph_data_array['graph_nolegend'])) {
						$textalign = rrd_graph_item_textalign($graph_item['textalign']);

						if ($textalign != '') {
							$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $textalign;
						}
					}

					break;
				case GRAPH_ITEM_TYPE_GPRINT:
					$text_format = rrdtool_escape_gprint_text(html_escape($graph_variables['text_format'][$graph_item_id]), $graph_item['gprint_text']);

					if ($graph_item['vdef_id'] == '0') {
						$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . ':' . $consolidation_functions[$graph_item['consolidation_function_id']] . ':' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
					} else {
						$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . ':' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
					}

					break;
				case GRAPH_ITEM_TYPE_GPRINT_AVERAGE:
					if (!isset($graph_data_array['graph_nolegend'])) {
						$text_format = rrdtool_escape_gprint_text(html_escape($graph_variables['text_format'][$graph_item_id]), $graph_item['gprint_text']);

						if ($graph_item['vdef_id'] == '0') {
							$txt_graph_items .= 'GPRINT:' . $data_source_name . ':AVERAGE:' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
						} else {
							$txt_graph_items .= 'GPRINT:' . $data_source_name . ':' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
						}
					}

					break;
				case GRAPH_ITEM_TYPE_GPRINT_LAST:
					if (!isset($graph_data_array['graph_nolegend'])) {
						$text_format = rrdtool_escape_gprint_text(html_escape($graph_variables['text_format'][$graph_item_id]), $graph_item['gprint_text']);

						if ($graph_item['vdef_id'] == '0') {
							$txt_graph_items .= 'GPRINT:' . $data_source_name . ':LAST:' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
						} else {
							$txt_graph_items .= 'GPRINT:' . $data_source_name . ':' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
						}
					}

					break;
				case GRAPH_ITEM_TYPE_GPRINT_MAX:
					if (!isset($graph_data_array['graph_nolegend'])) {
						$text_format = rrdtool_escape_gprint_text(html_escape($graph_variables['text_format'][$graph_item_id]), $graph_item['gprint_text']);

						if ($graph_item['vdef_id'] == '0') {
							$txt_graph_items .= 'GPRINT:' . $data_source_name . ':MAX:' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
						} else {
							$txt_graph_items .= 'GPRINT:' . $data_source_name . ':' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
						}
					}

					break;
				case GRAPH_ITEM_TYPE_GPRINT_MIN:
					if (!isset($graph_data_array['graph_nolegend'])) {
						$text_format = rrdtool_escape_gprint_text(html_escape($graph_variables['text_format'][$graph_item_id]), $graph_item['gprint_text']);

						if ($graph_item['vdef_id'] == '0') {
							$txt_graph_items .= 'GPRINT:' . $data_source_name . ':MIN:' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
						} else {
							$txt_graph_items .= 'GPRINT:' . $data_source_name . ':' . cacti_escapeshellarg($text_format . $graph_item['gprint_text'] . $hardreturn[$graph_item_id]) . ' ';
						}
					}

					break;
				case GRAPH_ITEM_TYPE_AREA:
					$text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id] != '' ? str_pad($graph_variables['text_format'][$graph_item_id], $pad_number) : ''));

					if (rrd_area_uses_gradient($graph_item_color_code)) {
						// End color is a 40% (0.4) darkened (negative number) version of the original color
						$end_color        = colourBrightness('#' . $graph_item['hex'], -0.4);
						$txt_graph_items .= gradient($data_source_name, $graph_item_color_code, $end_color . $graph_item['alpha'], $text_format . $hardreturn[$graph_item_id], 20, false, $graph_item['alpha']);
					} else {
						$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . $graph_item_color_code . ':' . cacti_escapeshellarg($text_format . $hardreturn[$graph_item_id]) . ' ';
					}

					if ($graph_item['shift'] == CHECKED && (float) $graph_item['value'] != 0) {
						// create a SHIFT statement (numeric-only to keep it off the rrdtool command line as an option/injection)
						$txt_graph_items .= RRD_NL . 'SHIFT:' . $data_source_name . ':' . floatval($graph_item['value']);
					}

					break;
				case GRAPH_ITEM_TYPE_STACK:
					$text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id] != '' ? str_pad($graph_variables['text_format'][$graph_item_id], $pad_number) : ''));

					$txt_graph_items .= 'AREA:' . $data_source_name . $graph_item_color_code . ':' . cacti_escapeshellarg($text_format . $hardreturn[$graph_item_id]) . ':STACK';

					if ($graph_item['shift'] == CHECKED && $graph_item['value'] > 0) {      // create a SHIFT statement
						$txt_graph_items .= RRD_NL . 'SHIFT:' . $data_source_name . ':' . floatval($graph_item['value']);
					}

					break;
				case GRAPH_ITEM_TYPE_LINE1:
				case GRAPH_ITEM_TYPE_LINE2:
				case GRAPH_ITEM_TYPE_LINE3:
					$text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id] != '' ? str_pad($graph_variables['text_format'][$graph_item_id], $pad_number) : ''));

					$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . $graph_item_color_code . ':' . cacti_escapeshellarg($text_format . $hardreturn[$graph_item_id]) . $dash;

					if ($graph_item['shift'] == CHECKED && $graph_item['value'] > 0) {      // create a SHIFT statement
						$txt_graph_items .= RRD_NL . 'SHIFT:' . $data_source_name . ':' . floatval($graph_item['value']);
					}

					break;
				case GRAPH_ITEM_TYPE_LINESTACK:
					$text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id] != '' ? str_pad($graph_variables['text_format'][$graph_item_id], $pad_number) : ''));

					$txt_graph_items .= 'LINE' . $graph_item['line_width'] . ':' . $data_source_name . $graph_item_color_code . ':' . cacti_escapeshellarg($text_format . $hardreturn[$graph_item_id]) . ':STACK' . $dash;

					if ($graph_item['shift'] == CHECKED && $graph_item['value'] > 0) {      // create a SHIFT statement
						$txt_graph_items .= RRD_NL . 'SHIFT:' . $data_source_name . ':' . floatval($graph_item['value']);
					}

					break;
				case GRAPH_ITEM_TYPE_TIC:
					$_fraction = (empty($graph_item['graph_type_id']) ? '' : rrd_graph_item_tick_fraction($graph_item['value']));
					$_legend   = ':' . cacti_escapeshellarg(rrdtool_escape_string(html_escape(rrd_graph_item_tick_legend($graph_variables['text_format'][$graph_item_id], get_rrdtool_version()))) . $hardreturn[$graph_item_id]);
					$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $data_source_name . $graph_item_color_code . $_fraction . $_legend;

					break;
				case GRAPH_ITEM_TYPE_HRULE:
					// the variables are already replaced; if this does not return a number, rrdtool will FAIL!
					$substitute = strip_alpha($graph_variables['value'][$graph_item_id]);

					$text_format = rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id]));

					// don't break rrdtool if the strip_alpha() returns false
					if ($substitute !== false) {
						$graph_variables['value'][$graph_item_id] = $substitute;
					} else {
						$graph_variables['value'][$graph_item_id] = '0';
					}

					$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $graph_variables['value'][$graph_item_id] . $graph_item_color_code . ':' . cacti_escapeshellarg($text_format . $hardreturn[$graph_item_id]) . '' . $dash;

					break;
				case GRAPH_ITEM_TYPE_VRULE:
					/* a time needs numeric hours and minutes; any further fields are ignored, and anything else would break the arithmetic below */
					$value_array = explode(':', (string) $graph_item['value']);

					if (cacti_sizeof($value_array) > 1 && is_numeric(trim($value_array[0])) && is_numeric(trim($value_array[1]))) {
						if ($value_array[0] < 0) {
							$value = date('U') - (-3600 * $value_array[0]) - 60 * $value_array[1];
						} else {
							$value = date('U', mktime($value_array[0],$value_array[1],0));
						}

						$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $value . $graph_item_color_code . ':' . cacti_escapeshellarg(rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id])) . $hardreturn[$graph_item_id]) . $dash;
					} elseif (is_numeric($graph_item['value'])) {
						$value = $graph_item['value'];

						$txt_graph_items .= $graph_item_types[$graph_item['graph_type_id']] . ':' . $value . $graph_item_color_code . ':' . cacti_escapeshellarg(rrdtool_escape_string(html_escape($graph_variables['text_format'][$graph_item_id])) . $hardreturn[$graph_item_id]) . $dash;
					}

					break;
				default:
					$need_rrd_nl = false;
				}
			} else {
				/* rrdtool xport only accepts DEF/CDEF references; a VDEF backed
				 * item would emit XPORT:vdefNN and fail the whole command */
				if ($graph_item['vdef_id'] == '0' && preg_match('/^(AREA|AREA:STACK|LINE[123]|STACK)$/', $graph_item_types[$graph_item['graph_type_id']])) {
					/* give all export items a name */
					if (trim($graph_variables['text_format'][$graph_item_id]) == '') {
						$legend_name = 'col' . $j . '-' . $data_source_name;
					} else {
						$legend_name = $graph_variables['text_format'][$graph_item_id];
					}
					$stacked_columns['col' . $j] = ($graph_item_types[$graph_item['graph_type_id']] == 'STACK') ? 1 : 0;
					$j++;

					/* RRDtool embeds this field verbatim in its XML response. */
					$column                 = 'col' . (cacti_count($xport_legends) + 1);
					$xport_legends[$column] = $legend_name;
					$txt_graph_items       .= 'XPORT:' . cacti_escapeshellarg($data_source_name) . ':' . $column;
				} else {
					$need_rrd_nl = false;
				}
			}

			$i++;

			if (($i < cacti_sizeof($graph_items)) && ($need_rrd_nl)) {
				$txt_graph_items .= RRD_NL;
			}
		}
	}

	if (!isset($graph_data_array['export_csv']) || $graph_data_array['export_csv'] != true) {
		$graph_array = api_plugin_hook_function('rrd_graph_graph_options', array('graph_opts' => $graph_opts, 'graph_defs' => $graph_defs, 'txt_graph_items' => $txt_graph_items, 'graph_id' => $local_graph_id, 'start' => $graph_start, 'end' => $graph_end));

        $graph_array = add_business_hours($graph_array);

		if (!empty($graph_array)) {
			$graph_defs = $graph_array['graph_defs'];
			$txt_graph_items = $graph_array['txt_graph_items'];
			$graph_opts = $graph_array['graph_opts'];
		}

		/* either print out the source or pass the source onto rrdtool to get us a nice PNG */
		if (isset($graph_data_array['print_source'])) {
			$source_command_line = read_config_option('path_rrdtool') . ' graph ' . $graph_opts . $graph_defs . $txt_graph_items;
			$source_command_line_lengths = strlen(str_replace("\\\n", ' ', $source_command_line));
			print '<pre>' . wordwrap(html_escape($source_command_line), 160, PHP_EOL, true) . '</pre>';
			print '<span class="textInfo">' . 'RRDtool Command lengths = ' . $source_command_line_lengths . ' characters.</span><br>';
			if ( $config['cacti_server_os'] == 'win32' && $source_command_line_lengths > 8191 ) {
				print '<pre>' . 'Warning: The Cacti OS is Windows system, RRDtool Command lengths should not exceed 8191 characters.' . '</pre>';
			}
		} else {
			if (isset($graph_data_array['graphv'])) {
				$graph = 'graphv';
			} else {
				$graph = 'graph';
			}

			if (isset($graph_data_array['get_error'])) {
				return rrdtool_execute("graph $graph_opts$graph_defs$txt_graph_items", false, RRDTOOL_OUTPUT_STDERR);
			} elseif (isset($graph_data_array['export'])) {
				rrdtool_execute("graph $graph_opts$graph_defs$txt_graph_items", false, RRDTOOL_OUTPUT_NULL, $rrdtool_pipe);

				return 0;
			} elseif (isset($graph_data_array['export_realtime'])) {
				$output_flag = RRDTOOL_OUTPUT_GRAPH_DATA;
				$output = rrdtool_execute("graph $graph_opts$graph_defs$txt_graph_items", false, $output_flag, $rrdtool_pipe);

				if ($fp = fopen($graph_data_array['export_realtime'], 'w')) {
					fwrite($fp, $output, strlen($output));
					fclose($fp);
					chmod($graph_data_array['export_realtime'], 0644);
				}

				return $output;
			} else {
				$graph_data_array = boost_prep_graph_array($graph_data_array);

				if (!isset($graph_data_array['output_flag'])) {
					$output_flag = RRDTOOL_OUTPUT_GRAPH_DATA;
				} else {
					$output_flag = $graph_data_array['output_flag'];
				}

				$output = rrdtool_execute("$graph $graph_opts$graph_defs$txt_graph_items", false, $output_flag, $rrdtool_pipe);

				boost_graph_set_file($output, $local_graph_id, $rra_id);

				return $output;
			}
		}
	} else {
		$output_flag = RRDTOOL_OUTPUT_STDOUT;

		$xport_array = rrdxport2array(rrdtool_execute("xport $graph_opts$graph_defs$txt_graph_items", false, $output_flag, $rrdtool_pipe));

		if (!isset($xport_array['meta'])) {
			$xport_start = $graph_start < 0 ? time() + $graph_start : $graph_start;
			$xport_end   = $graph_end < 0 ? time() + $graph_end : $graph_end;

			return array(
				'meta' => array(
					'start'           => $xport_start,
					'end'             => $xport_end,
					'step'            => max(1, (int) $rra_seconds),
					'rows'            => 0,
					'columns'         => 0,
					'legend'          => array(),
					'stacked_columns' => $stacked_columns,
					'title_cache'     => $graph['title_cache'],
					'vertical_label'  => $graph['vertical_label'],
					'local_graph_id'  => $local_graph_id,
					'host_id'         => $graph['host_id'],
				),
				'data' => array(),
			);
		}

		if (isset($xport_array['meta']['legend'])) {
			$xport_array['meta']['legend'] = array_intersect_key($xport_legends, $xport_array['meta']['legend']);
		}

		/* add host and graph information */
		$xport_array['meta']['stacked_columns']= $stacked_columns;
		$xport_array['meta']['title_cache']    = $graph['title_cache'];
		$xport_array['meta']['vertical_label'] = $graph['vertical_label'];
		$xport_array['meta']['local_graph_id'] = $local_graph_id;
		$xport_array['meta']['host_id']        = $graph['host_id'];

		return $xport_array;
	}
}

/**
 * Escapes a text for RRDtool graph arguments. Used as part of Cacti's lib functionality.
 *
 * RRDtool reads a backslash in front of a colon as an escaped colon and has no escape for the
 * backslash itself. A final one would join the text to the option after it, so it is written as
 * a character reference, which the Pango markup parser turns back into a backslash.
 *
 * @param string $text The text, already escaped for markup.
 * @param bool $ignore_percent Keep percent signs as they are.
 *
 * @return string The escaped text.
 */
function rrdtool_escape_string($text, $ignore_percent = true) {
	$text = preg_replace('/\\\\(\s*)$/D', '&#92;$1', (string) $text);

	if ($ignore_percent) {
		return str_replace(array('"', ':'), array('\"', '\:'), $text);
	} else {
		return str_replace(array('"', ':', '%'), array('\"', '\:', '%%'), $text);
	}
}

/**
 * Escapes the text in front of a GPRINT preset. RRDtool accepts one conversion per GPRINT, so a
 * percent sign in the text is literal when the preset supplies the conversion. A percent sign that
 * is already doubled stays as it is.
 *
 * @param string $text The text, already escaped for markup.
 * @param string $gprint_text The GPRINT preset that follows the text.
 *
 * @return string The escaped text.
 */
function rrdtool_escape_gprint_text($text, $gprint_text) {
	/* %% is a literal and %s is only the unit, so neither supplies the value.  In a time format
	   %s and %S are the time. */
	$units = preg_match('/:(?:val)?strf(?:time|duration)\z/', (string) $gprint_text) === 1 ? array('%%') : array('%%', '%s', '%S');

	if (strpos(str_replace($units, '', (string) $gprint_text), '%') !== false) {
		$text = str_replace(array('%%', '%'), array('%', '%%'), (string) $text);
	}

	return rrdtool_escape_string($text);
}

/**
 * Returns a graph item text alignment when it is one RRDtool's TEXTALIGN accepts. The value is
 * appended to the command as it is, so one that arrived by import is checked here too. Used as
 * part of Cacti's lib functionality.
 *
 * @param mixed $textalign The stored text alignment.
 *
 * @return string The alignment keyword, or an empty string.
 */
function rrd_graph_item_textalign($textalign) {
	$textalign = is_scalar($textalign) ? trim((string) $textalign) : '';

	if (in_array($textalign, array(RRD_ALIGN_LEFT, RRD_ALIGN_RIGHT, RRD_ALIGN_JUSTIFIED, RRD_ALIGN_CENTER), true)) {
		return $textalign;
	}

	return '';
}

/**
 * Returns the ':fraction' field of a TICK graph item. A blank or non-numeric value falls back to
 * RRDtool's documented default of 0.1, because RRDtool 1.7 rejects an empty fraction field and a
 * float cast would draw zero-length ticks.
 *
 * @param mixed $value The stored graph item value.
 *
 * @return string The fraction field, including its leading colon.
 */
function rrd_graph_item_tick_fraction($value) {
	if (is_numeric($value)) {
		return ':' . floatval($value);
	}

	return ':0.1';
}

/**
 * Returns the legend of a TICK graph item. RRDtool indents LINE, AREA, STACK and rule legends by
 * two spaces to make room for the coloured legend box, but before 1.10 it did not do this for
 * TICK, so the box covers the first character. Indent the legend for those releases instead.
 *
 * @param mixed  $legend  The TICK item's legend text.
 * @param string $version The configured RRDtool version.
 *
 * @return string The legend to pass to RRDtool.
 */
function rrd_graph_item_tick_legend($legend, $version) {
	$legend = (string) $legend;

	if ($legend == '') {
		return $legend;
	}

	return version_compare($version, '1.10.0', '<') ? '  ' . $legend : $legend;
}

/**
 * Handles the rrdtool function xport. Used as part of Cacti's lib functionality.
 *
 * @param int $local_graph_id The local graph ID.
 * @param int $rra_id The RRA ID.
 * @param array $xport_data_array The xport data array.
 * @param mixed &$xport_meta The xport meta.
 * @param int $user The user.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function rrdtool_function_xport($local_graph_id, $rra_id, $xport_data_array, &$xport_meta, $user = 0) {
	return rrdtool_function_graph($local_graph_id, $rra_id, $xport_data_array, null, $xport_meta, $user);
}

/**
 * Handles the rrdtool function format graph date. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$graph_data_array The graph data array.
 *
 * @return string The resulting string.
 */
function rrdtool_function_format_graph_date(&$graph_data_array) {
	global $datechar;

	$graph_legend = '';
	/* setup date format */
	$date_fmt = read_user_setting('default_date_format',read_config_option('default_date_format'));
	$dateCharSetting = read_user_setting('default_datechar',read_config_option('default_datechar'));
	$datecharacter = $datechar[$dateCharSetting];

	switch ($date_fmt) {
		case GD_MO_D_Y:
			$graph_date = 'm' . $datecharacter . 'd' . $datecharacter . 'Y H:i:s';
			break;
		case GD_MN_D_Y:
			$graph_date = 'M' . $datecharacter . 'd' . $datecharacter . 'Y H:i:s';
			break;
		case GD_D_MO_Y:
			$graph_date = 'd' . $datecharacter . 'm' . $datecharacter . 'Y H:i:s';
			break;
		case GD_D_MN_Y:
			$graph_date = 'd' . $datecharacter . 'M' . $datecharacter . 'Y H:i:s';
			break;
		case GD_Y_MO_D:
			$graph_date = 'Y' . $datecharacter . 'm' . $datecharacter . 'd H:i:s';
			break;
		case GD_Y_MN_D:
			$graph_date = 'Y' . $datecharacter . 'M' . $datecharacter . 'd H:i:s';
			break;
		default:
			$graph_date = 'Y' . $datecharacter . 'm' . $datecharacter . 'd H:i:s';
			break;
	}

	/* display the timespan for zoomed graphs */
	if ((isset($graph_data_array['graph_start'])) && (isset($graph_data_array['graph_end']))) {
		if (($graph_data_array['graph_start'] < 0) && ($graph_data_array['graph_end'] < 0)) {
			$graph_legend = 'COMMENT:"From ' . str_replace(':', '\:', date($graph_date, time() + $graph_data_array['graph_start'])) . ' To ' . str_replace(':', '\:', date($graph_date, time() + $graph_data_array['graph_end'])) . '\\c"' . RRD_NL . 'COMMENT:"  \\n"' . RRD_NL;
		} elseif (($graph_data_array['graph_start'] >= 0) && ($graph_data_array['graph_end'] >= 0)) {
			$graph_legend = 'COMMENT:"From ' . str_replace(':', '\:', date($graph_date, $graph_data_array['graph_start'])) . ' To ' . str_replace(':', '\:', date($graph_date, $graph_data_array['graph_end'])) . '\\c"' . RRD_NL . 'COMMENT:"  \\n"' . RRD_NL;
		}
	}

	return $graph_legend;
}

/**
 * Handles the rrdtool function theme font options. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$graph_data_array The graph data array.
 *
 * @return string The resulting string.
 */
function rrdtool_function_theme_font_options(&$graph_data_array) {
	global $config;

	/* implement theme colors */
	$graph_opts = '';
	$themefonts = array();
	$themecolors = 'rrdcolors';
	$themeborder = 'rrdborder';


	if (isset($graph_data_array['graph_theme'])) {
		$theme = cacti_validate_theme($graph_data_array['graph_theme']);
	} else {
		$theme = cacti_validate_theme(get_selected_theme());
	}

	$rrdtheme = $config['base_path'] . '/include/themes/' . $theme . '/rrdtheme.php';

	if (file_exists($rrdtheme) && is_readable($rrdtheme)) {
		$rrdversion = get_rrdtool_version();
		include($rrdtheme);

		if (isset($_COOKIE['CactiColorMode']) && in_array($_COOKIE['CactiColorMode'], array('dark', 'light', 'dark-dimmed'))) {
				$themecolors = 'rrdcolors_' . $_COOKIE['CactiColorMode'];
				$themeborder = 'rrdborder_' . $_COOKIE['CactiColorMode'];
				if (!isset($$themecolors) || !is_array($$themecolors)) {
					$themecolors = 'rrdcolors';
					$themeborder = 'rrdborder';
				}
		}

		if (isset($$themecolors) && is_array($$themecolors)) {
			foreach($$themecolors as $colortag => $color) {
				$graph_opts .= '--color ' . strtoupper($colortag) . '#' . strtoupper($color) . RRD_NL;
			}
		}

		if (isset($$themeborder) && cacti_version_compare($rrdversion,'1.4','>=')) {
			$graph_opts .= '--border ' . $$themeborder . RRD_NL;
		}

		if (isset($rrdfonts)) {
			$themefonts = $rrdfonts;
		}
	}

	/* title fonts */
	$graph_opts .= rrdtool_function_set_font('title', ((!empty($graph_data_array['graph_nolegend'])) ? $graph_data_array['graph_nolegend'] : ''), $themefonts);

	/* axis fonts */
	$graph_opts .= rrdtool_function_set_font('axis', '', $themefonts);

	/* legend fonts */
	$graph_opts .= rrdtool_function_set_font('legend', '', $themefonts);

	/* unit fonts */
	$graph_opts .= rrdtool_function_set_font('unit', '', $themefonts);

	/* watermark fonts */
	if (isset($rrdversion) && cacti_version_compare($rrdversion,'1.3','>')) {
		$graph_opts .= rrdtool_function_set_font('watermark', '', $themefonts);
	}

	return $graph_opts;
}

/**
 * Handles the rrdtool set font. Used as part of Cacti's lib functionality.
 *
 * @param string $type The type.
 * @param string $no_legend The no legend.
 * @param array $themefonts The themefonts.
 *
 * @return string The resulting string.
 */
function rrdtool_set_font($type, $no_legend = '', $themefonts = array()) {
	return rrdtool_function_set_font($type, $no_legend, $themefonts);
}

/**
 * Handles the rrdtool function set font. Used as part of Cacti's lib functionality.
 *
 * @param string $type The type.
 * @param string $no_legend The no legend.
 * @param array $themefonts The themefonts.
 *
 * @return string The resulting string.
 */
function rrdtool_function_set_font($type, $no_legend, $themefonts) {
	global $config;

	if (read_config_option('font_method') == 0) {
		if (read_user_setting('custom_fonts') == 'on') {
			$font = read_user_setting($type . '_font');
			$size = read_user_setting($type . '_size');
		} else {
			$font = read_config_option($type . '_font');
			$size = read_config_option($type . '_size');
		}
	} elseif (isset($themefonts[$type]['font']) && isset($themefonts[$type]['size'])) {
		$font = $themefonts[$type]['font'];
		$size = $themefonts[$type]['size'];
	} else {
		return;
	}

	/* font files live on the Cacti server, not on the RRDtool Proxy Server, which also rejects
	 * file paths in options; keep the size and let the proxy use its default font. Graphs that
	 * are forced to render locally, such as real-time graphs, keep their font */
	$proxy_storage = read_config_option('storage_location') && !(isset($config['force_storage_location_local']) && $config['force_storage_location_local'] === true);

	if ($font != '' && $proxy_storage && preg_match('~[/\\\\]~', $font)) {
		$font = '';
	}

	if ($font != '') {
		/* verifying all possible pango font params is too complex to be tested here
		 * so we only escape the font
		 */
		$font = cacti_escapeshellarg($font);
	}

	if (!is_numeric($size) || $size <= 4) {
		$size = ($type == 'title') ? 12 : 8;
	}

	if ($type == 'title' && !empty($no_legend)) {
		$size = $size * .70;
	}

	return '--font ' . strtoupper($type) . ':' . floatval($size) . ':' . $font . RRD_NL;
}

/**
 * Handles the RRD substitute host query data. Used as part of Cacti's lib functionality.
 *
 * @param string $txt_graph_item The txt graph item.
 * @param array $graph The graph.
 * @param array $graph_item The graph item.
 *
 * @return string The resulting string.
 */
function rrd_substitute_host_query_data($txt_graph_item, $graph, $graph_item) {
	/* replace host variables in graph elements */
	$host_id = 0;

	if (!preg_match('/(\|query_|\|host_|\|input_)/', $txt_graph_item)) {
		return $txt_graph_item;
	}

	$txt_graph_item = strip_credential_variables($txt_graph_item);

	if (empty($graph['host_id'])) {
		/* if graph has no associated host determine host_id from graph item data source */
		if (isset($graph_item['local_data_id']) && !empty($graph_item['local_data_id'])) {
			$host_id = db_fetch_cell_prepared('SELECT host_id
				FROM data_local
				WHERE id = ?',
				array($graph_item['local_data_id']));
		}
	} else {
		$host_id = $graph['host_id'];
	}

	$txt_graph_item = substitute_host_data($txt_graph_item, '|', '|', $host_id);

	/* replace query variables in graph elements */
	if (strpos($txt_graph_item, '|query_') !== false) {
		if (isset($graph_item['snmp_query_id'])) {
			$txt_graph_item = substitute_snmp_query_data($txt_graph_item, $host_id, $graph_item['snmp_query_id'], $graph_item['snmp_index'], 0, true);
		} else if (isset($graph['snmp_query_id'])) {
			$txt_graph_item = substitute_snmp_query_data($txt_graph_item, $host_id, $graph['snmp_query_id'], $graph['snmp_index'], 0, true);
		}
	}

	/* replace query variables in graph elements */
	if (strpos($txt_graph_item, '|input_') !== false && isset($graph_item['local_data_id'])) {
		return substitute_data_input_data($txt_graph_item, $graph, $graph_item['local_data_id'], 0, true);
	} else {
		return $txt_graph_item;
	}
}

/**
 * Handles the rrdtool function get resstep. Used as part of Cacti's lib functionality.
 *
 * @param mixed $local_data_ids The local data IDS.
 * @param int $graph_start The graph start.
 * @param int $graph_end The graph end.
 * @param string $type The type.
 *
 * @return int The resulting integer value.
 */
function rrdtool_function_get_resstep($local_data_ids, $graph_start, $graph_end, $type = 'res') {
	if (!is_array($local_data_ids)) {
		$local_data_ids = array($local_data_ids);
	}

	$time = time();

	if ($graph_start < 0) {
		$graph_start = $time + $graph_start;
	}

	if ($graph_end < 0) {
		$graph_end = $time + $graph_end;
	}

	if (cacti_sizeof($local_data_ids)) {
		foreach($local_data_ids as $local_data_id) {
			$data_source_info = db_fetch_assoc_prepared('SELECT dsp.step, dspr.steps, dspr.rows, dspr.timespan
				FROM data_source_profiles AS dsp
				INNER JOIN data_source_profiles_rra AS dspr
				ON dspr.data_source_profile_id=dsp.id
				INNER JOIN data_template_data AS dtd
				ON dtd.data_source_profile_id=dsp.id
				WHERE dtd.local_data_id = ?
				ORDER BY step, steps ASC',
				array($local_data_id));

			if (cacti_sizeof($data_source_info)) {
				foreach($data_source_info as $resolution) {
					if ($graph_start > ($time - ($resolution['step'] * $resolution['steps'] * $resolution['rows']))) {
						if ($type == 'res') {
							return $resolution['step'] * $resolution['steps'];
						} else {
							return $resolution['step'];
						}
					}
				}
			}
		}
	}

	return 0;
}

/**
 * Given a data source path check either the local file system of the rrdtool proxy to see if the
 * data source path exists. Used as part of Cacti's lib functionality.
 *
 * @param string $data_source_path The data source rrdfile path.
 * @param mixed $rrdtool_pipe The rrdtool pipe if available.
 *
 * @return bool A boolean to tell if the file exists.
 */
function rrdtool_file_exists($data_source_path, $rrdtool_pipe = null) {
	if (!cacti_rrdtool_valid_path($data_source_path)) {
		return false;
	}

	if (read_config_option('storage_location')) {
		if (!rrdtool_execute_path_command('file_exists', $data_source_path, '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER')) {
			return false;
		}
	} elseif (!file_exists($data_source_path)) {
		return false;
	}

	return true;
}

/**
 * Build a validated RRDtool command with a path argument. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $command RRDtool command verb.
 * @param string $path RRDtool file or directory path.
 * @param string $suffix Optional validated command suffix.
 *
 * @return string|bool RRDtool command string or false when unsafe.
 */
function rrdtool_build_path_command($command, $path, $suffix = '') {
	if (!is_string($command) || preg_match('/^[A-Za-z0-9_-]+$/', $command) !== 1 || !cacti_rrdtool_valid_path_token($path) || cacti_has_control_chars($suffix)) {
		return false;
	}

	return trim($command . ' ' . $path . ($suffix !== '' ? ' ' . $suffix : ''));
}

/**
 * Execute a validated RRDtool command with a path argument. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $command RRDtool command verb.
 * @param string $path RRDtool file or directory path.
 * @param string $suffix Optional validated command suffix.
 * @param bool $log_to_stdout Whether to log to stdout.
 * @param int $output_flag RRDtool output flag.
 * @param mixed $rrdtool_pipe RRDtool pipe.
 * @param string $logopt Log facility.
 *
 * @return mixed RRDtool output or false when validation fails.
 */
function rrdtool_execute_path_command($command, $path, $suffix = '', $log_to_stdout = false, $output_flag = RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe = false, $logopt = 'WEBLOG') {
	$cmd_line = rrdtool_build_path_command($command, $path, $suffix);

	if ($cmd_line === false) {
		return false;
	}

	return rrdtool_execute($cmd_line, $log_to_stdout, $output_flag, $rrdtool_pipe, $logopt);
}

/**
 * Execute a validated RRDtool restore command. Used as part of Cacti's lib functionality.
 *
 * @param string $xml_file XML dump path.
 * @param string $rrd_file RRD output path.
 * @param bool $log_to_stdout Whether to log to stdout.
 * @param int $output_flag RRDtool output flag.
 * @param mixed $rrdtool_pipe RRDtool pipe.
 * @param string $logopt Log facility.
 *
 * @return mixed RRDtool output or false when validation fails.
 */
function rrdtool_execute_restore_command($xml_file, $rrd_file, $log_to_stdout = false, $output_flag = RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe = false, $logopt = 'WEBLOG') {
	if (!cacti_rrdtool_valid_path_token($xml_file) || !cacti_rrdtool_valid_path_token($rrd_file)) {
		return false;
	}

	return rrdtool_execute("restore -f $xml_file $rrd_file", $log_to_stdout, $output_flag, $rrdtool_pipe, $logopt);
}

/**
 * Given a data source id, return rrdtool info array. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id Data source id.
 *
 * @return array An array containing all data from rrdtool info command.
 */
function rrdtool_function_info($local_data_id) {
	/* Get the path to rrdtool file */
	$data_source_path = get_data_source_path($local_data_id, true);

	// Execute rrdtool info command
	$output = rrdtool_execute_path_command('info', $data_source_path, '', false, RRDTOOL_OUTPUT_STDOUT);

	/* an RRDfile that RRDtool cannot read has no information, not an empty set of Data Sources */
	if ($output == '' || strpos(ltrim($output), 'ERROR:') === 0) {
		return false;
	}

	/* Hack for i18n: some locales emit a decimal comma in numeric values.
	   Only normalize the value to the right of '= ' when it is numeric so we
	   don't corrupt commas inside DS names, cf strings or filenames. */
	if (strpos($output, ',') !== false) {
		$output = preg_replace_callback('/^(\s*\S+ = )("?)(-?[0-9]+,[0-9]+(?:e[+-]?[0-9]+)?)("?)$/mi', function($matches) {
			return $matches[1] . $matches[2] . str_replace(',', '.', $matches[3]) . $matches[4];
		}, $output);
	}

	/* Parse the output */
	$matches  = array();
	$rrd_info = array('rra' => array(), 'ds' => array());
	$output   = explode("\n", $output);

	foreach ($output as $line) {
		$line = trim($line);
		if (preg_match('/^ds\[(\S+)\]\.(\S+) = (\S+)$/', $line, $matches)) {
			$rrd_info['ds'][$matches[1]][$matches[2]] = trim($matches[3], '"');
		} elseif (preg_match('/^rra\[(\S+)\]\.(\S+)\[(\S+)\]\.(\S+) = (\S+)$/', $line, $matches)) {
			$rrd_info['rra'][$matches[1]][$matches[2]][$matches[3]][$matches[4]] = trim($matches[5], '"');
		} elseif (preg_match('/^rra\[(\S+)\]\.(\S+) = (\S+)$/', $line, $matches)) {
			$rrd_info['rra'][$matches[1]][$matches[2]] = trim($matches[3], '"');
		} elseif (preg_match("/^(\S+) = \"(\S+)\"$/", $line, $matches)) {
			$rrd_info[$matches[1]] = trim($matches[2], '"');
		} elseif (preg_match('/^(\S+) = (\S+)$/', $line, $matches)) {
			$rrd_info[$matches[1]] = trim($matches[2], '"');
		}
	}

	$output = '';
	$matches = array();

	/* Return parsed values */
	return $rrd_info;
}

/**
 * Handles the rrdtool function info from DS. Used as part of Cacti's lib functionality.
 *
 * @param int $data_source_id The data source ID.
 *
 * @return array An array of results.
 */
function rrdtool_function_info_from_ds($data_source_id) {
	global $data_source_types, $consolidation_functions;

	/* construct the skeleton of the info array */
	$info_array['rra']      = array();
	$info_array['ds']       = array();
	$info_array['step']     = 0;
	$info_array['filename'] = clean_up_path(get_data_source_path($data_source_id, true));

	/* get cacti header information for given data source id */
	$cacti_header_array = db_fetch_row_prepared('SELECT
		local_data_template_data_id, rrd_step, data_source_profile_id
		FROM data_template_data
		WHERE local_data_id = ?',
		array($data_source_id));

	$data_template_id = db_fetch_cell_prepared('SELECT data_template_id
		FROM data_local
		WHERE id = ?',
		array($data_source_id));

	/* get cacti DS information */
	if ($data_template_id > 0) {
		$cacti_ds_array = db_fetch_assoc_prepared('SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.data_source_type_id,
			dtr.rrd_heartbeat, dtr.rrd_maximum, dtr.rrd_minimum
			FROM data_template_rrd AS dtr
			INNER JOIN graph_templates_item AS gti
			ON dtr.id = gti.task_item_id
			WHERE local_data_id = ?',
			array($data_source_id));
	} else {
		$cacti_ds_array = db_fetch_assoc_prepared('SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.data_source_type_id,
			dtr.rrd_heartbeat, dtr.rrd_maximum, dtr.rrd_minimum
			FROM data_template_rrd AS dtr
			WHERE local_data_id = ?',
			array($data_source_id));
	}

	if (cacti_sizeof($cacti_header_array) && cacti_sizeof($cacti_ds_array)) {
		$info_array['step'] = $cacti_header_array['rrd_step'];

		/* get cacti RRA information */
		$cacti_rra_array = db_fetch_assoc_prepared('SELECT
			dspc.consolidation_function_id AS cf,
			dsp.x_files_factor AS xff,
			dsp.heartbeat,
			dspr.steps AS steps,
			dspr.rows AS `rows`
			FROM data_source_profiles AS dsp
			INNER JOIN data_source_profiles_cf AS dspc
			ON dsp.id = dspc.data_source_profile_id
			INNER JOIN data_source_profiles_rra AS dspr
			ON dsp.id = dspr.data_source_profile_id
			WHERE dsp.id = ?
			ORDER BY dspc.consolidation_function_id, dspr.steps',
			array($cacti_header_array['data_source_profile_id']));

		/* get the data source information */
		$data_local = db_fetch_row_prepared('SELECT host_id, snmp_query_id, snmp_index
			FROM data_local
			WHERE id = ?',
			array($data_source_id));

		/* get the speed just in case we have replacement data */
		$speed = rrdtool_function_interface_speed($data_local);

		/* complete the 'ds' component of the info array */
		foreach($cacti_ds_array as $index => $ds) {
			$info_array['ds'][$ds['data_source_name']]['index'] = $index;
			$info_array['ds'][$ds['data_source_name']]['type']  = $data_source_types[$ds['data_source_type_id']];
			$info_array['ds'][$ds['data_source_name']]['min']   = $ds['rrd_minimum'];

			if ($ds['rrd_maximum'] == '|query_ifSpeed|' || $ds['rrd_maximum'] == '|query_ifHighSpeed|') {
				$info_array['ds'][$ds['data_source_name']]['max'] = $speed;
			} else {
				$info_array['ds'][$ds['data_source_name']]['max'] = $ds['rrd_maximum'];
			}

			$info_array['ds'][$ds['data_source_name']]['minimal_heartbeat'] = $ds['rrd_heartbeat'];
		}

		/* complete the 'rra' component of the info array */
		if (cacti_sizeof($cacti_rra_array)) {
			foreach($cacti_rra_array as $index => $rra) {
				foreach($cacti_ds_array as $ds) {
					$info_array['rra'][$index]['cf']    = $consolidation_functions[$rra['cf']];
					$info_array['rra'][$index]['rows']  = $rra['rows'];
					$info_array['rra'][$index]['xff']   = $rra['xff'];
					$info_array['rra'][$index]['steps'] = $rra['steps'];
				}
			}

			return $info_array;
		} else {
			return array();
		}
	} else {
		return array();
	}
}

/**
 * Rrdtool_function_contains_cf verifies if the RRDfile contains the 'MAX' consolidation function.
 * Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The id of the data source.
 * @param int $cf The consolidation function to search for.
 *
 * @return bool True or false depending on the result.
 */
function rrdtool_function_contains_cf($local_data_id, $cf) {
	$info = rrdtool_function_info($local_data_id);

	if (cacti_sizeof($info)) {
		if (isset($info['rra'])) {
			foreach($info['rra'] as $ds) {
				if ($ds['cf'] == $cf) {
					return true;
				}
			}
		}
	}

	return false;
}

/**
 * Build an rrdtool 'tune' DS specification used to add a data source that the Graph requires but
 * that is missing from the RRDfile.  A non-numeric minimum or maximum falls back to 'U', and a 0/0
 * range becomes 0:U since RRDtool requires the maximum to exceed the minimum.  Adding a data source
 * with 'tune' requires RRDtool 1.5 or above. Used as part of Cacti's lib functionality.
 *
 * @param string $ds_name The data source name.
 * @param string $type The RRDtool data source type.
 * @param mixed $heartbeat The minimal heartbeat for the data source.
 * @param mixed $min The minimum acceptable value or 'U'.
 * @param mixed $max The maximum acceptable value or 'U'.
 *
 * @return string The 'DS:name:type:heartbeat:min:max' specification.
 */
function rrdtool_tune_ds_add_spec($ds_name, $type, $heartbeat, $min, $max) {
	$min = is_numeric($min) ? $min : 'U';
	$max = is_numeric($max) ? $max : 'U';

	if ($min !== 'U' && $max !== 'U' && (float) $min == 0 && (float) $max == 0) {
		$max = 'U';
	}

	return 'DS:' . $ds_name . ':' . $type . ':' . $heartbeat . ':' . $min . ':' . $max;
}

/**
 * Records a data source maximum that differs between the Cacti definition and the RRDfile into
 * the supplied diff array. The Cacti maximum is normalized the way rrdtool_function_create()
 * writes it, and an unresolved data query value is never compared. Used as part of Cacti's lib
 * functionality.
 *
 * @param array &$diff The diff array to populate, passed by reference.
 * @param string $filename The RRDfile path.
 * @param string $name The data source name.
 * @param array $cacti_ds The data source Cacti expects ('type', 'min' and 'max').
 * @param array $file_ds The data source in the RRDfile ('max').
 *
 * @return void No value is returned.
 */
function rrdtool_cacti_compare_max(&$diff, $filename, $name, $cacti_ds, $file_ds) {
	if (!isset($cacti_ds['max']) || !isset($file_ds['max'])) {
		return;
	}

	$max = trim((string) $cacti_ds['max']);
	$min = isset($cacti_ds['min']) ? $cacti_ds['min'] : 0;

	if ($max != 'U') {
		if (strpos($max, '|') !== false || ($max !== '' && !is_numeric($max))) {
			return;
		} elseif ((float) $max <= (float) $min) {
			$max = (in_array($cacti_ds['type'], array('GAUGE', 'ABSOLUTE'), true) ? 'U' : (float) $min + 1);
		}
	}

	$file_max = ($file_ds['max'] == 'NaN' || $file_ds['max'] == 'U') ? 'U' : $file_ds['max'];

	if ($max === 'U' || $file_max === 'U') {
		$differs = ($max !== $file_max);
	} else {
		$differs = abs((float) $max - (float) $file_max) > 1e-9 * max(1, abs((float) $max));
	}

	if ($differs) {
		$diff['ds'][$name]['max'] = __("RRD maximum for Data Source '%s' should be '%s'", $name, $max);
		$diff['tune'][] = $filename . ' ' . '--maximum ' . $name . ':' . $max;
	}
}

/**
 * Records data source count, add and remove recommendations between the Cacti definition and the
 * RRDfile into the supplied diff array.  Data sources the Graph requires but the RRDfile lacks are
 * added with 'DS:'; data sources the RRDfile carries but the Graph no longer requires are removed
 * with 'DEL:'. Used as part of Cacti's lib functionality.
 *
 * @param array &$diff The diff array to populate, passed by reference.
 * @param string $filename The RRDfile path.
 * @param array $cacti_ds The data sources Cacti expects, keyed by name.
 * @param array $file_ds The data sources present in the RRDfile, keyed by name.
 *
 * @return void No value is returned.
 */
function rrdtool_cacti_compare_ds(&$diff, $filename, $cacti_ds, $file_ds) {
	$cacti_count = cacti_sizeof($cacti_ds);
	$file_count  = cacti_sizeof($file_ds);

	if ($cacti_count > $file_count) {
		$diff['ds_count'] = __('The Graph requires %d Data Sources but the RRDfile only includes %d.  The missing Data Sources will be added.', $cacti_count, $file_count);
	} elseif ($cacti_count < $file_count) {
		$diff['ds_count'] = __('The Graph requires %d Data Sources but the RRDfile includes %d.  The extra Data Sources will be removed.', $cacti_count, $file_count);
	}

	foreach ($cacti_ds as $name => $ds) {
		if (!isset($file_ds[$name])) {
			$diff['ds'][$name]['error'] = __("Data Source '%s' is required by the Graph but is missing from the RRDfile and will be added", $name);
			$diff['tune'][] = $filename . ' ' . rrdtool_tune_ds_add_spec($name, $ds['type'], $ds['minimal_heartbeat'], $ds['min'], $ds['max']);
		}
	}

	foreach ($file_ds as $name => $ds) {
		if (!isset($cacti_ds[$name])) {
			$diff['ds'][$name]['error'] = __("Data Source '%s' is included in the RRDfile but is not required by the Graph and will be removed", $name);
			$diff['tune'][] = $filename . ' ' . 'DEL:' . $name;
		}
	}
}

/**
 * Compares cacti information to rrd file information. Used as part of Cacti's lib functionality.
 *
 * @param int $data_source_id The id of the data source.
 * @param mixed &$info Rrdtool info as an array.
 *
 * @return array Build like $info defining html class in case of error.
 */
function rrdtool_cacti_compare($data_source_id, &$info) {
	global $data_source_types, $consolidation_functions;

	/**
	 * This function will be passed the RRDtool info rrdfile output
	 * formatted as an array with multiple indexes.  They include:
	 *
	 * 'ds'  => An array of data source items including name, min/max, heartbeat, and type
	 * 'rra' => An array of consolidation functions, rows, xff and other misc data from
	 *          the RRDfile.
	 *
	 * The the $cacti_info array includes the same structure, but from the current database
	 * settings, which may differ from the original rrdfile that is on disk.
	 *
	 * Once we have these two pieces of information, we can do a comparison and provide some
	 * guidance as to how to correct the format of the RRDfile.  Some of the possible
	 * differences can result in what would effectively be missing data, so care must be taken
	 * when providing these recommendations.
	 */

	$cacti_info = rrdtool_function_info_from_ds($data_source_id);

	/* create an empty diff array to hold the differences */
	$diff = array();

	if (isset($cacti_info['step']) && isset($info['step']) && $cacti_info['step'] != $info['step']) {
		$diff['step'] = __("The required RRDfile step size is '%s' but observed step is '%s'", $cacti_info['step'], $info['step']);
	}

	/* -----------------------------------------------------------------------------------
	 * data source information
	 -----------------------------------------------------------------------------------*/
	if (cacti_sizeof($cacti_info) && cacti_sizeof($info)) {
		/* get the heartbeat from the profile */
		$profile_heartbeat = db_fetch_cell_prepared('SELECT heartbeat
			FROM data_source_profiles AS dsp
			INNER JOIN data_template_data AS dtd
			ON dsp.id = dtd.data_source_profile_id
			WHERE dtd.local_data_id = ?',
			array($data_source_id));

		$file_ds_before = isset($info['ds']) ? $info['ds'] : array();

		if (isset($cacti_info['ds']) && isset($info['ds'])) {
			foreach($cacti_info['ds'] as $data_source_name => $data_source) {
				/**
				 * This should be a rare case today where the RRDfile does not
				 * have the data source, but Cacti does.
				 */
				if (!isset($info['ds'][$data_source_name])) {
					/* cacti knows this ds, but the rrd file does not */
					$info['ds'][$data_source_name]['type'] = $data_source['type'];
					$info['ds'][$data_source_name]['minimal_heartbeat'] = $data_source['minimal_heartbeat'];
					$info['ds'][$data_source_name]['min'] = $data_source['min'];
					$info['ds'][$data_source_name]['max'] = $data_source['max'];
					$info['ds'][$data_source_name]['seen'] = true;

					continue;
				}

				/**
				 * Accommodate a Cacti bug where the heartbeat was not
				 * propagated.
				 */
				if ($data_source['minimal_heartbeat'] != $profile_heartbeat) {
					cacti_log(sprintf('NOTE: Incorrect Data Source heartbeat found and corrected for Local Data ID %s and Data Source \'%s\'', $data_source_id, $data_source_name), false, 'DSDEBUG');

					db_execute_prepared('UPDATE data_template_rrd
						SET rrd_heartbeat = ?
						WHERE local_data_id = ?
						AND data_source_name = ?',
						array($profile_heartbeat, $data_source_id, $data_source_name));

					$cacti_info['ds'][$data_source_name]['minimal_heartbeat'] = $profile_heartbeat;
				}

				/* verity that all data sources are seen */
				if (isset($info['ds'][$data_source_name])) {
					$info['ds'][$data_source_name]['seen'] = true;
				}

				/* RRDtool keeps no heartbeat, minimum or maximum for a COMPUTE Data Source, and tuning
				   them or converting to or from COMPUTE leaves an RRDfile it can no longer read */
				$compute = ($data_source['type'] == 'COMPUTE' || $info['ds'][$data_source_name]['type'] == 'COMPUTE');

				/* check the data source type */
				if ($data_source['type'] != $info['ds'][$data_source_name]['type']) {
					$diff['ds'][$data_source_name]['type'] = __("Type for Data Source '%s' should be '%s'", $data_source_name, $data_source['type']);

					if (!$compute) {
						$diff['tune'][] = $info['filename'] . ' ' . '--data-source-type ' . $data_source_name . ':' . $data_source['type'];
					}
				}

				if ($compute) {
					continue;
				}

				/* check the minimal heartbeat */
				if ($data_source['minimal_heartbeat'] != $info['ds'][$data_source_name]['minimal_heartbeat']) {
					$diff['ds'][$data_source_name]['minimal_heartbeat'] = __("Heartbeat for Data Source '%s' should be '%s'", $data_source_name, $data_source['minimal_heartbeat']);
					$diff['tune'][] = $info['filename'] . ' ' . '--heartbeat ' . $data_source_name . ':' . $data_source['minimal_heartbeat'];
				}

				/* check the minimums and maximums and correct for legacy behavior */
				if ($data_source['min'] != $info['ds'][$data_source_name]['min']) {
					if (($data_source['min'] == '0' || $data_source['max'] == 'U') && $info['ds'][$data_source_name]['min'] == 'NaN') {
						$info['ds'][$data_source_name]['min'] = 'U';
					}
				}

				if ($data_source['min'] != $info['ds'][$data_source_name]['min']) {
					$diff['ds'][$data_source_name]['min'] = __("RRD minimum for Data Source '%s' should be '%s'", $data_source_name, $data_source['min']);
					$diff['tune'][] = $info['filename'] . ' ' . '--minimum ' . $data_source_name . ':' . $data_source['min'];
				}

				rrdtool_cacti_compare_max($diff, $info['filename'], $data_source_name, $data_source, $info['ds'][$data_source_name]);
			}
		}

		rrdtool_cacti_compare_ds($diff, $info['filename'], isset($cacti_info['ds']) ? $cacti_info['ds'] : array(), $file_ds_before);

		if (isset($cacti_info['rra']) && isset($info['rra'])) {
			$resize = true; // assume a resize operation as long as no rra duplicates are found

			/* scan cacti rra information for duplicates of (CF, STEPS) */
			foreach($cacti_info['rra'] as $index => $rra) {
				$cf    = $rra['cf'];
				$steps = $rra['steps'];

				foreach($cacti_info['rra'] as $cacti_rra_id => $cacti_rra) {
					if ($cf == $cacti_rra['cf'] && $steps == $cacti_rra['steps'] && ($index != $cacti_rra_id)) {
						$diff['rra'][$index]['error']        = __("Cacti RRA '%s' has same CF/steps (%s, %s) as '%s'", $index, $cf, $steps, $cacti_rra_id);
						$diff['rra'][$cacti_rra_id]['error'] = __("Cacti RRA '%s' has same CF/steps (%s, %s) as '%s'", $cacti_rra_id, $cf, $steps, $index);
						$resize = false;
					}
				}
			}

			/* scan file rra information for duplicates of (CF, PDP_PER_ROWS) */
			foreach($info['rra'] as $index => $rra) {
				$cf    = $rra['cf'];
				$steps = $rra['pdp_per_row'];

				foreach($info['rra'] as $file_rra_id => $file_rra) {
					if (($cf == $file_rra['cf']) && ($steps == $file_rra['pdp_per_row']) && ($index != $file_rra_id)) {
						$diff['rra'][$index]['error']       = __("File RRA '%s' has same CF/steps (%s, %s) as '%s'", $index, $cf, $steps, $file_rra_id);
						$diff['rra'][$file_rra_id]['error'] = __("File RRA '%s' has same CF/steps (%s, %s) as '%s'", $file_rra_id, $cf, $steps, $index);

						$resize = false;
					}
				}
			}

			foreach($cacti_info['rra'] as $cacti_rra_id => $cacti_rra) {
				/**
				 * find matching rra info from rrd file
				 * do NOT assume, that rra sequence is kept ($cacti_rra_id != $file_rra_id may happen)!
				 * Match is assumed, if CF and STEPS/PDP_PER_ROW match; so go for it
				 */
				foreach ($info['rra'] as $file_rra_id => $file_rra) {
					/* in case of mismatch, $file_rra['pdp_per_row'] might not be defined */
					if (!isset($file_rra['pdp_per_row'])) {
						$file_rra['pdp_per_row'] = 0;
					}

					/* correct issue with older rrdtools */
					$file_rra['cf'] = trim($file_rra['cf'], '"');

					if ($cacti_rra['cf'] == $file_rra['cf'] && $cacti_rra['steps'] == $file_rra['pdp_per_row']) {
						if (isset($info['rra'][$file_rra_id]['seen'])) {
							continue;
						}

						/* mark both rra id's as seen to avoid printing them as non-matching */
						$info['rra'][$file_rra_id]['seen']        = true;
						$cacti_info['rra'][$cacti_rra_id]['seen'] = true;

						if ($cacti_rra['steps'] != $file_rra['pdp_per_row']) {
							$diff['rra'][$file_rra_id]['pdp_per_row_error'] = __("The pdp_per_row of '%s' is invalid for RRA '%s' should be '%s'.  Consider deleting and allowing Cacti to re-create RRDfile.", $file_rra['pdp_per_row'], $cacti_rra_id, $cacti_rra['steps']);
						}

						if ($cacti_rra['xff'] != $file_rra['xff']) {
							$diff['rra'][$file_rra_id]['xff'] = __("The XFF for Cacti RRA id is '%s' but should be '%s'", $cacti_rra_id, $cacti_rra['xff']);
						}

						if ($cacti_rra['rows'] != $file_rra['rows'] && $resize) {
							$diff['rra'][$file_rra_id]['rows'] = __("The number of rows for Cacti RRA id '%s' is incorrect.  The number of rows are '%s' but should be '%s'", $cacti_rra_id, $file_rra['rows'], $cacti_rra['rows']);
							if ($cacti_rra['rows'] > $file_rra['rows']) {
								$diff['resize'][] = $info['filename'] . ' ' . $cacti_rra_id . ' GROW ' . ($cacti_rra['rows'] - $file_rra['rows']);
							} else {
								$diff['resize'][] = $info['filename'] . ' ' . $cacti_rra_id . ' SHRINK ' . ($file_rra['rows'] - $cacti_rra['rows']);
							}
						}
					}
				}

				/* if cacti knows an rra that has no match, consider this as an error */
				if (!isset($cacti_info['rra'][$cacti_rra_id]['seen'])) {
					/* add to info array for printing, the index $cacti_rra_id has no real meaning */
					$info['rra']['cacti_' . $cacti_rra_id]['cf']    = $cacti_rra['cf'];
					$info['rra']['cacti_' . $cacti_rra_id]['steps'] = $cacti_rra['steps'];
					$info['rra']['cacti_' . $cacti_rra_id]['xff']   = $cacti_rra['xff'];
					$info['rra']['cacti_' . $cacti_rra_id]['rows']  = $cacti_rra['rows'];
					$info['rra']['cacti_' . $cacti_rra_id]['seen']  = true;
					$diff['rra']['cacti_' . $cacti_rra_id]['error'] = __("The RRA '%s' missing in the existing Cacti RRDfile", $cacti_rra_id);
				}
			}
		}

		/* if the rrd file has an rra that has no cacti match, consider this as an error */
		foreach ($info['rra'] as $file_rra_id => $file_rra) {
			if (!isset($info['rra'][$file_rra_id]['seen'])) {
				$diff['rra'][$file_rra_id]['error'] = __("RRA '%s' missing in Cacti definition", $file_rra_id);
			}
		}
	}

	return $diff;
}

/**
 * Take output from rrdtool info array and build html table. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $info_array Array of rrdtool info data.
 * @param array $diff Array of differences between definition and current rrd file settings.
 *
 * @return string Html code.
 */
function rrdtool_info2html($info_array, $diff=array()) {
	global $config;

	include_once($config['library_path'] . '/time.php');

	html_start_box(__('RRD File Information'), '100%', '', '3', 'center', '');

	# header data
	$header_items = array(
		array('display' =>__('Header'), 'align' => 'left'),
		array('display' => '', 'align' => 'left')
	);

	html_header($header_items, 1);

	# add human readable timestamp
	if (isset($info_array['last_update'])) {
		$info_array['last_update'] .= ' [' . date(CACTI_DATE_TIME_FORMAT, $info_array['last_update']) . ']';
	}

	$loop = array(
		'filename'    => $info_array['filename'],
		'rrd_version' => $info_array['rrd_version'],
		'step'        => $info_array['step'],
		'last_update' => $info_array['last_update']);

	foreach ($loop as $key => $value) {
		form_alternate_row($key, true);
		form_selectable_cell($key, 'key');
		form_selectable_ecell($value, 'value', '', ((isset($diff[$key]) ? 'color:red' : '')));
		form_end_row();
	}

	html_end_box();

	# data sources
	$header_items = array(
		array('display' => __('Data Source Items'), 'align' => 'left'),
		array('display' => __('Type'),              'align' => 'left'),
		array('display' => __('Minimal Heartbeat'), 'align' => 'right'),
		array('display' => __('Min'),               'align' => 'right'),
		array('display' => __('Max'),               'align' => 'right'),
		array('display' => __('Last DS'),           'align' => 'right'),
		array('display' => __('Value'),             'align' => 'right'),
		array('display' => __('Unknown Sec'),       'align' => 'right')
	);

	html_start_box('', '100%', '', '3', 'center', '');

	html_header($header_items, 1);

	if (cacti_sizeof($info_array['ds'])) {
		foreach ($info_array['ds'] as $key => $value) {
			form_alternate_row('line' . $key, true);

			form_selectable_ecell($key, 'name', '', (isset($diff['ds'][$key]['error']) ? 'color:red' : ''));
			form_selectable_ecell((isset($value['type']) ? $value['type'] : ''), 'type', '', (isset($diff['ds'][$key]['type']) ? 'color:red' : ''));
			form_selectable_ecell((isset($value['minimal_heartbeat']) ? $value['minimal_heartbeat'] : ''), 'minimal_heartbeat', '', (isset($diff['ds'][$key]['minimal_heartbeat']) ? 'color:red, text-align:right' : 'text-align:right'));

			if (isset($value['min'])) {
				if ($value['min'] == 'U') {
					form_selectable_ecell($value['min'], 'min', '', 'right');
				} elseif (is_numeric($value['min'])) {
					form_selectable_ecell(number_format_i18n($value['min']), 'min', '', 'right');
				} else {
					form_selectable_ecell($value['min'], 'min', '', 'color:red;text-align:right');
				}
			} else {
				form_selectable_ecell(__('Unknown'), 'min', '', 'color:red;text-align:right');
			}

			if (isset($value['max'])) {
				if ($value['max'] == 'U' || $value['max'] == 'NaN') {
					form_selectable_ecell($value['max'], 'max', '', 'right');
				} elseif (is_numeric($value['max'])) {
					form_selectable_ecell(number_format_i18n($value['max']), 'max', '', 'right');
				} else {
					form_selectable_ecell($value['max'], 'max', '', 'color:red;text-align:right');
				}
			} else {
				form_selectable_ecell(__('Unknown'), 'max', '', 'color:red;text-align:right');
			}

			form_selectable_ecell((isset($value['last_ds']) && is_numeric($value['last_ds']) ? number_format_i18n($value['last_ds']) : (isset($value['last_ds']) ? $value['last_ds']:'')), 'last_ds', '', 'text-align:right');
			form_selectable_ecell((isset($value['value']) ? is_numeric($value['value']) ? number_format_i18n($value['value']) : $value['value'] : ''), 'value', '', 'text-align:right');
			form_selectable_ecell((isset($value['unknown_sec']) && is_numeric($value['unknown_sec']) ? number_format_i18n($value['unknown_sec']) : (isset($value['unknown_sec']) ? $value['unknown_sec']:'')), 'unknown_sec', '', 'text-align:right');

			form_end_row();
		}
	}

	html_end_box();

	# round robin archive
	$header_items = array(
		array('display' => __('Round Robin Archive'),         'align' => 'left'),
		array('display' => __('Consolidation Function'),      'align' => 'left'),
		array('display' => __('Rows'),                        'align' => 'right'),
		array('display' => __('Cur Row'),                     'align' => 'right'),
		array('display' => __('PDP per Row'),                 'align' => 'right'),
		array('display' => __('X-Files Factor'),              'align' => 'right'),
		array('display' => __('CDP Prep Value (0)'),          'align' => 'right'),
		array('display' => __('CDP Unknown Data points (0)'), 'align' => 'right')
	);

	html_start_box('', '100%', '', '3', 'center', '');

	html_header($header_items, 1);

	if (cacti_sizeof($info_array['rra'])) {
		foreach ($info_array['rra'] as $key => $value) {
			form_alternate_row('line_' . $key, true);

			form_selectable_ecell($key, 'name', '', (isset($diff['rra'][$key]['error']) ? 'color:red' : ''));
			form_selectable_ecell((isset($value['cf']) ? $value['cf'] : ''), 'cf');
			form_selectable_ecell((isset($value['rows']) ? $value['rows'] : ''), 'rows', '', (isset($diff['rra'][$key]['rows']) 	? 'color:red;text-align:right' : 'text-align:right'));
			form_selectable_ecell((isset($value['cur_row']) ? $value['cur_row'] : ''), 'cur_row', '', 'text-align:right');
			form_selectable_ecell((isset($value['pdp_per_row']) ? $value['pdp_per_row'] : ''), 'pdp_per_row', '', 'text-align:right');
			form_selectable_ecell((isset($value['xff']) ? floatval($value['xff']) : ''), 'xff', '', (isset($diff['rra'][$key]['xff']) 	? 'color:red;text-align:right' : 'text-align:right'));
			form_selectable_ecell((isset($value['cdp_prep'][0]['value']) ? (strtolower($value['cdp_prep'][0]['value']) == 'nan') ? $value['cdp_prep'][0]['value'] : floatval($value['cdp_prep'][0]['value']) : ''), 'value', '', 'text-align:right');
			form_selectable_ecell((isset($value['cdp_prep'][0]['unknown_datapoints'])? $value['cdp_prep'][0]['unknown_datapoints'] : ''), 	'unknown_datapoints', '', 'text-align:right');

			form_end_row();
		}
	}

	html_end_box();
}

/**
 * Create rrdtool tune/resize commands html+cli enabled. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $rrd_file Rrd file name.
 * @param array $diff Array of discrepancies between cacti settings and rrd file info.
 * @param bool $show_source Only show text+commands or execute all commands, execute is for cli
 *   mode only!
 *
 * @return void No value is returned.
 */
/**
 * rrdtool_tune_print_leaves - a helper used by rrdtool_tune() to recursively
 * output the leaf nodes of an rrdtool 'diff' array.
 *
 * @param array $array The array of leaves.
 *
 * @return void No value is returned.
 */
/**
 * rrdtool_tune_print_leaves - a helper used by rrdtool_tune_print_cli() and
 * rrdtool_tune_print_html() to recursively output the leaf nodes of an rrdtool
 * 'diff' array.
 *
 * @param array $array The array of leaves.
 * @param bool  $html  Emit div rows for the web UI, or plain text for the CLI.
 *
 * @return void No value is returned.
 */
function rrdtool_tune_print_leaves($array, $html = true) {
	foreach ($array as $key => $line) {
		if (!is_array($line)) {
			if ($html) {
				print "<div class='formRow'>" . html_escape($line) . '</div>';
			} else {
				print $line . PHP_EOL;
			}
		} else {
			if ($key === 'tune' || $key === 'resize') {
				continue;
			}

			rrdtool_tune_print_leaves($line, $html);
		}
	}
}

/**
 * rrdtool_tune_execute - apply the rrdtool tune/resize commands for a repair.
 *
 * @param string        $rrd_file The rrd file name.
 * @param array         $diff     The array of discrepancies between cacti settings and rrd file info.
 * @param callable|null $executor Test seam for RRDtool execution.
 *
 * @return void No value is returned.
 */
function rrdtool_tune_execute($rrd_file, $diff, $executor = null) {
	$executor = $executor ?? 'rrdtool_execute';

	if (isset($diff['tune']) && cacti_sizeof($diff['tune'])) {
		foreach ($diff['tune'] as $line) {
			if (!cacti_has_control_chars($line)) {
				$executor("tune $line", true, RRDTOOL_OUTPUT_STDOUT);
			}
		}
	}

	if (isset($diff['resize']) && cacti_sizeof($diff['resize'])) {
		foreach ($diff['resize'] as $line) {
			if (cacti_has_control_chars($line)) {
				continue;
			}

			/* when run locally rrdtool writes resize.rrd to the PHP process cwd; under a
			   storage_location proxy it runs remotely, so keep the legacy path next to the rrd */
			if (read_config_option('storage_location')) {
				$resize_rrd = dirname($rrd_file) . '/resize.rrd';
			} else {
				$resize_rrd = getcwd() . '/resize.rrd';
			}

			/* a file left by an earlier run must not replace the RRDfile when this resize fails */
			if (is_file($resize_rrd) && !unlink($resize_rrd)) {
				cacti_log("ERROR: Unable to remove '$resize_rrd', so '$rrd_file' was not resized", false, 'RRDTOOL');

				continue;
			}

			/* a file cut short has a valid header and the full size, so only RRDtool's
			   acknowledgement shows that the whole file was written */
			if ($executor("resize $line", true, RRDTOOL_OUTPUT_BOOLEAN) === true && is_file($resize_rrd)) {
				rename($resize_rrd, $rrd_file);
			} else {
				cacti_log("ERROR: RRDtool did not resize '$rrd_file'", false, 'RRDTOOL');
			}
		}
	}
}

/**
 * rrdtool_tune_print_cli - print the rrdtool tune/resize source commands as plain text.
 *
 * @param string $rrd_file The rrd file name.
 * @param array  $diff     The array of discrepancies between cacti settings and rrd file info.
 *
 * @return void No value is returned.
 */
function rrdtool_tune_print_cli($rrd_file, $diff) {
	$rrd_path = read_config_option('path_rrdtool');

	if (cacti_sizeof($diff)) {
		rrdtool_tune_print_leaves($diff, false);
	}

	if (isset($diff['tune']) && cacti_sizeof($diff['tune'])) {
		foreach ($diff['tune'] as $line) {
			print $rrd_path . ' tune ' . $line . PHP_EOL;
		}
	}

	if (isset($diff['resize']) && cacti_sizeof($diff['resize'])) {
		foreach ($diff['resize'] as $line) {
			print $rrd_path . ' resize ' . $line . PHP_EOL;
			print __('rename %s to %s', dirname($rrd_file) . '/resize.rrd', $rrd_file) . PHP_EOL;
		}
	}
}

/**
 * rrdtool_tune_print_html - render the rrdtool tune/resize output as balanced div boxes.
 *
 * @param string        $rrd_file  The rrd file name.
 * @param array         $diff      The array of discrepancies between cacti settings and rrd file info.
 * @param callable|null $open_box  Test seam for html_start_box().
 * @param callable|null $close_box Test seam for html_end_box().
 *
 * @return void No value is returned.
 */
function rrdtool_tune_print_html($rrd_file, $diff, $open_box = null, $close_box = null) {
	$open_box  = $open_box ?? 'html_start_box';
	$close_box = $close_box ?? 'html_end_box';
	$rrd_path  = read_config_option('path_rrdtool');

	if (cacti_sizeof($diff)) {
		$open_box(__('Errors Found'), '100%', true, '3', 'center', '');

		rrdtool_tune_print_leaves($diff, true);

		$close_box(true, true);
	}

	if ((isset($diff['tune']) && cacti_sizeof($diff['tune'])) ||
		(isset($diff['resize']) && cacti_sizeof($diff['resize']))) {
		$open_box(__('Optional Tuning Recommendations'), '100%', true, '3', 'center', '');

		if (isset($diff['tune'])) {
			foreach ($diff['tune'] as $line) {
				print "<div class='formRow'>" . html_escape($rrd_path . ' tune ' . $line) . '</div>';
			}
		}

		if (isset($diff['resize'])) {
			foreach ($diff['resize'] as $line) {
				print "<div class='formRow'>" . html_escape($rrd_path . ' resize ' . $line) . '</div>';
				print "<div class='formRow'>" . __('rename %s to %s', html_escape(dirname($rrd_file) . '/resize.rrd'), html_escape($rrd_file)) . '</div>';
			}
		}

		$close_box(true, true);
	}
}

function rrdtool_tune($rrd_file, $diff, $show_source = true) {
	if (!$show_source) {
		rrdtool_tune_execute($rrd_file, $diff);
	} elseif (CACTI_CLI) {
		rrdtool_tune_print_cli($rrd_file, $diff);
	} else {
		rrdtool_tune_print_html($rrd_file, $diff);
	}
}

/**
 * Given a data source id, check the rrdtool file to the data source definition. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $data_source_id Data source id.
 *
 * @return array An array containing issues with the rrdtool file definition vs data source.
 */
function rrd_check($data_source_id) {
	global $rrd_tune_array, $data_source_types;

	$data_source_name = get_data_source_item_name($rrd_tune_array['data_source_id']);
	$data_source_type = $data_source_types[$rrd_tune_array['data-source-type']];
	$data_source_path = get_data_source_path($rrd_tune_array['data_source_id'], true);
}

/**
 * Given a data source id, update the rrdtool file to match the data source definition. Used as
 * part of Cacti's lib functionality.
 *
 * @param int $data_source_id Data source id.
 *
 * @return int 1 success, 2 false.
 */
function rrd_repair($data_source_id) {
	global $rrd_tune_array, $data_source_types;

	$data_source_name = get_data_source_item_name($rrd_tune_array['data_source_id']);
	$data_source_type = $data_source_types[$rrd_tune_array['data-source-type']];
	$data_source_path = get_data_source_path($rrd_tune_array['data_source_id'], true);
}

/**
 * Add a (list of) datasource(s) to an (array of) rrd file(s). Used as part of Cacti's lib
 * functionality.
 *
 * @param array $file_array Array of rrd files.
 * @param array $ds_array Array of datasource parameters.
 * @param bool $debug Debug mode.
 *
 * @return mixed Success (bool) or error message (array).
 */
function rrd_datasource_add($file_array, $ds_array, $debug) {
	global $data_source_types, $consolidation_functions;

	/* iterate all given rrd files */
	foreach ($file_array as $file) {
		if (!cacti_rrdtool_valid_path($file)) {
			$check['err_msg'] = __('ERROR: Invalid RRDfile path');

			return $check;
		}

		// A write-only pipe loses the dump and the acknowledgement reader caps it at 64 KiB.
		$dom = new DOMDocument;
		$xml = rrdtool_execute_path_command('dump', $file, '', false, RRDTOOL_OUTPUT_STDOUT, false, 'UTIL');

		if (!$xml || !$dom->loadXML($xml)) {
			$check['err_msg'] = __('Error while parsing the XML of rrdtool dump');
			return $check;
		}

		/* rrdtool dump depends on rrd file version:
		 * version 0001 => RRDtool 1.0.x
		 * version 0003 => RRDtool 1.2.x, 1.3.x, 1.4.x, 1.5.x, 1.6.x
		 */
		$version = trim($dom->getElementsByTagName('version')->item(0)->nodeValue);

		/* now start XML processing */
		foreach ($ds_array as $ds) {
			/* first, append the <DS> structure in the rrd header */
			if ($ds['type'] === $data_source_types[5]) {
				rrd_append_compute_ds($dom, $version, $ds['name'], $ds['type'], $ds['cdef']);
			} else {
				rrd_append_ds($dom, $version, $ds['name'], $ds['type'], $ds['heartbeat'], $ds['min'], $ds['max']);
			}
			/* now work on the <DS> structure as part of the <cdp_prep> tree */
			rrd_append_cdp_prep_ds($dom, $version);
			/* add <V>alues to the <database> tree */
			rrd_append_value($dom);
		}

		if ($debug) {
			print $dom->saveXML();
		} else {
			/* for rrdtool restore, we need a file, so write the XML to disk */
			$xml_file = $file . '.xml';
			$rc = $dom->save($xml_file);
			/* verify, if write was successful */
			if ($rc === false) {
				$check['err_msg'] = __('ERROR while writing XML file: %s', $xml_file);
				return $check;
			} else {
				/* are we allowed to write the rrd file? */
				if (is_writable($file)) {
					// restore the modified XML to rrd
					$pipe = rrd_init(true, true);
					$restored = $pipe && rrdtool_execute_restore_command($xml_file, $file, false, RRDTOOL_OUTPUT_BOOLEAN, $pipe, 'UTIL');

					if ($pipe) {
						rrd_close($pipe);
					}

					// scratch that XML file to avoid filling up the disk
					unlink($xml_file);

					if (!$restored) {
						$check['err_msg'] = __('ERROR: Could not restore RRDfile %s', $file);

						return $check;
					}

					cacti_log('Added Data Source(s) to RRDfile: ' . $file, false, 'UTIL');
				} else {
					$check['err_msg'] = __('ERROR: RRDfile %s not writeable', $file);
					return $check;
				}
			}
		}
	}

	return true;
}

/**
 * Delete a (list of) rra(s) from an (array of) rrd file(s). Used as part of Cacti's lib
 * functionality.
 *
 * @param array $file_array Array of rrd files.
 * @param array $rra_array Array of rra parameters.
 * @param bool $debug Debug mode.
 *
 * @return mixed True for success (bool) or error message (array).
 */
function rrd_rra_delete($file_array, $rra_array, $debug) {
	/* iterate all given rrd files */
	foreach ($file_array as $file) {
		if (!cacti_rrdtool_valid_path($file)) {
			$check['err_msg'] = __('ERROR: Invalid RRDfile path');

			return $check;
		}

		// create a DOM document from an rrdtool dump
		$dom = new domDocument;

		// a one-off command, because a write-only pipe returns no dump
		$xml = rrdtool_execute_path_command('dump', $file, '', false, RRDTOOL_OUTPUT_STDOUT, false, 'UTIL');

		if (!$xml || !$dom->loadXML($xml)) {
			$check['err_msg'] = __('Error while parsing the XML of RRDtool dump');

			return $check;
		}

		// now start XML processing
		foreach ($rra_array as $rra) {
			rrd_delete_rra($dom, $rra, $debug);
		}

		if ($debug) {
			print $dom->saveXML();
		} else {
			$restored = rrd_rra_restore($dom, $file, 'Deleted RRA(s) from RRDfile: ');

			if ($restored !== true) {
				return $restored;
			}
		}
	}

	return true;
}

/**
 * Clone a (list of) rra(s) from an (array of) rrd file(s). Used as part of Cacti's lib
 * functionality.
 *
 * @param array $file_array Array of rrd files.
 * @param string $cf New consolidation function.
 * @param array $rra_array Array of rra parameters.
 * @param bool $debug Debug mode.
 *
 * @return mixed Success (bool) or error message (array).
 */
function rrd_rra_clone($file_array, $cf, $rra_array, $debug) {
	/* iterate all given rrd files */
	foreach ($file_array as $file) {
		if (!cacti_rrdtool_valid_path($file)) {
			$check['err_msg'] = __('ERROR: Invalid RRDfile path');

			return $check;
		}

		// create a DOM document from an rrdtool dump
		$dom = new domDocument;

		// a one-off command, because a write-only pipe returns no dump
		$xml = rrdtool_execute_path_command('dump', $file, '', false, RRDTOOL_OUTPUT_STDOUT, false, 'UTIL');

		if (!$xml || !$dom->loadXML($xml)) {
			$check['err_msg'] = __('Error while parsing the XML of RRDtool dump');

			return $check;
		}

		// now start XML processing
		foreach ($rra_array as $rra) {
			rrd_copy_rra($dom, $cf, $rra, $debug);
		}

		if ($debug) {
			print $dom->saveXML();
		} else {
			$restored = rrd_rra_restore($dom, $file, 'Cloned RRA(s) in RRDfile: ');

			if ($restored !== true) {
				return $restored;
			}
		}
	}

	return true;
}

/**
 * Writes an edited RRD XML document to a file next to the RRDfile, restores the RRDfile from it with a
 * one-off RRDtool command, which waits however long the restore takes, and removes the XML file. Used as
 * part of Cacti's lib functionality.
 *
 * @param object $dom The DOM document, where the RRD XML is stored.
 * @param string $file The RRDfile to replace.
 * @param string $message The log message, followed by the RRDfile, for a successful restore.
 *
 * @return mixed True for success (bool) or error message (array).
 */
function rrd_rra_restore($dom, $file, $message) {
	/* for rrdtool restore, we need a file, so write the XML to disk */
	$xml_file = $file . '.xml';

	if ($dom->save($xml_file) === false) {
		return array('err_msg' => __('ERROR while writing XML file: %s', $xml_file));
	}

	/* are we allowed to write the rrd file? */
	if (is_writable($file)) {
		$restored = rrdtool_execute_restore_command($xml_file, $file, false, RRDTOOL_OUTPUT_BOOLEAN, false, 'UTIL');
	} else {
		$restored = null;
	}

	// scratch that XML file to avoid filling up the disk
	unlink($xml_file);

	if ($restored === null) {
		return array('err_msg' => __('ERROR: RRDfile %s not writeable', $file));
	} elseif (!$restored) {
		return array('err_msg' => __('ERROR: Could not restore RRDfile %s', $file));
	}

	cacti_log($message . $file, false, 'UTIL');

	return true;
}

/**
 * Appends a <DS> subtree to an RRD XML structure. Used as part of Cacti's lib functionality.
 *
 * @param object $dom The DOM object, where the RRD XML is stored.
 * @param string $version Rrd file version.
 * @param string $name Name of the new ds.
 * @param string $type Type of the new ds.
 * @param int $min_hb Heartbeat of the new ds.
 * @param string $min Min value of the new ds or [NaN|U].
 * @param string $max Max value of the new ds or [NaN|U].
 *
 * @return object Modified DOM.
 */
function rrd_append_ds($dom, $version, $name, $type, $min_hb, $min, $max) {
	/* RRDtool does not restore U, an unknown limit is NaN in the XML */
	rrd_insert_ds($dom, array(
		'name'              => $name,
		'type'              => $type,
		'minimal_heartbeat' => $min_hb,
		'min'               => $min === 'U' ? 'NaN' : $min,
		'max'               => $max === 'U' ? 'NaN' : $max,
		'last_ds'           => $version === RRD_FILE_VERSION1 ? 'U' : 'UNKN',
		'value'             => '0.0000000000e+00',
		'unknown_sec'       => '0'
	));
}

/**
 * COMPUTE DS: appends a <DS> subtree to an RRD XML structure. Used as part of Cacti's lib
 * functionality.
 *
 * @param object $dom The DOM object, where the RRD XML is stored.
 * @param string $version Rrd file version.
 * @param string $name Name of the new ds.
 * @param string $type Type of the new ds.
 * @param int $cdef The cdef rpn used for COMPUTE.
 *
 * @return object Modified DOM.
 */
function rrd_append_compute_ds($dom, $version, $name, $type, $cdef) {
	rrd_insert_ds($dom, array(
		'name'        => $name,
		'type'        => $type,
		'cdef'        => $cdef,
		'last_ds'     => $version === RRD_FILE_VERSION1 ? 'U' : 'UNKN',
		'value'       => '0.0000000000e+00',
		'unknown_sec' => '0'
	));
}

/**
 * Inserts a <DS> definition before the first archive. Values are stored as text.
 *
 * @param object $dom The DOM object, where the RRD XML is stored.
 * @param array $fields The element values keyed by element name.
 *
 * @return void
 */
function rrd_insert_ds($dom, $fields) {
	$ds = $dom->createElement('ds');

	foreach ($fields as $element => $value) {
		$node = $dom->createElement($element);
		$node->appendChild($dom->createTextNode(' ' . $value . ' '));
		$ds->appendChild($node);
	}

	$insert = $dom->getElementsByTagName('rra')->item(0);
	$insert->parentNode->insertBefore($ds, $insert);
}

/**
 * Append a <DS> subtree to the <CDP_PREP> subtrees of a RRD XML structure. Used as part of
 * Cacti's lib functionality.
 *
 * @param object $dom The DOM object, where the RRD XML is stored.
 * @param string $version Rrd file version.
 *
 * @return object The modified DOM object.
 */
function rrd_append_cdp_prep_ds($dom, $version) {
	foreach ($dom->getElementsByTagName('cdp_prep') as $cdp_prep) {
		/* Preserve the structure of this archive and reset the new data source. */
		$new_ds = $cdp_prep->getElementsByTagName('ds')->item(0)->cloneNode(true);

		if ($version === RRD_FILE_VERSION3) {
			$new_ds->getElementsByTagName('primary_value')->item(0)->nodeValue = ' NaN ';
			$new_ds->getElementsByTagName('secondary_value')->item(0)->nodeValue = ' NaN ';
		}

		$new_ds->getElementsByTagName('value')->item(0)->nodeValue = ' NaN ';
		$new_ds->getElementsByTagName('unknown_datapoints')->item(0)->nodeValue = ' 0 ';
		$cdp_prep->appendChild($new_ds);
	}
}

/**
 * Append a <V>alue element to the <DATABASE> subtrees of a RRD XML structure. Used as part of
 * Cacti's lib functionality.
 *
 * @param object $dom The DOM object, where the RRD XML is stored.
 *
 * @return object The modified DOM object.
 */
function rrd_append_value($dom) {
	// Snapshot the rows so each append does not invalidate a live DOMNodeList.
	$xpath = new DOMXPath($dom);

	foreach ($xpath->query('/rrd/rra/database/row') as $row) {
		$row->appendChild($dom->createElement('v', ' NaN '));
	}
}

/**
 * Delete an <RRA> subtree from the <RRD> XML structure. Used as part of Cacti's lib
 * functionality.
 *
 * @param object $dom The DOM document, where the RRD XML is stored.
 * @param array $rra_parm A single rra parameter set, given by the user.
 * @param bool $debug Whether to print each change.
 *
 * @return object The modified DOM object.
 */
function rrd_delete_rra($dom, $rra_parm, $debug = false) {
	/* find all RRA DOMNodes */
	$rras = $dom->getElementsByTagName('rra');

	/* iterate all entries found */
	$nb = $rras->length;
	for ($pos = 0; $pos < $nb; $pos++) {
		/* retrieve all RRA DOMNodes one by one */
		$rra = $rras->item($pos);
		$cf = $rra->getElementsByTagName('cf')->item(0)->nodeValue;
		$pdp_per_row = $rra->getElementsByTagName('pdp_per_row')->item(0)->nodeValue;
		$xff = $rra->getElementsByTagName('xff')->item(0)->nodeValue;
		$rows = $rra->getElementsByTagName('row')->length;

		if ($cf 			== $rra_parm['cf'] &&
			$pdp_per_row 	== $rra_parm['pdp_per_row'] &&
			$xff 			== $rra_parm['xff'] &&
			$rows 			== $rra_parm['rows']) {
			if ($debug) {
				print (__('RRA (CF=%s, ROWS=%d, PDP_PER_ROW=%d, XFF=%1.2f) removed from RRD file', $cf, $rows, $pdp_per_row, $xff)) . PHP_EOL;
			}

			// we need the parentNode for removal operation
			$parent = $rra->parentNode;
			$parent->removeChild($rra);

			break; // do NOT accidentally remove more than one element, else loop back to forth
		}
	}
	return $dom;
}

/**
 * Clone an <RRA> subtree of the <RRD> XML structure, replacing cf. Used as part of Cacti's lib
 * functionality.
 *
 * @param object $dom The DOM document, where the RRD XML is stored.
 * @param string $cf New consolidation function.
 * @param array $rra_parm A single rra parameter set, given by the user.
 * @param bool $debug Whether to print each change.
 *
 * @return object The modified DOM object.
 */
function rrd_copy_rra($dom, $cf, $rra_parm, $debug = false) {
	/* find all RRA DOMNodes */
	$rras = $dom->getElementsByTagName('rra');

	/* iterate all entries found */
	$nb = $rras->length;
	for ($pos = 0; $pos < $nb; $pos++) {
		/* retrieve all RRA DOMNodes one by one */
		$rra          = $rras->item($pos);
		$_cf          = $rra->getElementsByTagName('cf')->item(0)->nodeValue;
		$_pdp_per_row = $rra->getElementsByTagName('pdp_per_row')->item(0)->nodeValue;
		$_xff         = $rra->getElementsByTagName('xff')->item(0)->nodeValue;
		$_rows        = $rra->getElementsByTagName('row')->length;

		if ($_cf 			== $rra_parm['cf'] &&
			$_pdp_per_row 	== $rra_parm['pdp_per_row'] &&
			$_xff 			== $rra_parm['xff'] &&
			$_rows 			== $rra_parm['rows']) {
			if ($debug) {
				print (__('RRA (CF=%s, ROWS=%d, PDP_PER_ROW=%d, XFF=%1.2f) adding to RRD file', $cf, $_rows, $_pdp_per_row, $_xff)) . PHP_EOL;
			}

			// we need the parentNode for append operation
			$parent = $rra->parentNode;

			/* get a clone of the matching RRA */
			$new_rra = $rra->cloneNode(true);
			/* and find the 'old' cf */
			#$old_cf = $new_rra->getElementsByTagName('cf')->item(0);
			/* now replace old cf with new one */
			#$old_cf->childNodes->item(0)->replaceData(0,20,$cf);
			$new_rra->getElementsByTagName('cf')->item(0)->nodeValue = $cf;

			/* append new rra entry at end of the list */
			$parent->appendChild($new_rra);

			break; // do NOT accidentally clone more than one element, else loop back to forth
		}
	}

	return $dom;
}

/**
 * Handles the rrdtool parse error. Used as part of Cacti's lib functionality.
 *
 * @param string $string The string.
 *
 * @return string The resulting string.
 */
function rrdtool_parse_error($string) {
	global $config;

	if (preg_match('/ERROR. opening \'(.*)\': (No such|Permiss).*/', $string, $matches)) {
		if (cacti_sizeof($matches) >= 2) {
			$filename = $matches[1];
			$rra_name = basename($filename);
			$rra_path = dirname($filename) . '/';

			if (!is_resource_writable($rra_path)) {
				$message = __('Website does not have write access to %s, may be unable to create/update RRDs', 'folder');
				$rra_name = str_replace($config['base_path'],'', $rra_path);
				$rra_path = '';
			} else {
				if (stripos($filename, $config['base_path']) === 0) {
					$rra_file = str_replace($config['base_path'] . '/rra/', '', $filename);
					$rra_name = basename($rra_file);
					$rra_path = dirname($rra_file);
				} else {
					$rra_name = basename($filename);
					$rra_path = __('(Custom)');
				}

				if (!is_resource_writable($filename)) {
					$message = __('Website does not have write access to %s, may be unable to create/update RRDs', 'data file');
				} else {
					$message = __('Failed to open data file, poller may not have run yet');
				}

				$rra_path = '(' . __('RRA Folder') . ': ' . ((empty($rra_path) || $rra_path == '.') ? __('Root') : $rra_path) . ')';
			}

			$string = $message . ":\n\n" . $rra_name;
			if (!empty($rra_path)) {
				$string .= "\n" . $rra_path;
			}
		}
	}

	return $string;
}

/**
 * Handles the rrdtool create error image. Used as part of Cacti's lib functionality.
 *
 * @param string $string The string.
 * @param mixed $width The width.
 * @param mixed $height The height.
 *
 * @return string The resulting string.
 */
function rrdtool_create_error_image($string, $width = '', $height = '') {
	global $config, $dejavu_paths;

	$string = rrdtool_parse_error($string);

	/* put image in buffer */
	ob_start();

	$image_data  = false;
	$font_color  = '000000';
	$font_size   = 8;
	$back_color  = 'F3F3F3';
	$shadea      = 'CBCBCB';
	$shadeb      = '999999';

	if ($config['cacti_server_os'] == 'unix') {
		foreach ($dejavu_paths as $dejavupath) {
			if (file_exists($dejavupath . '/DejaVuSans.ttf')) {
				$font_file = $dejavupath . '/DejaVuSans.ttf';
				break;
			}
		}
	} else {
		$font_file = 'C:/Windows/Fonts/Arial.ttf';
	}

	// GHSA-mpfm-qhvj-5879: get_selected_theme() bypasses the theme allowlist, so validate it before it builds an include path.
	$themefile  = $config['base_path'] . '/include/themes/' . cacti_validate_theme(get_selected_theme()) . '/rrdtheme.php';

	if (file_exists($themefile) && is_readable($themefile)) {
		include($themefile);

		if (isset($rrdfonts['legend']['size'])) {
			$font_size   = $rrdfonts['legend']['size'];
		}

		if (isset($rrdcolors['font'])) {
			$font_color  = $rrdcolors['font'];
		}

		if (isset($rrdcolors['canvas'])) {
			$back_color  = $rrdcolors['canvas'];
		}

		if (isset($rrdcolors['shadea'])) {
			$shadea = $rrdcolors['shadea'];
		}

		if (isset($rrdcolors['shadeb'])) {
			$shadeb = $rrdcolors['shadeb'];
		}
	}

	$image = imagecreatetruecolor(450, 200);
	imagesavealpha($image, true);

	/* create a transparent color */
	$transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
	imagefill($image, 0, 0, $transparent);

	/* background the entire image with the frame */
	[$red, $green, $blue] = sscanf($shadeb, '%02x%02x%02x');
	$shadeb = imagecolorallocate($image, $red, $green, $blue);
	imagefill($image, 0, 0, $shadeb);

	/* set the background color */
	[$red, $green, $blue] = sscanf($shadea, '%02x%02x%02x');
	$shadea = imagecolorallocate($image, $red, $green, $blue);
	imagefilledrectangle($image, 1, 1, 448, 198, $shadea);

	/* set the background color */
	[$red, $green, $blue] = sscanf($back_color, '%02x%02x%02x');
	$back_color = imagecolorallocate($image, $red, $green, $blue);
	imagefilledrectangle($image, 2, 2, 447, 197, $back_color);

	/* allocate the image */
	$logo = imagecreatefrompng($config['base_path'] . '/images/cacti_error_image.png');

	/* merge the two images */
	imagecopy($image, $logo, 0, 0, 0, 0, 450, 200);

	/* set the background color */
	[$red, $green, $blue] = sscanf($font_color, '%02x%02x%02x');
	$text_color = imagecolorallocate($image, $red, $green, $blue);

	/* see the size of the string */
	$string    = trim($string);
	$maxstring = ceil((450 - (125 + 10)) / ($font_size / 0.9));
	$stringlen = strlen($string) * $font_size;
	$padding   = 5;

	if ($stringlen > $maxstring) {
		$cstring = wordwrap($string, $maxstring, "\n", true);
		$strings = explode("\n", $cstring);
		$strings = array_reverse($strings);
		$lines   = cacti_sizeof($strings);
	} elseif (strlen(trim($string)) == 0) {
		$strings = array(__('Unknown RRDtool Error'));
		$lines   = 1;
	} else {
		$strings = array($string);
		$lines   = 1;
	}

	/* setup the text position, image is 450x200, we start at 125 pixels from the left */
	$xpos  = 125;
	$texth = ($lines * $font_size + (($lines - 1) * $padding));
	$ypos  = round((200 / 2) + ($texth / 2),0);

	/* set the font of the image */
	if (isset($font_file) && file_exists($font_file) && is_readable($font_file) && function_exists('imagettftext')) {
		foreach($strings as $string) {
			if (trim($string) != '') {
				if (@imagettftext($image, $font_size, 0, $xpos, $ypos, $text_color, $font_file, $string) === false) {
					cacti_log('TTF text overlay failed');
				}
				$ypos -= ($font_size + $padding);
			}
		}
	} else {
		foreach($strings as $string) {
			if (trim($string) != '') {
				if (@imagestring($image, $font_size, $xpos, $ypos, $string, $text_color) === false) {
					cacti_log('Text overlay failed');
				}
				$ypos -= ($font_size + $padding);
			}
		}
	}

	$width  = is_numeric($width) ? (int) $width : 0;
	$height = is_numeric($height) ? (int) $height : 0;

	/* keep the native size when the requested one cannot be drawn */
	if ($width > 0 && $height > 0) {
		$nimage = @imagecreatetruecolor($width, $height);

		if ($nimage !== false) {
			imagecopyresized($nimage, $image, 0, 0, 0, 0, $width, $height, 450, 200);

			$image = $nimage;
		}
	}

	/* create the image */
	imagepng($image);

	/* get the image from the buffer */
	$image_data = ob_get_contents();

	/* Release GD objects without the deprecated no-op imagedestroy(). */
	unset($image, $logo);

	if (isset($nimage)) {
		unset($nimage);
	}

	/* flush the buffer */
	ob_end_clean();

	return $image_data;
}

/**
 * Build the color part of a graph item argument: '#', the color hex and the escaped alpha.
 *
 * @param mixed $hex The color hex of the item.
 * @param mixed $alpha The alpha of the item.
 *
 * @return string The color part, or an empty string when the item has no valid color.
 */
function rrd_graph_item_color_code($hex, $alpha) {
	/* the hex is not quoted in the argument, so only six hexadecimal digits are used */
	if (!cacti_color_hex_valid($hex)) {
		return '';
	}

	// alpha is user-controlled and concatenated raw into the shell command
	// line (escape_command() is a no-op), so escape it like every other argument.
	return '#' . $hex . cacti_escapeshellarg($alpha);
}

/**
 * Whether an AREA item is drawn as a gradient. An item without a color has nothing to shade and
 * keeps its plain AREA, which RRDtool does not draw.
 *
 * @param string $graph_item_color_code The color part of the item argument.
 *
 * @return bool True when gradient support is on and the item has a color.
 */
function rrd_area_uses_gradient($graph_item_color_code) {
	return $graph_item_color_code != '' && read_config_option('enable_rrdtool_gradient_support') == 'on';
}

/**
 * Add gradient support for AREA type charts. This function adds several CDEF with different
 * shading. Used as part of Cacti's lib functionality.
 *
 * @param bool $vname The data source name.
 * @param string $start_color The start color for the gradient.
 * @param string $end_color The end color for the gradient.
 * @param string|bool $label The label, escaped with rrdtool_escape_string(), or false for none.
 * @param string $steps Defaults to 20.
 * @param bool $lower Defaults to faulse.
 * @param string $alpha Alpha channel to be used.
 *
 * @return string The additional CDEF/AREA command lines for rrdtool License: GPLv2 Original Code:
 *   https://github.com/lingej/pnp4nagios/blob/master/share/pnp/application/helpers/rrd.php.
 */
function gradient($vname = false, $start_color = '#0000a0', $end_color = '#f0f0f0', $label = false, $steps = 20, $lower = false, $alpha = 'FF') {
	if (preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})/i',$start_color,$matches)) {
		$r1 = hexdec($matches[1]);
		$g1 = hexdec($matches[2]);
		$b1 = hexdec($matches[3]);
	}

	if (preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})/i',$end_color,$matches)) {
		$r2 = hexdec($matches[1]);
		$g2 = hexdec($matches[2]);
		$b2 = hexdec($matches[3]);
	}

	$diff_r = $r2 - $r1;
	$diff_g = $g2 - $g1;
	$diff_b = $b2 - $b1;
	$spline =  '';
	/* a graph can hold several gradients, so number them instead of naming them from random digits */
	static $gradient_id = 0;

	$gradient_id++;

	$spline_vname = 'gradient' . $gradient_id . 'step';
	$vnamet       = 'gradient' . $gradient_id . 'base';

	if (preg_match('/^([0-9]{1,3})%$/', $lower, $matches)) {
		$lower   = $matches[1];
		$spline .= sprintf('CDEF:%sminimum=%s,100,/,%d,* ' . RRD_NL, $vnamet, $vname, $lower);
	} elseif (preg_match('/^([0-9]+)$/', $lower, $matches)) {
		$lower   = $matches[1];
		$spline .= sprintf('CDEF:%sminimum=%s,%d,- ' . RRD_NL, $vnamet, $vname, $lower);
	} else {
		$lower   = 0;
		$spline .= sprintf('CDEF:%sminimum=%s,%s,- ' . RRD_NL, $vnamet, $vname, $vname);
	}

	for ($i = $steps; $i > 0; $i--) {
		$spline .= sprintf('CDEF:%s%d=%s,%sminimum,-,%d,/,%d,*,%sminimum,+ ' . RRD_NL, $spline_vname, $i, $vname, $vnamet, $steps, $i, $vnamet);
	}

	// We don't use alpha blending for the area right now
	$alpha = 'ff';

	for ($i = $steps; $i > 0; $i--) {
		$factor = $i / $steps;
		$r = round($r1 + $diff_r * $factor);
		$g = round($g1 + $diff_g * $factor);
		$b = round($b1 + $diff_b * $factor);

		if ($i == $steps && $label !== false && $label !== '') {
			$spline .= sprintf('AREA:%s%d#%02X%02X%02X%s:%s ' . RRD_NL, $spline_vname, $i, $r, $g, $b, $alpha, cacti_escapeshellarg($label));
		} else {
			$spline .= sprintf('AREA:%s%d#%02X%02X%02X%s ' . RRD_NL, $spline_vname, $i, $r, $g, $b, $alpha);
		}
	}

	$spline .= sprintf('AREA:%s%d#%02X%02X%02X%s ' . RRD_NL, $spline_vname, $steps, $r2, $g2, $b2, '00', $label);

	return $spline;
}

/**
 * Adjust the brightness of a hex color for gradient charts. Positive percent lightens; negative
 * percent darkens. Used as part of Cacti's lib functionality.
 *
 * @param string $hex The hex representation of a color (with or without leading #).
 * @param float $percent Brightness adjustment: decimal in [-1, 1] (e.g. 0.4 = +40%) or coerced
 *   integer in [-100, 100] (e.g. 40 = +40%). Values outside [-100, 100] are normalized then clamped
 *   to [-1, 1]. NOTE: values in the open interval (1.0, 2.0) are treated as integers and divided by
 *   100 (e.g. 1.5 -> 0.015). The value 1.0 itself is NOT divided — it means 100% original color
 *   (the identity). Use 0.01 to express "1% brighter".
 *
 * @return string The adjusted color in the same format as the input License: GPLv2 Original Code
 *   http://www.barelyfitz.com/projects/csscolor/.
 */
function colourBrightness($hex, $percent) {
 	// Work out if hash given
	$hash = '';

	if (stristr($hex, '#')) {
		$hex  = str_replace('#', '', $hex);
		$hash = '#';
	}

	/// HEX TO RGB
	$rgb = array(hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));

	//// CALCULATE
	if (abs($percent) > 1) {
		$percent = $percent / 100;
	}

	for ($i = 0; $i < 3; $i++) { // See if brighter or darker
		if ($percent > 0) {
			// Lighter
			$rgb[$i] = round($rgb[$i] * $percent) + round(255 * (1 - $percent));
		} else {
			// Darker
			$positivePercent = abs($percent);
			$rgb[$i] = round($rgb[$i] * (1 - $positivePercent));
		}

		if ($rgb[$i] < 0) {
			$rgb[$i] = 0;
		}

		// In case rounding up causes us to go to 256
		if ($rgb[$i] > 255) {
			$rgb[$i] = 255;
		}
	}

	//// RBG to Hex
	$hex = '';

	for ($i=0; $i < 3; $i++) {
		// Convert the decimal digit to hex
		$hexDigit = dechex($rgb[$i]);

		// Add a leading zero if necessary
		if (strlen($hexDigit) == 1) {
			$hexDigit = '0' . $hexDigit;
		}

		// Append to the hex string
		$hex .= $hexDigit;
	}

	return $hash.$hex;
}

/**
 * Add business hours highlight support for all rrdtool based charts. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $data The graph_array data containing all rrdtool graph options.
 *
 * @return array The graph_array containing AREA definitions for the business hours.
 */
function add_business_hours($data) {
    if (read_config_option('business_hours_enable') == 'on') {
        if ($data['start'] < 0 ) {
            $bh_graph_start = time() + $data['start'];
            $bh_graph_end   = time() + $data['end'];
        } else {
            $bh_graph_start = $data['start'];
            $bh_graph_end   =  $data['end'];
        }

        /* a time that is not HH:MM leaves no usable window, so draw nothing */
        if (!preg_match('/(\d+)\:(\d+)/', (string) read_config_option('business_hours_start'), $bh_start_matches) ||
            !preg_match('/(\d+)\:(\d+)/', (string) read_config_option('business_hours_end'), $bh_end_matches)) {
            return $data;
        }

        $start_bh_time = mktime($bh_start_matches[1], $bh_start_matches[2], 0, date('m', $bh_graph_start), date('d', $bh_graph_start), date('Y', $bh_graph_start));
        $end_bh_time   = mktime($bh_end_matches[1], $bh_end_matches[2], 0, date('m', $bh_graph_end), date('d', $bh_graph_end), date('Y', $bh_graph_end));

        if ($start_bh_time < $bh_graph_start) {
            if ($start_bh_time < $end_bh_time) {
                $start_bh_time = $bh_graph_start;
            } else {
                $start_bh_time = mktime($bh_start_matches[1], $bh_start_matches[2], 0, date('m', $bh_graph_start), date('d', $bh_graph_start) + 1, date('Y', $bh_graph_start));
            }
        }

        // Get the number of days:
        $datediff    = $bh_graph_end - $bh_graph_start;
        $num_of_days = round($datediff / (60 * 60 * 24)) + 1;

        if ($num_of_days <= read_config_option('business_hours_max_days')) {
            for ($day=0; $day<$num_of_days; $day++ ) {
                $current_start_bh_time = mktime($bh_start_matches[1], $bh_start_matches[2], 0, date('m', $start_bh_time), date('d', $start_bh_time) + $day, date('Y',$start_bh_time));
                $current_end_bh_time   = mktime($bh_end_matches[1], $bh_end_matches[2], 0, date('m', $start_bh_time), date('d', $start_bh_time) + $day, date('Y', $start_bh_time));

                if ($current_start_bh_time < $bh_graph_start) {
                    $current_start_bh_time = $bh_graph_start;
                }

                if ($current_end_bh_time > $bh_graph_end) {
                    $current_end_bh_time = $bh_graph_end;
                }

                $data['graph_defs'] .= 'CDEF:officehours' . $day . '=a,POP,TIME,' . $current_start_bh_time . ',LT,1,0,IF,TIME,' . $current_end_bh_time . ',GT,1,0,IF,MAX,0,GT,0,1,IF' . RRD_NL;
                $data['graph_defs'] .= 'CDEF:dslimit' . $day . '=INF,officehours' . $day . ',*' . RRD_NL;

                if (preg_match('/[0-9A-Fa-f]{6,8}/',read_config_option('business_hours_color'))) {
                    $bh_color = read_config_option('business_hours_color');
                } else {
                    $bh_color = 'ccccccff';
                }

                if (date('N',$current_start_bh_time) < 6) {
                    $data['graph_defs'] .= 'AREA:dslimit' . $day . '#' . $bh_color . RRD_NL;
                }

                if ((date('N',$current_start_bh_time) > 5) && (read_config_option('business_hours_hideWeekends') == '')) {
                    $data['graph_defs'] .= 'AREA:dslimit' . $day . '#'.$bh_color . RRD_NL;
                }
            }
        }
    }

    return $data;
}
