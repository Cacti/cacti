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

require_once __DIR__ . '/CactiProcessLock.php';

/**
 * Resolves the effective logging verbosity for the current request.
 *
 * This mirrors the level resolution that cacti_log() performs: a selective
 * (per-file or per-plugin) debug override takes precedence, otherwise the
 * configured log_verbosity setting is used.  Callers can use the result to
 * skip assembling expensive debug strings when debug logging is not enabled.
 *
 * @return mixed The effective POLLER_VERBOSITY_* level.
 */
function cacti_effective_log_level() : mixed {
	$level = get_selective_log_level();

	if ($level == -1) {
		if (defined('POLLER_LOG_LEVEL') && POLLER_LOG_LEVEL != -1) { // @phpstan-ignore-line
			$level = POLLER_LOG_LEVEL;
		} else {
			$level = read_config_option('log_verbosity');
		}
	}

	return $level;
}

/**
 * Returns whether a Script Server debug line reaches cacti_log().
 *
 * @return bool True when the logger accepts the line
 */
function script_server_debug_logging_enabled() : bool {
	$poller_level = -1;

	if (defined('POLLER_LOG_LEVEL') && POLLER_LOG_LEVEL != -1) { // @phpstan-ignore-line
		$poller_level = POLLER_LOG_LEVEL;
	}

	return script_server_log_level_enabled(
		POLLER_VERBOSITY_DEBUG,
		$poller_level,
		get_selective_log_level(),
		read_config_option('log_verbosity')
	);
}

/**
 * Apply cacti_log() level precedence without constructing a log message.
 *
 * @param mixed $level           Requested message level
 * @param mixed $poller_level    Remote poller override, or -1
 * @param mixed $selective_level Selective debug override, or -1
 * @param mixed $verbosity       Global log verbosity
 *
 * @return bool True when the logger accepts the message
 */
function script_server_log_level_enabled(mixed $level, mixed $poller_level, mixed $selective_level, mixed $verbosity) : bool {
	if ($selective_level != -1) {
		return true;
	}

	if ($poller_level != -1) {
		$level = $poller_level;
	}

	if ($verbosity == POLLER_VERBOSITY_DEVDBG) {
		return $level == POLLER_VERBOSITY_DEVDBG || $level <= POLLER_VERBOSITY_LOW;
	}

	return $level <= $verbosity;
}

/**
 * Logs a Script Server request line at debug verbosity.
 *
 * The (potentially large) debug string is only assembled when DEBUG logging is
 * actually enabled, which keeps the Script Server's hot path cheap on a normal
 * production installation.
 *
 * @param int       $pid             The Script Server process id.
 * @param int       $ctr             The request counter.
 * @param string    $include_file    The script file named by the request.
 * @param string    $function        The function named by the request.
 * @param array     $parameter_array The parsed function parameters.
 * @param bool|null $enabled         A logging decision already made for this request.
 * @param string    $request         The request line, in which the secret input fields are found by position.
 */
function script_server_log_request(int $pid, int $ctr, string $include_file, string $function, array $parameter_array, ?bool $enabled = null, string $request = '') : void {
	if (!($enabled ?? script_server_debug_logging_enabled())) {
		return;
	}

	$masked = poller_redact_input_secrets($request)[0];

	// a secret input field is masked in the request line, where its position
	// is known, and the parameters are read again from that line
	if ($masked !== $request) {
		parseArgs(script_server_split_request($masked)[2], $parameter_array);
	}

	// mask the configured device credentials, then the SNMP auth fields
	$parameter_array = script_server_redact_args(script_server_redact_params($parameter_array));
	$include_file    = script_server_log_token(basename($include_file));
	$function        = script_server_log_token($function);

	cacti_log("DEBUG: PID[$pid] CTR[$ctr] INC: '" . $include_file .
		"' FUNC: '$function' PARMS: '" . implode('\', \'', $parameter_array) .
		"'", false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
}

/**
 * Lists the secret values in a Script Server request: its secret input
 * fields, and the arguments that the request log masks as device credentials.
 *
 * @param string $request The request line.
 * @param array  $item    The poller item of the request, when the caller has one.
 *
 * @return array|null The values, as the function receives them, or null when they are not known.
 */
function script_server_request_secrets(string $request, array $item = []) : ?array {
	$values = poller_redact_input_secrets($request, null, $item)[1];

	if ($values === null) {
		return null;
	}

	/** @var list<string> $params */
	$params = [];

	parseArgs(script_server_split_request($request)[2], $params);

	foreach ($params as $param) {
		// a device credential, as an argument or as a part of a colon delimited one
		foreach (array_merge([$param], explode(':', $param)) as $field) {
			if (script_server_redact_params([$field]) !== [$field]) {
				$values[] = $field;
			}
		}

		// the SNMP fields of a data query request, which script_server_redact_args()
		// masks: a version from 0 to 3, four numbers that can be empty, and the rest
		$fields = explode(':', $param, 6);

		if (count($fields) === 6 && $fields[5] !== '' && in_array($fields[0], ['0', '1', '2', '3'], true) && trim($fields[1] . $fields[2] . $fields[3] . $fields[4], '0123456789') === '') {
			$values = array_merge($values, [$fields[5]], explode(':', $fields[5]));
		}
	}

	return $values;
}

/**
 * Masks any device SNMP credential among Script Server arguments before they
 * are logged.
 *
 * The Script Server cannot tell which argument is a credential, so every
 * argument, and every colon separated field of one, is compared with the
 * credentials configured on the devices.
 *
 * @param array      $params  The parsed parameters.
 * @param array|null $secrets Credential values as keys, or null to load them once from the database.
 *
 * @return array The parameters with credentials masked.
 */
function script_server_redact_params(array $params, ?array $secrets = null) : array {
	static $known = null;

	if ($secrets === null) {
		if ($known === null) {
			$known = [];

			$rows = db_fetch_assoc('SELECT DISTINCT snmp_community, snmp_password, snmp_priv_passphrase FROM host');

			if (is_array($rows)) {
				foreach ($rows as $row) {
					foreach ($row as $value) {
						if ($value != '') {
							$known[$value] = true;
						}
					}
				}
			}
		}

		$secrets = $known;
	}

	foreach ($params as $index => $param) {
		$param = (string) $param;

		if (isset($secrets[$param])) {
			$params[$index] = '********';
		} elseif (str_contains($param, ':')) {
			$fields = explode(':', $param);

			foreach ($fields as $findex => $field) {
				if ($field != '' && isset($secrets[$field])) {
					$fields[$findex] = '********';
				}
			}

			$params[$index] = implode(':', $fields);
		}
	}

	return $params;
}

/**
 * Logs a Script Server response line at debug verbosity.
 *
 * As with script_server_log_request(), the debug string is only assembled when
 * DEBUG logging is actually enabled.
 *
 * The result is whatever the script function returned, so it may be null or
 * an array; it is only converted to a string once debug logging is known to
 * be on, so a non-string result can never fail the request.
 *
 * @param int       $pid     The Script Server process id.
 * @param int       $ctr     The request counter.
 * @param mixed     $result  The function result returned to the poller.
 * @param bool|null $enabled A logging decision already made for this request.
 * @param string    $request The request line, whose secret input fields are masked in the result.
 */
function script_server_log_response(int $pid, int $ctr, mixed $result, ?bool $enabled = null, string $request = '') : void {
	if (!($enabled ?? script_server_debug_logging_enabled())) {
		return;
	}

	if ($result === null) {
		$result = '';
	} elseif (!is_scalar($result)) {
		$encoded = json_encode($result, JSON_PARTIAL_OUTPUT_ON_ERROR);
		$result  = ($encoded !== false ? $encoded : print_r($result, true));
	}

	// a function can repeat a secret input field or a device credential of its
	// request in its result, and a result that was encoded above carries the
	// value as JSON writes it
	$values = script_server_request_secrets($request);

	foreach ($values ?? [] as $value) {
		$values[] = substr((string) json_encode($value), 1, -1);
	}

	$result = poller_redact_input_output((string) $result, $values);

	cacti_log("DEBUG: PID[$pid] CTR[$ctr] RESPONSE:'$result'", false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
}

/**
 * Resolve the per-request Script Server deadline.
 *
 * @param float $timeout Explicit timeout, or zero to use script_timeout
 *
 * @return float Timeout in seconds
 */
function script_server_timeout(float $timeout = 0.0) : float {
	if (is_finite($timeout) && $timeout > 0) {
		return $timeout;
	}

	$timeout = (float) read_config_option('script_timeout');

	return is_finite($timeout) && $timeout > 0 ? $timeout : 25.0;
}

/**
 * Terminate a Script Server, escalating when it does not stop promptly.
 *
 * @param mixed $process Script Server process
 *
 * @return void
 */
function script_server_terminate(mixed $process) : void {
	if (!is_resource($process)) {
		return;
	}

	@proc_terminate($process);
	$deadline = hrtime(true) + 100000000;

	do {
		$status = proc_get_status($process);

		if ($status === false || !$status['running']) {
			return;
		}

		usleep(10000);
	} while (hrtime(true) < $deadline);

	// SIGKILL on Unix; an immediate nonzero termination code on Windows.
	@proc_terminate($process, 9);
}

/**
 * Read one response while draining stderr and enforcing a deadline.
 *
 * @param array $pipes          Script Server pipes
 * @param mixed $proc_fd        Script Server process
 * @param bool  $worker_healthy Set false when the worker must be replaced
 * @param float $timeout        Deadline in seconds, or zero for script_timeout
 *
 * @return string|false A complete response without its line ending
 */
function script_server_read_response(array $pipes, mixed $proc_fd, bool &$worker_healthy, float $timeout = 0.0) : string|false {
	$worker_healthy = true;

	if (!is_resource($proc_fd) || !isset($pipes[1], $pipes[2]) || !is_resource($pipes[1]) || !is_resource($pipes[2])) {
		$worker_healthy = false;

		return false;
	}

	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);

	$buffer   = '';
	$deadline = hrtime(true) + (int) (script_server_timeout($timeout) * 1000000000);

	while (true) {
		$newline = strpos($buffer, "\n");

		if ($newline !== false) {
			$line     = substr($buffer, 0, $newline);
			$trailing = substr($buffer, $newline + 1);

			if ($trailing !== '') {
				$worker_healthy = false;
				script_server_terminate($proc_fd);
				cacti_log('WARNING: Script Server returned more than one response line, replacing worker', false, 'POLLER');

				return false;
			}

			if (str_ends_with($line, "\r")) {
				$line = substr($line, 0, -1);
			}

			if ($line === '' || strlen($line) > SCRIPT_SERVER_MAX_RESPONSE_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $line)) {
				$worker_healthy = false;
				script_server_terminate($proc_fd);
				cacti_log('WARNING: Script Server response violated the framing limit, replacing worker', false, 'POLLER');

				return false;
			}

			return $line;
		}

		if (strlen($buffer) > SCRIPT_SERVER_MAX_RESPONSE_LENGTH + 1) {
			$worker_healthy = false;
			script_server_terminate($proc_fd);
			cacti_log('WARNING: Script Server response exceeded the framing limit, replacing worker', false, 'POLLER');

			return false;
		}

		$remaining = $deadline - hrtime(true);

		if ($remaining <= 0) {
			$worker_healthy = false;
			script_server_terminate($proc_fd);
			cacti_log('WARNING: Script Server request timed out, replacing worker', false, 'POLLER');

			return false;
		}

		$read         = [$pipes[1], $pipes[2]];
		$write        = null;
		$except       = null;
		$seconds      = intdiv($remaining, 1000000000);
		$microseconds = intdiv($remaining % 1000000000, 1000);

		try {
			$ready = @stream_select($read, $write, $except, $seconds, $microseconds);
		} catch (ValueError $e) {
			$ready = false;
		}

		if ($ready === false) {
			// Windows cannot select() anonymous pipes. Both streams remain
			// non-blocking, so polling here cannot deadlock the worker.
			$read = [$pipes[1], $pipes[2]];
			usleep((int) min(10000, max(1, intdiv($remaining, 1000))));
		} elseif ($ready === 0) {
			continue;
		}

		foreach ($read as $stream) {
			$read_length = ($stream === $pipes[1])
				? max(1, SCRIPT_SERVER_MAX_RESPONSE_LENGTH + 2 - strlen($buffer))
				: 8192;
			$chunk = stream_get_contents($stream, $read_length);

			if ($stream === $pipes[1] && $chunk !== false && $chunk !== '') {
				$buffer .= $chunk;
			}
		}

		$status = proc_get_status($proc_fd);

		if (($status === false || !$status['running']) && feof($pipes[1]) && !str_contains($buffer, "\n")) {
			$worker_healthy = false;
			cacti_log('WARNING: Script Server exited before completing a response, replacing worker', false, 'POLLER');

			return false;
		}
	}
}

/**
 * Select bounded, selectable process streams for the native platform.
 *
 * @return array<int, list<string>>
 */
function script_server_process_descriptors() : array {
	// PHP creates selectable socket pairs on Windows. Anonymous pipe handles
	// cannot be selected there, so a silent worker can otherwise block a read.
	if (PHP_OS_FAMILY === 'Windows') {
		return [0 => ['socket'], 1 => ['socket'], 2 => ['socket']];
	}

	return [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
}

/**
 * Start a Script Server and validate its framed startup response.
 *
 * @param string     $environment     cmd, spine, realtime, or other
 * @param int|string $poller_id       Data collector or real-time request identifier
 * @param string     $connection_mode online, offline or recovery (started as online)
 * @param float      $timeout         Startup deadline, or zero for script_timeout
 *
 * @return array{0: mixed, 1: array|false, 2: bool} Process, pipes, and ready state
 */
function script_server_open(string $environment, int|string $poller_id, string $connection_mode = 'online', float $timeout = 0.0) : array {
	if (!function_exists('proc_open')) {
		return [false, false, false];
	}

	$descriptors = script_server_process_descriptors();
	$command     = [
		poller_php_binary(read_config_option('path_php_binary')),
		'-q',
		CACTI_PATH_BASE . '/script_server.php',
		'--environ=' . $environment,
		'--poller=' . $poller_id,
		'--mode=' . $connection_mode
	];
	$process = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);

	if (!is_resource($process)) {
		return [false, false, false];
	}

	$healthy = true;
	$banner  = script_server_read_response($pipes, $process, $healthy, $timeout);

	$expected_banner = 'PHP Script Server has Started - Parent is ' . $environment;

	if (!$healthy || $banner !== $expected_banner) {
		script_server_close($process, $pipes, false);

		return [false, false, false];
	}

	return [$process, $pipes, true];
}

/**
 * Stop a Script Server and release all process resources.
 *
 * @param mixed       $process  Script Server process
 * @param array|false $pipes    Script Server pipes
 * @param bool        $graceful Send the protocol shutdown request first
 *
 * @param-out false $pipes
 *
 * @return void
 */
function script_server_close(mixed &$process, array|false &$pipes, bool $graceful = true) : void {
	$pending  = [];
	$deadline = 0;

	if (is_array($pipes) && $graceful && isset($pipes[0]) && is_resource($pipes[0])) {
		$deadline = hrtime(true) + 1000000000;
		@fwrite($pipes[0], "quit\r\n");
		@fflush($pipes[0]);

		// A worker that has served work exits on quit without a reply, and an
		// idle one acknowledges it first, so no reply is awaited: any output is
		// drained below with the rest of the shutdown output.
		if (is_resource($process) && isset($pipes[1], $pipes[2]) && is_resource($pipes[1]) && is_resource($pipes[2])) {
			@stream_set_blocking($pipes[1], false);
			@stream_set_blocking($pipes[2], false);

			$pending = [1 => $pipes[1], 2 => $pipes[2]];
		}
	}

	if (is_resource($process)) {
		$status = proc_get_status($process);

		// Let database close and shutdown callbacks finish within the
		// original shutdown budget, draining both streams so final output
		// cannot deadlock the worker.
		while ($pending && $status !== false && $status['running'] && hrtime(true) < $deadline) {
			$read      = $pending;
			$write     = $except = null;
			$remaining = max(0, $deadline - hrtime(true));

			try {
				$ready = @stream_select($read, $write, $except, intdiv($remaining, 1000000000), intdiv($remaining % 1000000000, 1000));
			} catch (ValueError $e) {
				$ready = false;
			}

			if ($ready === false) {
				// Windows cannot select() anonymous pipes. Both streams are
				// non-blocking, so polling them here cannot stall shutdown.
				$read = $pending;
				usleep((int) min(10000, max(1, intdiv($remaining, 1000))));
			}

			foreach ($read as $key => $pipe) {
				@fread($pipe, 8192);

				if (feof($pipe)) {
					unset($pending[$key]);
				}
			}
			$status = proc_get_status($process);
		}

		if ($status !== false && $status['running']) {
			script_server_terminate($process);
		}
	}

	if (is_array($pipes)) {
		foreach ($pipes as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}
	}

	if (is_resource($process)) {
		proc_close($process);
	}

	$process = false;
	$pipes   = false;
}

/**
 * Replace a worker whose response timed out or violated the protocol.
 *
 * @param mixed       $process         Script Server process
 * @param array|false $pipes           Script Server pipes
 * @param bool        $using_process   Whether the replacement is ready
 * @param string      $environment     cmd, spine, realtime, or other
 * @param int|string  $poller_id       Data collector or real-time request identifier
 * @param string      $connection_mode online, offline or recovery (started as online)
 * @param float       $timeout         Startup deadline, or zero for script_timeout
 *
 * @return bool True when the replacement worker is ready
 */
function script_server_replace(mixed &$process, array|false &$pipes, bool &$using_process, string $environment, int|string $poller_id, string $connection_mode = 'online', float $timeout = 0.0) : bool {
	script_server_close($process, $pipes, false);

	[$process, $pipes, $using_process] = script_server_open($environment, $poller_id, $connection_mode, $timeout);

	return $using_process;
}

/**
 * Masks a device's SNMP credentials in a poller command before it is logged.
 *
 * @param string $string The command or argument string.
 * @param array  $item   A poller_item or host row carrying the SNMP credential columns.
 * @param array  $values Further secret values to mask, such as the secret input fields of a script.
 *
 * @return string The string with each non-empty credential masked.
 */
function poller_redact_snmp_secrets(string $string, array $item, array $values = []) : string {
	$secrets = [];

	foreach (['snmp_community', 'snmp_password', 'snmp_priv_passphrase'] as $column) {
		$values[] = $item[$column] ?? '';
	}

	foreach ($values as $value) {
		if ($value == '') {
			continue;
		}

		// the command line carries each credential as cacti_escapeshellarg()
		// or cacti_escapeshellarg_cmd() wrote it, so mask every form either
		// can produce on unix and win32, not just the stored value
		$value   = (string) $value;
		$bases   = [$value, str_replace(["\n", "\r"], '', $value)];
		$cmd     = str_replace(['"', '&', '|', '^', '<', '>', '(', ')'], '', $bases[1]);
		$bases[] = $cmd;
		$bases[] = str_replace('%', '', $cmd);

		foreach ($bases as $base) {
			$secrets[] = $base;
			$secrets[] = str_replace("'", "'\\''", $base);
			$secrets[] = str_replace(CACTI_ESCAPE_CHARACTER, '\\' . CACTI_ESCAPE_CHARACTER, $base);
		}
	}

	$secrets = array_unique(array_filter($secrets, function (string $secret) : bool {
		return $secret !== '';
	}));

	if (!cacti_sizeof($secrets)) {
		return $string;
	}

	// longest first, so a credential that contains another is masked whole
	usort($secrets, function (string $a, string $b) : int {
		return strlen($b) - strlen($a);
	});

	return str_replace($secrets, '********', $string);
}

/**
 * Tells whether a data input field holds a secret that the log must not show.
 *
 * A field is secret when its special type code is one of the SNMP credentials
 * that poller_redact_snmp_secrets() masks, or when its data name reads like a
 * credential, in any case:
 *
 * - pass (password, passphrase), pwd, secret, token, credential, community,
 *   bearer, psk, or an api, auth, private, access or ssh key, anywhere in the
 *   name, so that a prefix, a suffix or a number does not change the answer;
 * - a name that ends in _pw;
 * - as the whole name, so that power or author do not count: pw, cred, creds,
 *   auth, authorization, auth_header, http_auth, basic_auth, authpw, privpw,
 *   jwt, otp, or an encryption, shared, client or signing key.
 *
 * A name that contains one of the first words and is not known to be harmless
 * is secret.  The names that are known to be harmless are listed below, and
 * count only as the whole name.  A field named key alone is not secret; it
 * often names an index.  A name that cannot be tested is taken as secret.
 *
 * @param string $data_name The data name of the input field.
 * @param string $type_code The special type code of the input field.
 *
 * @return bool True when the value of the field is masked in the log.
 */
function poller_input_field_is_secret(string $data_name, string $type_code) : bool {
	if (in_array(strtolower($type_code), ['snmp_community', 'snmp_password', 'snmp_priv_passphrase'], true)) {
		return true;
	}

	// names that contain pass, pwd or token and hold no credential
	if (in_array(strtolower($data_name), ['passive', 'bypass', 'compass', 'passthrough', 'pass_count', 'token_count', 'token_type', 'tokens', 'pwd_dir'], true)) {
		return false;
	}

	return preg_match('/pass|pwd|secret|token|credential|community|bearer|psk|(?:api|auth|priv(?:ate)?|access|ssh)_?key|_pw$|^(?:pw|creds?|auth|authorization|auth_header|http_auth|basic_auth|authpw|privpw|jwt|otp|(?:encryption|shared|client|signing)_?key)$/i', $data_name) !== 0;
}

/**
 * Builds the patterns that find the secret input fields of one data input
 * method in a command made from its input string.
 *
 * get_full_script_path() writes every field value as one quoted word and
 * leaves the rest of the input string as it is, so the place of a field in
 * the command follows from the input string alone.  The pattern is made with
 * the same substitution, with a marker for each value.
 *
 * @param string $input_string The input string of the data input method.
 * @param array  $fields       Its input fields, as rows with data_name and type_code.
 *
 * @return array pattern matches a whole command of the method, with one group
 *               per secret field, and is empty when it cannot be built; secret
 *               tells whether it has such a group; prefix matches the start of
 *               its commands up to the first field, and is empty when that
 *               start does not name a script.
 */
function poller_secret_input_pattern(string $input_string, array $fields) : array {
	$values  = [];
	$secrets = [];

	foreach (array_values($fields) as $index => $field) {
		$values[$field['data_name']] = "'\x01" . $index . "\x01'";
		$secrets[$index]             = poller_input_field_is_secret($field['data_name'], (string) $field['type_code']);
	}

	// the path tokens hold local configuration, so the pattern takes any text there
	$values += ['path_cacti' => "\x02", 'path_snmpget' => "\x02", 'path_php_binary' => "\x02"];

	// get_full_script_path() removes the tokens that no field resolves
	$resolved = preg_replace('/(<[A-Za-z0-9_]+>)+/', '', substitute_script_path($input_string, $values));
	$command  = preg_quote(trim($resolved ?? ''), '/');

	// a value as cacti_escapeshellarg() quotes it on unix or win32; it is
	// absent when the data source has no value for the field
	$value  = '(?:\'[^\']*+(?:\'\\\\\'\'[^\']*+)*+\'|"[^"]*")?';
	$secret = false;

	$pattern = preg_replace_callback("/(?:'\x01\d+\x01')+|\x02/", function (array $match) use ($secrets, $value, &$secret) : string {
		if ($match[0] === "\x02") {
			return '.*?';
		}

		// fields with nothing between them are taken as one run: when one of
		// them has no value the others move up, so a secret field makes the
		// whole run secret.  Every second part of the run is the index of a field.
		$run   = explode("\x01", $match[0]);
		$group = false;

		for ($part = 1; $part < count($run); $part += 2) {
			$group = $group || $secrets[(int) $run[$part]];
		}

		$secret = $secret || $group;

		return str_repeat($group ? '(' . $value . ')' : $value, intdiv(count($run), 2));
	}, $command);

	// a pattern that cannot be built is one that cannot be evaluated
	if ($resolved === null || $pattern === null) {
		return ['pattern' => '', 'secret' => true, 'prefix' => ''];
	}

	// the text before the first field names the script of the method
	$prefix = str_replace("\x02", '.*?', (string) strstr($command, "'\x01", true));

	return [
		'pattern' => '/^\s*' . $pattern . '\s*$/Ds',
		'secret'  => $secret,
		'prefix'  => $secret && trim(str_replace('.*?', '', $prefix)) !== '' ? '/^\s*' . $prefix . '/s' : '',
	];
}

/**
 * Returns the word of an input string that names its script: the file name
 * of the last word before the first field that is written as it is.
 *
 * get_full_script_path() copies the text of an input string outside its
 * fields, so the same word stands in every command made from it, and finds
 * the methods that can have made a command without trying them all.  The
 * method of an input string without such a word is compared with every
 * command.
 *
 * @param string $input_string The input string of the data input method.
 *
 * @return string The file name, or an empty string when no word names a script.
 */
function poller_secret_input_key(string $input_string) : string {
	$key = '';

	foreach (explode(' ', strtr($input_string, "\t\r\n", '   ')) as $word) {
		$tokens = str_replace(['<path_cacti>', '<path_snmpget>', '<path_php_binary>'], '', $word);

		// the first field ends the part that names the script
		if (str_contains($tokens, '<')) {
			break;
		}

		$name = strrchr(strtr($word, '\\', '/'), '/');
		$name = $name === false ? $word : substr($name, 1);

		if ($name !== '' && !str_contains($name, '<')) {
			$key = $name;
		}
	}

	return $key;
}

/**
 * Returns the script and Script Server data input methods by the word that
 * names their script, those with a secret input field apart from the others.
 *
 * The methods do not depend on the data sources, so they are read once and
 * kept for the life of the poller process, which ends with the poller run.
 * A read that fails is not kept, and is tried again after a minute.
 *
 * A remote poller receives the two tables with the full sync only, while its
 * poller items arrive when they are saved, so its own copy can be older than
 * its commands.  It reads the methods from the main database, and has no
 * list while that database cannot be reached.
 *
 * The log notes once for the process that there is no list.
 *
 * @return array|null The methods by id, and the ids of those with (keys) and without (plain) a secret field by script word, or null when there is no list.
 */
function poller_secret_input_methods() : ?array {
	global $config, $remote_db_cnn_id;

	static $found  = null;
	static $warned = false;
	static $retry  = 0;

	if ($found !== null) {
		return $found;
	}

	$remote  = ($config['poller_id'] ?? 1) > 1;
	$db_conn = $remote ? $remote_db_cnn_id : false;
	$rows    = false;

	// one statement a minute at most while the read fails, and none from a
	// remote poller that has no connection to its main database
	if ((!$remote || is_object($db_conn)) && time() >= $retry) {
		$rows = db_fetch_assoc_prepared("SELECT di.id, di.input_string, dif.data_name, dif.type_code
			FROM data_input AS di
			INNER JOIN data_input_fields AS dif
			ON dif.data_input_id = di.id
			WHERE di.type_id IN (?, ?)
			AND dif.input_output = 'in'",
			[DATA_INPUT_TYPE_SCRIPT, DATA_INPUT_TYPE_PHP_SCRIPT_SERVER], false, $db_conn);

		$retry = time() + 60;
	}

	if (!is_array($rows)) {
		if (!$warned) {
			$warned = true;

			cacti_log('WARNING: Unable to read the Data Input Methods.  Every quoted argument of a script is masked in the log until they can be read.', false, 'POLLER');
		}

		return null;
	}

	$methods = [];
	$keys    = [];
	$plain   = [];

	foreach ($rows as $row) {
		$methods[$row['id']]['input_string'] = (string) $row['input_string'];
		$methods[$row['id']]['fields'][]     = $row;
	}

	foreach ($methods as $id => $method) {
		$key = poller_secret_input_key($method['input_string']);

		foreach ($method['fields'] as $field) {
			if (str_contains($method['input_string'], '<' . $field['data_name'] . '>') && poller_input_field_is_secret((string) $field['data_name'], (string) $field['type_code'])) {
				$keys[$key][] = $id;

				continue 2;
			}
		}

		$plain[$key][] = $id;
	}

	$found = ['methods' => $methods, 'keys' => $keys, 'plain' => $plain];

	return $found;
}

/**
 * Returns the patterns of the methods that can have made a command: those
 * whose script is named by a word of the command, and those that name none.
 *
 * A pattern is built when the first command of its method is logged.
 *
 * @param string $command The command of a poller item, as it is run.
 * @param bool   $all     Whether the methods without a secret field are wanted as well.
 *
 * @return array|null One poller_secret_input_pattern() per method, or null when there is no list of methods.
 */
function poller_secret_input_patterns(string $command, bool $all = false) : ?array {
	static $built = [];

	$found = poller_secret_input_methods();

	if ($found === null) {
		return null;
	}

	$ids   = [];
	$names = [''];

	foreach (explode(' ', strtr($command, "\t\r\n", '   ')) as $word) {
		$name = strrchr(strtr($word, '\\', '/'), '/');
		$name = $name === false ? $word : substr($name, 1);

		if ($name !== '') {
			$names[] = $name;
		}
	}

	foreach ($all ? ['keys', 'plain'] : ['keys'] as $kind) {
		foreach ($names as $name) {
			$ids = array_merge($ids, $found[$kind][$name] ?? []);
		}
	}

	$patterns = [];

	foreach (array_unique($ids) as $id) {
		$built[$id] ??= poller_secret_input_pattern($found['methods'][$id]['input_string'], $found['methods'][$id]['fields']);

		$patterns[] = $built[$id];
	}

	return $patterns;
}

/**
 * Masks the secret input fields of a script or Script Server command before
 * it is logged.
 *
 * A field is found by its position in the command and not by its value, so a
 * short or common value does not change the rest of the line.  A command that
 * starts like the commands of a method with a secret field, and that no such
 * method produces, was made from another input string or by a method without
 * a secret field that runs the same script.  The text does not tell which,
 * and the place of its fields is not known, so each of its quoted words is
 * masked.  The same holds when a pattern cannot be evaluated, and for every
 * command while there is no list of methods.
 *
 * A command that no current method produces can have been made from an
 * earlier input string of its method, so each of its quoted words is masked
 * as well.  The items of a script Data Query are run by the same poller
 * actions and are not made from an input string, so this does not hold for a
 * command that is known to be one of a Data Query: the command of an item
 * whose data source has one.  Where the origin of a command is not known, as
 * in the Script Server itself, it is taken as made from an input string.
 *
 * When the words of a command cannot be found, the command is withheld whole
 * and no values are returned, so that the caller withholds the output of the
 * script too.
 *
 * @param string     $command  The command of a poller item, as it is run.
 * @param array|null $patterns Rows from poller_secret_input_pattern(), or null to find them in the list of methods.
 * @param array      $item     The poller item that is run (arg1), with the snmp_query_id of its data source when that is known.
 *
 * @return array The command with each non-empty secret field masked, and the values of those fields as the script receives them, or null when they are not known.
 */
function poller_redact_input_secrets(string $command, ?array $patterns = null, array $item = []) : array {
	$spans   = [];
	$known   = false;
	$matched = false;
	$from    = null;

	// the item tells the origin of its own command only
	$query = isset($item['snmp_query_id'], $item['arg1']) && $item['snmp_query_id'] > 0 && $item['arg1'] === $command;

	$patterns ??= poller_secret_input_patterns($command, !$query);

	if ($patterns === null) {
		$patterns = [];
		$from     = 0;
	}

	foreach ($patterns as $pattern) {
		$found = $pattern['pattern'] === '' ? false : preg_match($pattern['pattern'], $command, $matches, PREG_OFFSET_CAPTURE);

		if ($found === 1) {
			$matched = true;

			// a method without a secret field does not tell where the fields are
			$known = $known || $pattern['secret'];

			foreach (array_slice($matches, 1) as [$word, $offset]) {
				$spans[$offset] = strlen($word);
			}
		} elseif ($found === false) {
			$from = 0;
		} elseif ($pattern['prefix'] !== '' && preg_match($pattern['prefix'], $command, $matches) !== 0) {
			$from = min($from ?? PHP_INT_MAX, strlen($matches[0] ?? ''));
		}
	}

	if (!$query && !$matched) {
		$from = 0;
	}

	if ($from !== null && ($from === 0 || !$known)) {
		// every word that cacti_escapeshellarg() can have quoted
		if (preg_match_all('/\'[^\']*+(?:\'\\\\\'\'[^\']*+)*+\'|"[^"]*"/', $command, $matches, PREG_OFFSET_CAPTURE, $from) === false) {
			return ['********', null];
		}

		foreach ($matches[0] as [$word, $offset]) {
			$spans[$offset] = strlen($word);
		}
	}

	// last field first, so the offsets of the fields before it stay valid
	krsort($spans);

	$values = [];

	foreach ($spans as $offset => $length) {
		// an empty value is two quotes and stays as it is
		if ($length > 2) {
			$word     = substr($command, $offset, $length);
			$value    = substr($word, 1, -1);
			$values[] = $word[0] === "'" ? str_replace("'\\''", "'", $value) : $value;
			$command  = substr_replace($command, $word[0] . '********' . $word[0], $offset, $length);
		}
	}

	return [$command, $values];
}

/**
 * Masks the secret input fields of a script, and the device credentials, in
 * the output that it wrote.
 *
 * A script can repeat a value that it was given, for example in an error
 * message.  The output has no fixed form, so here the values are masked where
 * they occur.  A value of fewer than four characters is too common to replace
 * without changing other text, so output that contains one is withheld whole.
 * So is all output when the values are not known.
 *
 * @param string     $output The standard output or standard error of the script.
 * @param array|null $values The values from poller_redact_input_secrets(), or null when they are not known.
 * @param array      $item   The poller item or device row with the SNMP credentials.
 *
 * @return string The output with each value masked.
 */
function poller_redact_input_output(string $output, ?array $values, array $item = []) : string {
	if ($values === null) {
		return $output === '' ? '' : '********';
	}

	foreach ($values as $value) {
		if ($value !== '' && strlen($value) < 4 && str_contains($output, $value)) {
			return '********';
		}
	}

	// one pass for both sets, so that a value that contains another is masked whole
	return poller_redact_snmp_secrets($output, $item, $values);
}

/**
 * Returns the command and the reply of a script or Script Server poller item
 * as the log shows them.
 *
 * The secret input fields are masked by position, then the device credentials
 * in every escaped form, then the SNMP auth fields.  The reply is masked as
 * the script wrote it, since the validation can change a value that the
 * script repeats; a reply without such a value is shown as it was validated.
 *
 * A caller calls this only when it writes a line.
 *
 * @param string $command The command of the item, as it is run.
 * @param array  $item    The poller item or device row with the SNMP credentials, and the
 *                        snmp_query_id of the data source of a poller item when that is known.
 * @param string $reply   The reply of the script, as it came.
 * @param mixed  $output  The reply after its validation.
 * @param string $stored  An earlier reply of the same command, masked like the new one.
 *
 * @return array The command, the reply and the earlier reply to log.
 */
function poller_redact_script_item(string $command, array $item, string $reply, mixed $output, string $stored = '') : array {
	[$command, $values] = poller_redact_input_secrets($command, null, $item);

	$masked = poller_redact_input_output($reply, $values, $item);

	return [
		script_server_redact_command(poller_redact_snmp_secrets($command, $item)),
		$masked !== $reply ? $masked : (string) $output,
		poller_redact_input_output($stored, $values, $item),
	];
}

/**
 * Returns whether cacti_log() writes a line of the given level, so that a
 * caller can leave out the work for a line that is dropped.
 *
 * @param mixed $level The level that the line is logged with, or an empty string for a line of every level.
 *
 * @return bool True when the logger accepts the line.
 */
function poller_log_level_enabled(mixed $level) : bool {
	// the level of the poller replaces the level of its lines, as in cacti_log()
	$poller_level = defined('POLLER_LOG_LEVEL') ? POLLER_LOG_LEVEL : -1;

	if ($level === '' && $poller_level == -1) {
		return true;
	}

	return script_server_log_level_enabled($level, $poller_level, get_selective_log_level(), read_config_option('log_verbosity'));
}

/**
 * exec_poll - executes a command and returns its output
 *
 * @param string $command The command to execute
 * @param int    $timeout The command timeout
 * @param array  $item    The poller item, whose SNMP credentials are masked when the command is logged
 *
 * @return string The output of $command after execution
 */
function exec_poll(string $command, int $timeout = 5, array $item = []) : string {
	$output = [];
	$return = 0;

	// the command, its output and its stderr can carry the device credentials,
	// so they are masked, but only when a failure is logged; a secret input
	// field is masked by its position in the command, and by its value in
	// what the script wrote
	$redact = function (string $string) use ($command, $item) : string {
		[$masked, $values] = poller_redact_input_secrets($command, null, $item);

		return $string === $command ? poller_redact_snmp_secrets($masked, $item) : poller_redact_input_output($string, $values, $item);
	};

	exec_with_timeout($command, $output, $return, $timeout, $redact);

	if ($return != 0) {
		cacti_log(sprintf('WARNING: Script:%s, ErrorCode:%d, Output:%s', $redact($command), $return, $redact(implode(',', $output))), false, 'POLLER');
	}

	// the result is the first line of output, as 1.2.x reads it; the line
	// exec_with_timeout() returns is the last one, which is empty when the
	// script ends its output with a newline
	$data = $output[0] ?? '';

	if ($data == '') {
		return 'U';
	} else {
		return $data;
	}
}

/**
 * exec_poll_php - sends a command to the php script server and returns the output
 *
 * @param string      $command             The command to send to the php script server
 * @param bool        $using_proc_function Whether or not this version of php is making use
 *                                         of the proc_open() and proc_close() functions (php 4.3+)
 * @param array|false $pipes               The array of r/w pipes returned from proc_open()
 * @param mixed       $proc_fd             The file descriptor returned from proc_open()
 *
 * @param float $timeout        Per-request deadline, or zero for script_timeout
 * @param bool  $worker_healthy Set false when the worker must be replaced
 * @param array $item           The poller item of the command, for the masking of what is logged
 *
 * @return string The output of $command after execution against the php script server
 */
function exec_poll_php(string $command, bool $using_proc_function, array|false $pipes, mixed $proc_fd, float $timeout = 0.0, bool &$worker_healthy = true, array $item = []) : string {
	$output         = '';
	$worker_healthy = true;

	/* Every execution path shares the Script Server language boundary.
	 * Refuse data that cannot be represented as one bounded request. */
	if (strlen($command) > SCRIPT_SERVER_MAX_REQUEST_LENGTH || strpbrk($command, "\r\n") !== false) {
		cacti_log('WARNING: Script Server request of ' . strlen($command) . ' bytes exceeds the ' . SCRIPT_SERVER_MAX_REQUEST_LENGTH . ' byte limit or contains a line break, returning U', false, 'POLLER');

		return 'U';
	}

	/* The worker treats a blank line as an idle liveness check and sends no
	 * reply, so waiting for one would time out and retire a healthy worker. */
	if (trim($command) === '') {
		cacti_log('WARNING: Script Server request is empty, returning U', false, 'POLLER');

		return 'U';
	}

	// execute using php process
	if ($using_proc_function) {
		if (is_resource($proc_fd) && is_array($pipes)) {
			/* $pipes now looks like this:
			 * 0 => writeable handle connected to child stdin
			 * 1 => readable handle connected to child stdout
			 * 2 => any error output will be sent to child stderr */

			// send command to the php server
			$request = $command . "\r\n";

			if (!isset($pipes[0]) || !is_resource($pipes[0]) || fwrite($pipes[0], $request) !== strlen($request) || !fflush($pipes[0])) {
				$worker_healthy = false;
				script_server_terminate($proc_fd);

				return 'U';
			}

			$output = script_server_read_response($pipes, $proc_fd, $worker_healthy, $timeout);

			if ($output === false) {
				return 'U';
			}

			if ($output === 'PHP Script Server Shutdown request received, exiting') {
				$worker_healthy = false;

				return 'U';
			}

			if (str_contains($output, 'ERROR')) {
				return 'U';
			}
		} else {
			$worker_healthy = false;

			return 'U';
		}
		// execute the old fashion way
	} else {
		require_once __DIR__ . '/script_server.php';

		/** @var list<string> $arguments */
		$arguments = [];

		if (!parseArgs($command, $arguments) || count($arguments) < 2 || !is_string($arguments[1]) || !script_server_function_name_is_valid($arguments[1])) {
			return 'U';
		}

		$script = script_server_resolve_include($arguments[0], script_server_allowed_roots());

		if ($script === false) {
			return 'U';
		}

		// the script can repeat a secret of its request in what it writes to
		// standard error, which is logged when the script fails
		$redact = function (string $string) use ($command, $item) : string {
			return poller_redact_input_output($string, script_server_request_secrets($command, $item));
		};

		/* A Script Server script run on its own calls its own function with
		 * the arguments after the script path, so the function name selects
		 * nothing here and is left out; passing it would shift every argument
		 * by one. */
		$command = array_merge([
			poller_php_binary(read_config_option('path_php_binary')),
			'-q',
			$script
		], array_slice($arguments, 2));
		$return_code = 0;
		$lines       = [];
		$output      = exec_with_timeout(
			$command,
			$lines,
			$return_code,
			(int) ceil(script_server_timeout($timeout)),
			$redact,
			SCRIPT_SERVER_MAX_RESPONSE_LENGTH + 2
		);

		if ($return_code != 0 || $output === null || $output === false) {
			return 'U';
		}

		if ($lines !== [] && end($lines) === '') {
			array_pop($lines);
		}

		if (count($lines) !== 1) {
			return 'U';
		}

		if (str_ends_with($lines[0], "\r")) {
			$lines[0] = substr($lines[0], 0, -1);
		}

		$output = script_server_normalize_response($lines[0]);
	}

	return (string) $output;
}

/**
 * exec_background - executes a program in the background so that php can continue
 * to execute code in the foreground.
 *
 * @param string       $filename      The full pathname to the script to execute
 * @param string|array $args          Any additional arguments. Arrays are escaped per-element via cacti_escapeshellarg.
 * @param string|array $redirect_args Any additional arguments for file re-direction.  Otherwise output goes to /dev/null
 */
function exec_background(string $filename, string|array $args = '', string|array $redirect_args = '') : void {
	global $debug;

	if (is_array($args)) {
		$args = implode(' ', array_map(cacti_escapeshellarg(...), $args));
	}

	/* redirect_args intentionally bypass escapeshellarg because they contain
	 * shell operators (>, 2>&1, etc.) that must be passed through literally.
	 * Only hardcoded redirect strings should be passed here, never user input. */
	if (is_array($redirect_args)) {
		$redirect_args = implode(' ', $redirect_args);
	}

	cacti_log("DEBUG: About to Spawn a Remote Process [CMD: $filename, ARGS: $args]", true, 'POLLER', ($debug ? POLLER_VERBOSITY_NONE : POLLER_VERBOSITY_DEBUG));

	if ($filename != '') {
		if (file_exists($filename)) {
			if (CACTI_SERVER_OS == 'win32') {
				if (!file_escaped($filename)) {
					$filename = cacti_escapeshellcmd($filename);
				}

				if ($redirect_args == '') {
					pclose(popen('start "Cactiplus" /I ' . $filename . ' ' . $args, 'r'));
				} else {
					pclose(popen('start "Cactiplus" /I ' . $filename . ' ' . $args . ' ' . $redirect_args, 'r'));
				}
			} elseif ($redirect_args == '') {
				// filename is user-influenced (e.g. a configured PHP/script binary
				// path) and was passed to the shell unescaped on non-win32; escape
				// it like every other argument here.
				$safe_filename = cacti_escapeshellarg($filename);

				exec($safe_filename . ' ' . $args . ' > /dev/null 2>&1 &');
			} else {
				$safe_filename = cacti_escapeshellarg($filename);

				exec($safe_filename . ' ' . $args . ' ' . $redirect_args . ' &');
			}
		}
	} else {
		cacti_log('WARNING: Empty filename sent to exec_background()', false, 'POLLER');
		cacti_debug_backtrace('POLLER');
	}
}

/**
 * Starts a background process without invoking an operating-system shell.
 *
 * @param string      $filename  Absolute path to an executable file.
 * @param array       $args      Individual command arguments passed directly to the executable.
 * @param string|null $server_os Server operating system, or null to use the Cacti runtime value.
 *
 * @return bool True when the child process was started, otherwise false.
 */
function exec_background_process(string $filename, array $args = [], ?string $server_os = null) : bool {
	if (str_contains($filename, "\0")) {
		cacti_log('WARNING: Refusing to start an invalid background executable', false, 'POLLER');

		return false;
	}

	$filename = realpath($filename);

	if ($filename === false || !is_file($filename) || !is_executable($filename)) {
		cacti_log('WARNING: Refusing to start an invalid background executable', false, 'POLLER');

		return false;
	}

	$server_os ??= CACTI_SERVER_OS;
	$null_device = $server_os == 'win32' ? 'NUL' : '/dev/null';
	$descriptors = [
		0 => ['file', $null_device, 'r'],
		1 => ['file', $null_device, 'a'],
		2 => ['file', $null_device, 'a']
	];
	$command = array_merge([$filename], array_map(strval(...), $args));
	$process = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);

	if (!is_resource($process)) {
		cacti_log('WARNING: Unable to start a background process', false, 'POLLER');

		return false;
	}

	unset($process);

	return true;
}

/**
 * Configures a long-running Unix parent to let the kernel reap child exits.
 *
 * @param string|null   $server_os      Server operating system, or null to use the Cacti runtime value.
 * @param callable|null $signal_handler Optional signal handler used by tests.
 *
 * @return bool True when automatic child reaping was enabled, otherwise false.
 */
function poller_enable_child_reaping(?string $server_os = null, ?callable $signal_handler = null) : bool {
	$server_os ??= CACTI_SERVER_OS;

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
 * Selects the configured PHP executable or the currently running PHP binary.
 *
 * @param string|null $configured_binary Configured PHP executable path.
 *
 * @return string PHP executable path.
 */
function poller_php_binary(?string $configured_binary) : string {
	return empty($configured_binary) ? PHP_BINARY : $configured_binary;
}

/**
 * Builds the discrete arguments used to start the main poller from cactid.
 *
 * @param string $base_path Cacti installation path.
 * @param bool   $debug     Whether debug output is enabled.
 *
 * @return array Poller command arguments.
 */
function poller_cactid_arguments(string $base_path, bool $debug) : array {
	$args = ['-q', $base_path . '/poller.php', '--force'];

	if ($debug) {
		$args[] = '--debug';
	}

	return $args;
}

/**
 * exec_with_timeout - Execute a command and return it's output. Either wait until the
 * command exits or the timeout has expired.
 *
 * @param string|array  $cmd              Command to execute. Array commands bypass the shell.
 * @param array         $output           A return array of output.
 * @param int           $return_code      The return code from the script
 * @param int           $timeout          Timeout in seconds.
 * @param callable|null $redact           Masks credentials in the command and stderr before they are logged; called only when a line is written.
 * @param int           $max_output_bytes Maximum stdout bytes, or zero for unlimited.
 *
 * @return mixed Either the last line of output or false on error
 */
function exec_with_timeout(string|array $cmd, array &$output, int &$return_code, int $timeout = 5, ?callable $redact = null, int $max_output_bytes = 0) : mixed {
	if (!function_exists('proc_open')) {
		$return_code = 1;

		return false;
	}

	// File descriptors passed to the process.
	$descriptors = script_server_process_descriptors();

	// Use setsid when available (Linux) so the child becomes a process-group leader,
	// allowing posix_kill(-pid, 9) to reliably kill the entire subtree on timeout.
	// Falls back to plain exec on systems without setsid (macOS, BSD).
	$setsid_path = '';

	if (CACTI_SERVER_OS != 'win32') {
		$setsid_path = trim((string) shell_exec('which setsid 2>/dev/null'));
	}

	if (is_array($cmd)) {
		$cmd = array_values(array_map('strval', $cmd));

		if ($cmd === []) {
			$return_code = 1;

			return false;
		}

		$display_cmd = basename($cmd[0]);
		$command     = $setsid_path === '' ? $cmd : array_merge([$setsid_path, '--'], $cmd);
		$options     = ['bypass_shell' => true];
	} else {
		$display_cmd = $cmd;
		$command     = 'exec ' . ($setsid_path === '' ? '' : cacti_escapeshellcmd($setsid_path) . ' -- ') . $cmd;
		$options     = [];
	}

	// Start the process.
	$process = proc_open($command, $descriptors, $pipes, null, null, $options);

	if (!is_resource($process)) {
		$return_code = 1;

		return false;
	}

	// Set the stdout stream to non-blocking.
	stream_set_blocking($pipes[1], false);

	// Set the stderr stream to non-blocking.
	stream_set_blocking($pipes[2], false);

	// Turn the timeout into microseconds.
	$timeout = (int) $timeout * 1000000;

	// Output buffers. Stderr is drained concurrently and retained only up to
	// the amount useful for one diagnostic line.
	$buffer          = '';
	$errors          = '';
	$output_exceeded = false;
	$status          = proc_get_status($process);

	// While we have time to wait.
	while ($timeout > 0) {
		$start = microtime(true);

		// Wait until we have output or the timer expired.
		$read  = [$pipes[1], $pipes[2]];
		$write = [];
		$other = [];
		stream_select($read, $write, $other, 0, $timeout);

		// Get the status of the process.
		// Do this before we read from the stream,
		// this way we can't lose the last bit of output if the process dies between these functions.
		$status = proc_get_status($process);

		// Read ready streams. Both are non-blocking, and stderr is drained so a
		// diagnostic burst cannot deadlock an otherwise valid command.
		foreach ($read as $stream) {
			if ($stream === $pipes[1]) {
				$read_length = $max_output_bytes > 0
					? max(1, $max_output_bytes + 1 - strlen($buffer))
					: -1;
				$chunk = stream_get_contents($stream, $read_length);

				if ($chunk !== false && $chunk !== '') {
					$buffer .= $chunk;
				}

				if ($max_output_bytes > 0 && strlen($buffer) > $max_output_bytes) {
					$output_exceeded = true;
				}
			} else {
				$chunk = stream_get_contents($stream);

				if ($chunk !== false && $chunk !== '' && strlen($errors) < 8192) {
					$errors .= substr($chunk, 0, 8192 - strlen($errors));
				}
			}
		}

		if ($output_exceeded || !$status['running']) {
			// Break from this loop if the process exited before the timeout.
			break;
		}

		// Subtract the number of microseconds that we waited.
		$timeout -= (int) ((microtime(true) - $start) * 1000000);
	}

	// Capture a final bounded stderr chunk after the process exits.
	$remaining_errors = stream_get_contents($pipes[2], max(1, 8192 - strlen($errors)));

	if ($remaining_errors !== false && $remaining_errors !== '' && strlen($errors) < 8192) {
		$errors .= substr($remaining_errors, 0, 8192 - strlen($errors));
	}

	$return_code = $output_exceeded ? 1 : $status['exitcode'];

	// Only surface stderr noise when the command actually failed; successful
	// commands may write informational output to stderr that isn't actionable.
	if ($return_code != 0 && !empty($errors) && poller_log_level_enabled(POLLER_VERBOSITY_MEDIUM)) {
		$errors = trim($errors);

		// the command and what it wrote are masked apart, so that the caller can tell them apart
		cacti_log("WARNING: Command '" . ($redact === null ? $display_cmd : $redact($display_cmd)) . "' exited with code $return_code, stderr: " . ($redact === null ? $errors : $redact($errors)), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);
	}

	if ($output_exceeded && poller_log_level_enabled(POLLER_VERBOSITY_MEDIUM)) {
		cacti_log("WARNING: Command '" . ($redact === null ? $display_cmd : $redact($display_cmd)) . "' exceeded its output limit", false, 'POLLER', POLLER_VERBOSITY_MEDIUM);
	}

	// Kill the process in case the timeout expired and it's still running.
	// If the process already exited this won't do anything.
	// Use negative PID to kill the entire process group (setsid makes child the group leader).
	if ($status['running'] && function_exists('posix_kill')) {
		posix_kill(-$status['pid'], 9);
	}

	proc_terminate($process, 9);

	// Close all streams.
	fclose($pipes[0]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	proc_close($process);

	if ($output_exceeded) {
		$output = [];

		return false;
	}

	if ($buffer !== '') {
		$output = explode("\n", $buffer);

		return (end($output));
	} else {
		return null;
	}
}

function file_escaped(string $file) : bool {
	if (str_starts_with($file, '"') && str_ends_with($file, '"')) {
		return true;
	}

	return false;
}

/**
 * update_reindex_cache - builds a cache that is used by the poller to determine if the
 * indexes for a particular data query/host have changed
 *
 * @param int $host_id       The id of the host to which the data query belongs
 * @param int $data_query_id The id of the data query to rebuild the reindex cache for
 *
 * @return bool Whether the cache update succeeded
 */
function update_reindex_cache(int $host_id, int $data_query_id) : bool {
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');
	include_once(CACTI_PATH_LIBRARY . '/snmp.php');

	// will be used to keep track of sql statements to execute later on
	$recache_stack = [];

	$host = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' *
		FROM host
		WHERE id = ?',
		[$host_id]);

	$data_query = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' *
		FROM host_snmp_query
		WHERE host_id = ?
		AND snmp_query_id = ?',
		[$host_id, $data_query_id]);

	$data_query_type = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' data_input.type_id
		FROM data_input
		INNER JOIN snmp_query
		ON data_input.id = snmp_query.data_input_id
		WHERE snmp_query.id = ?',
		[$data_query_id]);

	$data_query_xml  = get_data_query_array($data_query_id);
	$assert_value    = '';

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
						$host['snmp_timeout'], $host['snmp_retries'], $host['max_oids']);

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
					[$host_id, $data_query_id]));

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

							// A rejected script path comes back as ''; never queue an empty command.
							if ($command !== '') {
								$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SCRIPT . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($command) . ', 1)';
							}
						} else { // count all indexes found
							// escape path (windows!) and parameters for use with database sql; TODO: replace by db specific escape function like mysql_real_escape_string?
							$command = get_script_query_path((isset($data_query_xml['arg_prepend']) ? $data_query_xml['arg_prepend'] . ' ' : '') . $data_query_xml['arg_index'], $data_query_xml['script_path'], $host_id);

							if ($command !== '') {
								$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SCRIPT_COUNT . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($command) . ', 1)';
							}
						}

						break;
					case DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER:
						if (isset($data_query_xml['arg_num_indexes'])) { // we have a specific request for counting indexes
							// escape path (windows!) and parameters for use with database sql; TODO: replace by db specific escape function like mysql_real_escape_string?
							$command = get_script_query_path($data_query_xml['script_function'] . ' ' . (isset($data_query_xml['arg_prepend']) ? $data_query_xml['arg_prepend'] . ' ' : '') . $data_query_xml['arg_num_indexes'], $data_query_xml['script_path'], $host_id);

							if ($command !== '') {
								$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SCRIPT_PHP . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($command) . ', 1)';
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
					[$host_id, $data_query_id, $data_query['sort_field']]);

				if (cacti_sizeof($primary_indexes) > 0) {
					foreach ($primary_indexes as $index) {
						$assert_value = $index['field_value'];

						if ($data_query_type == DATA_INPUT_TYPE_SNMP_QUERY) {
							$recache_stack[] = "($host_id, $data_query_id, " . POLLER_ACTION_SNMP . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr(($data_query_xml['fields'][$data_query['sort_field']]['source'] == 'index') ? $data_query_xml['oid_index'] . '.' . $index['snmp_index'] : $data_query_xml['fields'][$data_query['sort_field']]['oid'] . '.' . $index['snmp_index']) . ', 1)';
						} elseif ($data_query_type == DATA_INPUT_TYPE_SCRIPT_QUERY) {
							$command = get_script_query_path((isset($data_query_xml['arg_prepend']) ? $data_query_xml['arg_prepend'] . ' ' : '') . $data_query_xml['arg_get'] . ' ' . $data_query_xml['fields'][$data_query['sort_field']]['query_name'] . ' "' . $index['snmp_index'] . '"', $data_query_xml['script_path'], $host_id);

							if ($command !== '') {
								$recache_stack[] = '(' . $host_id . ', ' . $data_query_id . ', ' . POLLER_ACTION_SCRIPT . ", '=', " . db_qstr($assert_value) . ', ' . db_qstr($command) . ', 1)';
							}
						}
					}
				}

				break;
		}
	}

	if (cacti_sizeof($recache_stack)) {
		return poller_update_poller_reindex_from_buffer($host_id, $data_query_id, $recache_stack);
	}

	return true;
}

/**
 * Replaces the poller reindex baseline of a device and data query in one
 * transaction, and replicates it to the main poller only once it is committed.
 *
 * @param int   $host_id       The device ID.
 * @param int   $data_query_id The data query ID.
 * @param array $recache_stack The formatted poller_reindex rows.
 *
 * @return bool Whether the cache update succeeded
 */
function poller_update_poller_reindex_from_buffer(int $host_id, int $data_query_id, array &$recache_stack) : bool {
	$started = false;

	try {
		if (!db_begin_transaction()) {
			return false;
		}

		$started = true;

		// Serialize replacements even when the cache does not contain any rows yet.
		if (!db_fetch_cell_prepared('SELECT host_id
			FROM host_snmp_query
			WHERE host_id = ?
			AND snmp_query_id = ?
			FOR UPDATE',
			[$host_id, $data_query_id])) {
			throw new RuntimeException('Data query association is unavailable');
		}

		// set all fields present value to 0, to mark the outliers when we are all done
		if (!db_execute_prepared('UPDATE poller_reindex
			SET present = 0
			WHERE host_id = ?
			AND data_query_id = ?',
			[$host_id, $data_query_id])) {
			throw new RuntimeException('Unable to mark cache rows');
		}

		$sql_prefix = 'INSERT INTO poller_reindex (host_id, data_query_id, action, op, assert_value, arg1, present) VALUES';
		$sql_suffix = ' ON DUPLICATE KEY UPDATE action=VALUES(action), op=VALUES(op), assert_value=VALUES(assert_value), present=VALUES(present)';

		// use a reasonable insert buffer, the default is 1MByte
		$max_packet = 256000 - 1024;
		$overhead   = strlen($sql_prefix) + strlen($sql_suffix);
		$buffer     = '';

		foreach ($recache_stack as $record) {
			$delim = $buffer === '' ? ' ' : ', ';

			if ($buffer !== '' && $overhead + strlen($buffer) + strlen($delim) + strlen($record) > $max_packet) {
				if (!db_execute($sql_prefix . $buffer . $sql_suffix)) {
					throw new RuntimeException('Unable to write cache batch');
				}

				$buffer = '';
				$delim  = ' ';
			}

			$buffer .= $delim . $record;
		}

		if ($buffer !== '' && !db_execute($sql_prefix . $buffer . $sql_suffix)) {
			throw new RuntimeException('Unable to write cache batch');
		}

		// remove stale records FROM the poller reindex
		if (!db_execute_prepared('DELETE FROM poller_reindex
			WHERE host_id = ?
			AND data_query_id = ?
			AND present = 0',
			[$host_id, $data_query_id]) || !db_commit_transaction()) {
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

		cacti_log("ERROR: Device[$host_id] DQ[$data_query_id] poller_reindex refresh failed: " . $e->getMessage(), false, 'REINDEX');

		return false;
	}

	poller_push_reindex_only_data_to_main($host_id, $data_query_id);

	return true;
}

/**
 * WARNING - CALLED FROM THE BULK POLLER/BOOST HOT PATH. READ BEFORE MODIFYING.
 *
 * Resolves the "unused" (orphaned-from-graph) data source names for a single
 * templated data source, caching the result by local_data_id in the caller's
 * static $cache so each data source is queried at most once per poller process.
 * Keep this a single indexed per-data-source query - never batch it into a large
 * IN() list (those have crashed some MariaDB/MySQL releases) and never call it
 * from a per-row loop without the cache guard. Templated field names themselves
 * come from the static poller_data_template_field_mappings cache and need no query
 * here; this orphan lookup is the only per-source hit for a templated source.
 *
 * @param int   $local_data_id The data source to resolve.
 * @param array $cache         By reference. local_data_id => [ds_name => ds_name].
 *
 * @return array data_source_name => data_source_name for orphaned fields.
 */
function poller_get_unused_data_source_names(int $local_data_id, array &$cache) : array|false {
	static $unused_sources = null;

	if ($unused_sources === null) {
		$rows = db_fetch_assoc_prepared('SELECT DISTINCT dtr.local_data_id, dtr.data_source_name
			FROM data_input AS di
			INNER JOIN (SELECT data_input_id FROM data_input_fields
				WHERE input_output = "out" AND update_rra = "on"
				GROUP BY data_input_id HAVING COUNT(*) > 1) AS multi
			ON multi.data_input_id = di.id
			INNER JOIN data_template_data AS dtd ON dtd.data_input_id = di.id
			INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id AND dl.snmp_query_id = 0
			INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id = dl.id
			LEFT JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id
			WHERE di.type_id IN (?, ?)
			AND dtr.data_template_id > 0 AND dtr.local_data_id > 0
			AND gti.task_item_id IS NULL
			UNION
			SELECT DISTINCT dtr.local_data_id, dtr.data_source_name
			FROM data_input AS di
			INNER JOIN data_template_data AS dtd ON dtd.data_input_id = di.id
			INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id = dtd.local_data_id
			LEFT JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id
			WHERE di.type_id IN (?, ?)
			AND dtr.data_template_id > 0 AND dtr.local_data_id > 0
			AND gti.task_item_id IS NULL', [DATA_INPUT_TYPE_SCRIPT, DATA_INPUT_TYPE_PHP_SCRIPT_SERVER, DATA_INPUT_TYPE_STREAM, DATA_INPUT_TYPE_STREAM_QUERY]);

		if ($rows === false) {
			return false;
		}

		$unused_sources = [];

		foreach ($rows as $row) {
			$unused_sources[(int) $row['local_data_id']][$row['data_source_name']] = $row['data_source_name'];
		}
	}

	$cache = $unused_sources;

	return $cache[$local_data_id] ?? [];
}

/**
 * WARNING - CALLED FROM THE BULK POLLER/BOOST HOT PATH. READ BEFORE MODIFYING.
 *
 * Resolves the data_name => data_source_name map for a single NON-templated
 * (data_template_id == 0) manually created data source - a rare exception, since
 * the Data Template dictates field names for the overwhelming majority of data
 * sources (resolved from the static poller_data_template_field_mappings cache with
 * no query). The result is cached by local_data_id in the caller's static $cache
 * so each such source is queried at most once per poller process. Keep this a
 * single indexed per-data-source query; never batch it into a large IN() list.
 *
 * @param int   $local_data_id The manually created data source to resolve.
 * @param array $cache         By reference. local_data_id => [data_name => ds_name].
 *
 * @return array data_name => data_source_name.
 */
function poller_get_nt_rrd_field_names(int $local_data_id, array &$cache) : array|false {
	if (!array_key_exists($local_data_id, $cache)) {
		$rows = db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dif.data_name
			FROM data_template_rrd AS dtr
			INNER JOIN data_input_fields AS dif
			ON dtr.data_input_field_id = dif.id
			WHERE dtr.local_data_id = ?',
			[$local_data_id]);

		if ($rows === false) {
			return false;
		}

		$cache[$local_data_id] = [];

		foreach ($rows as $row) {
			$cache[$local_data_id][$row['data_name']] = $row['data_source_name'];
		}
	}

	return $cache[$local_data_id];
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
 * process_poller_output - grabs data from the 'poller_output' table and feeds the *completed*
 * results to RRDtool for processing
 *
 * @param mixed $rrdtool_pipe The array of pipes containing the file descriptor for rrdtool
 * @param int   $remainder    Drain all bounded batches when nonzero
 *
 * @return int The number of rrdfiles processed
 */
function process_poller_output(mixed &$rrdtool_pipe, int $remainder = 0) : int {
	global $poller_start;

	static $cursor        = null;
	static $blocked_after = [];

	// Normal passes resume past partial/failed groups; the final pass revisits the whole queue.
	if ($remainder !== 0) {
		$cursor = null;
	}

	if ($cursor === null) {
		$blocked_after = [];
	}

	$rrds_processed = 0;
	$max_rows       = 40000;

	do {
		$where  = '';
		$params = [];

		if ($cursor !== null) {
			$where  = 'WHERE (po.local_data_id > ? OR (po.local_data_id = ? AND po.time > ?))';
			$params = [$cursor[0], $cursor[0], $cursor[1]];
		}

		// One lookahead row lets us defer a split group without a per-source query.
		$results = db_fetch_assoc_prepared("SELECT po.output, po.time,
			UNIX_TIMESTAMP(po.time) AS unix_time, po.local_data_id, dl.data_template_id,
			pi.rrd_path, pi.rrd_name, pi.rrd_num
			FROM poller_output AS po
			INNER JOIN poller_item AS pi
			ON po.local_data_id = pi.local_data_id AND po.rrd_name = pi.rrd_name
			INNER JOIN data_local AS dl ON dl.id = po.local_data_id
			$where
			ORDER BY po.local_data_id, po.time, po.rrd_name
			LIMIT 40001", $params);

		if ($results === false) {
			break;
		}

		$more = count($results) > $max_rows;

		if ($more) {
			$lookahead = array_pop($results);

			while ($results !== []) {
				$last = $results[array_key_last($results)];

				if ($last['local_data_id'] != $lookahead['local_data_id'] || $last['time'] !== $lookahead['time']) {
					break;
				}
				array_pop($results);
			}

			$last   = $results === [] ? $lookahead : $results[array_key_last($results)];
			$cursor = [(int) $last['local_data_id'], $last['time']];

			if ($results === []) {
				cacti_log('WARNING: Poller output group exceeds the batch limit; retaining it for inspection', false, 'POLLER');
			}
		} else {
			$cursor = null;
		}

		$tail_path = $more && $results !== [] ? $results[array_key_last($results)]['rrd_path'] : null;
		$rrds_processed += process_poller_output_batch($rrdtool_pipe, $results, $blocked_after);
		// Only the trailing source can span the next batch; do not retain a backlog-sized cache.
		$blocked_after = $tail_path !== null && isset($blocked_after[$tail_path]) ? [$tail_path => $blocked_after[$tail_path]] : [];

		// Return control to the poller between normal batches, including batches with no progress.
		if ($remainder === 0 || (isset($poller_start) && defined('MAX_POLLER_RUNTIME') &&
			time() >= $poller_start + MAX_POLLER_RUNTIME)) {
			break;
		}
	} while ($more);

	if ($remainder !== 0) {
		// Only truly deleted sources are discarded; incomplete/live sources remain retryable.
		db_execute('DELETE po FROM poller_output AS po
			LEFT JOIN data_local AS dl ON dl.id = po.local_data_id
			WHERE dl.id IS NULL');
	}

	return $rrds_processed;
}

/**
 * Acknowledge exact fetched keys only after durable staging or an individual RRD update.
 *
 * @param array                           $results            Complete fetched groups.
 * @param array<string, array<int, bool>> $successful_updates RRDtool acknowledgements.
 * @param bool                            $staged             Every Boost insert succeeded.
 */
function poller_acknowledge_output(array $results, array $successful_updates, bool $staged) : void {
	$params     = [];
	$tuples     = [];
	$last_group = null;

	foreach ($results as $item) {
		if (!$staged && empty($successful_updates[$item['rrd_path']][$item['unix_time']])) {
			continue;
		}

		$group = $item['local_data_id'] . ':' . $item['time'];

		// A failed DELETE must not leave half of a stored timestamp group queued.
		if (count($tuples) >= 1000 && $group !== $last_group) {
			if (!db_execute_prepared('DELETE FROM poller_output WHERE (local_data_id, rrd_name, time) IN (' . implode(',', $tuples) . ')', $params)) {
				return;
			}
			$tuples = [];
			$params = [];
		}

		$tuples[]   = '(?, ?, ?)';
		$last_group = $group;
		array_push($params, (int) $item['local_data_id'], $item['rrd_name'], $item['time']);
	}

	if ($tuples !== []) {
		db_execute_prepared('DELETE FROM poller_output WHERE (local_data_id, rrd_name, time) IN (' . implode(',', $tuples) . ')', $params);
	}
}

/** Process one bounded batch, reusing template and per-source metadata across passes. */
function process_poller_output_batch(mixed &$rrdtool_pipe, array $results, array &$blocked_after = []) : int {
	global $debug;

	static $rrd_field_names        = [];
	static $rrd_field_names_loaded = false;
	static $expected_by_template   = null;

	// per-data-source metadata caches, keyed by local_data_id and held static so each data
	// source is queried at most once per poller process (not once per row or per re-entry):
	//   $unused_cache - local_data_id => orphaned (not-on-graph) data source names (templated only)
	//   $nt_cache     - local_data_id => data_name => data_source_name (non-templated, dt == 0)
	static $unused_cache = [];
	static $nt_cache     = [];

	include_once(CACTI_PATH_LIBRARY . '/rrd.php');

	$rrds_processed = 0;

	if (!$rrd_field_names_loaded) {
		$template_fields = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . '
			CONCAT(data_template_id, "_", data_name) AS keyname, data_source_names AS data_source_name
			FROM poller_data_template_field_mappings');

		// A failed read is not an empty cache; retry on the next pass.
		if ($template_fields === false) {
			return 0;
		}

		$rrd_field_names        = array_rekey($template_fields, 'keyname', ['data_source_name']);
		$rrd_field_names_loaded = true;
	}

	if (cacti_sizeof($results)) {
		// create an array keyed off of each .rrd file
		foreach ($results as $item) {
			// trim the default characters, but add single and double quotes
			$value            = $item['output'];
			$unix_time        = $item['unix_time'];
			$rrd_path         = $item['rrd_path'];
			$rrd_name         = $item['rrd_name'];
			$local_data_id    = $item['local_data_id'];
			$data_template_id = $item['data_template_id'];
			$rrd_tmpl         = '';

			$rrd_update_array[$rrd_path]['local_data_id'] = $local_data_id;

			if ((is_numeric($value)) || ($value == 'U' && $rrd_name != '')) {
				// single one value output
				$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = $value;
			} elseif (is_hexadecimal($value)) {
				/**
				 * special case of one value output: hexadecimal to decimal conversion
				 * attempt to accommodate 32bit and 64bit systems
				 */
				$value = str_replace(' ', '', $value);

				if (strlen($value) <= 8) {
					$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = hexdec($value);
				} elseif (function_exists('bcpow')) {
					$dec    = 0;
					$vallen = strlen($value);

					for ($i = 1; $i <= $vallen; $i++) {
						$dec = bcadd($dec, bcmul(strval((int) hexdec($value[$i - 1])), bcpow('16', strval($vallen - $i))));
					}

					$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = $dec;
				} else {
					$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = 'U';
				}
			} elseif (str_contains($value, ':')) {
				// multiple value output
				$values = preg_split('/\s+/', $value);

				// orphan filter applies to templated sources only; cached per data source
				$unused_data_source_names = $data_template_id > 0 ? poller_get_unused_data_source_names($local_data_id, $unused_cache) : [];

				if ($unused_data_source_names === false) {
					foreach ($results as $pending) {
						$blocked_after[$pending['rrd_path']] = min($blocked_after[$pending['rrd_path']] ?? $pending['unix_time'], $pending['unix_time']);
					}

					return 0;
				}

				// the Data Template dictates field names; only non-templated (dt == 0) sources
				// need a per-instance lookup (rare exception), cached per data source
				$nt_rrd_field_names = $data_template_id == 0 ? poller_get_nt_rrd_field_names($local_data_id, $nt_cache) : [];

				if ($nt_rrd_field_names === false) {
					$blocked_after[$rrd_path] = min($blocked_after[$rrd_path] ?? $unix_time, $unix_time);

					continue;
				}

				foreach (($values ?: []) as $value) {
					$matches = explode(':', $value);

					if (cacti_sizeof($matches) == 2) {
						$fields = [];

						if ($data_template_id > 0) {
							if (isset($rrd_field_names[$data_template_id . '_' . $matches[0]])) {
								$fields = explode(',', $rrd_field_names[$data_template_id . '_' . $matches[0]]['data_source_name']);
							}
						} elseif (isset($nt_rrd_field_names[$matches[0]])) {
							$fields = [$nt_rrd_field_names[$matches[0]]];
						}

						foreach ($fields as $field) {
							$field = trim($field);

							if ($field === '') {
								continue;
							}

							if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field])) {
								continue;
							}

							cacti_log("Parsed MULTI output field '" . $matches[0] . ':' . $matches[1] . "' [map " . $matches[0] . '->' . $field . ']' , true, 'POLLER', ($debug ? POLLER_VERBOSITY_NONE : POLLER_VERBOSITY_HIGH));

							if (is_numeric($matches[1]) || ($matches[1] == 'U')) {
								$rrd_update_array[$rrd_path]['times'][$unix_time][$field] = $matches[1];
							} elseif ((function_exists('is_hexadecimal')) && (is_hexadecimal($matches[1]))) {
								$rrd_update_array[$rrd_path]['times'][$unix_time][$field] = hexdec($matches[1]);
							} else {
								$rrd_update_array[$rrd_path]['times'][$unix_time][$field] = 'U';
							}

							$rrd_tmpl .= ($rrd_tmpl != '' ? ':' : '') . $field;

							$rrd_update_array[$rrd_path]['template'] = $rrd_tmpl;
						}
					}
				}
			} else {
				// orphan filter applies to templated sources only; cached per data source
				$unused_data_source_names = $data_template_id > 0 ? poller_get_unused_data_source_names($local_data_id, $unused_cache) : [];

				if ($unused_data_source_names === false) {
					foreach ($results as $pending) {
						$blocked_after[$pending['rrd_path']] = min($blocked_after[$pending['rrd_path']] ?? $pending['unix_time'], $pending['unix_time']);
					}

					return 0;
				}

				if ($data_template_id > 0) {
					// expected field names for this template come from the static template cache
					if ($expected_by_template === null) {
						$expected_by_template = [];

						foreach ($rrd_field_names as $keyname => $mapping) {
							$template_id = (int) explode('_', $keyname, 2)[0];

							foreach (explode(',', $mapping['data_source_name']) as $field) {
								$field = trim($field);

								if ($field !== '') {
									$expected_by_template[$template_id][$field] = $field;
								}
							}
						}
					}

					$nt_rrd_field_names = $expected_by_template[$data_template_id] ?? [];
				} else {
					$nt_rrd_field_names = poller_get_nt_rrd_field_names($local_data_id, $nt_cache);

					if ($nt_rrd_field_names === false) {
						$blocked_after[$rrd_path] = min($blocked_after[$rrd_path] ?? $unix_time, $unix_time);

						continue;
					}
				}

				$expected = '';

				if (cacti_sizeof($nt_rrd_field_names)) {
					foreach ($nt_rrd_field_names as $field) {
						if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field])) {
							continue;
						}

						$expected .= ($expected != '' ? ' ' : '') . "$field:value";

						$rrd_update_array[$rrd_path]['times'][$unix_time][$field] = 'U';
						$rrd_tmpl .= ($rrd_tmpl != '' ? ':' : '') . $field;
					}

					$rrd_update_array[$rrd_path]['template'] = $rrd_tmpl;
				}

				cacti_log(sprintf('WARNING: Invalid output! MULTI DS[%d] Encountered [%s] Expected[%s]', $item['local_data_id'], $value, $expected), false, 'POLLER');
			}

			// fallback values
			if ((!isset($rrd_update_array[$rrd_path]['times'][$unix_time])) && ($rrd_name != '')) {
				$rrd_update_array[$rrd_path]['times'][$unix_time][$rrd_name] = 'U';
			} elseif ((!isset($rrd_update_array[$rrd_path]['times'][$unix_time])) && ($rrd_name == '')) {
				unset($rrd_update_array[$rrd_path]['times'][$unix_time]);
			}
		}

		// Do not advance a file past an incomplete timestamp that must still be retried.
		foreach ($results as $item) {
			$unix_time = $item['unix_time'];
			$rrd_path  = $item['rrd_path'];

			if (!isset($rrd_update_array[$rrd_path]['times'][$unix_time]) ||
				$item['rrd_num'] > cacti_sizeof($rrd_update_array[$rrd_path]['times'][$unix_time])) {
				$blocked_after[$rrd_path] = min($blocked_after[$rrd_path] ?? $unix_time, $unix_time);
			}
		}

		$completed = [];

		foreach ($results as $item) {
			if (isset($blocked_after[$item['rrd_path']]) && $item['unix_time'] >= $blocked_after[$item['rrd_path']]) {
				unset($rrd_update_array[$item['rrd_path']]['times'][$item['unix_time']]);

				continue;
			}

			if (isset($rrd_update_array[$item['rrd_path']]['times'][$item['unix_time']])) {
				$completed[] = $item;
			}
		}

		// process dsstats information
		dsstats_poller_output($rrd_update_array);
		dsdebug_poller_output($rrd_update_array);

		api_plugin_hook_function('poller_output', $rrd_update_array);

		$staged             = false;
		$successful_updates = [];

		if (boost_poller_on_demand($completed, $staged)) {
			$rrds_processed = rrdtool_function_update($rrd_update_array, $rrdtool_pipe, $successful_updates);
		}

		// Carry failed timestamps as well as incomplete ones when a file spans batches.
		foreach ($completed as $item) {
			if (!$staged && empty($successful_updates[$item['rrd_path']][$item['unix_time']])) {
				$blocked_after[$item['rrd_path']] = min($blocked_after[$item['rrd_path']] ?? $item['unix_time'], $item['unix_time']);
			}
		}

		poller_acknowledge_output($completed, $successful_updates, $staged);
	}

	return $rrds_processed;
}

/**
 * update_resource_cache - place the cacti website in the poller_resource_cache
 * for remote pollers to consume
 *
 * @param int $poller_id The id of the poller.  1 is the main system
 */
function update_resource_cache($poller_id = 1) : bool {
	global $remote_db_cnn_id;

	if (CACTI_SERVER_OS == 'win32') {
		return false;
	}

	if ($poller_id == 1) {
		$db_conn = false;
	} else {
		$db_conn = $remote_db_cnn_id;
	}

	$mpath = CACTI_PATH_BASE;
	$spath = CACTI_PATH_SCRIPTS;
	$rpath = CACTI_PATH_RESOURCE;

	$excluded_extensions = ['tar', 'gz', 'zip', 'tgz', 'ttf', 'z', 'exe', 'pack', 'swp', 'swo'];
	$excluded_dirs       = ['.git', 'log', '.gitattributes', '.github'];

	$paths = [
		'base'     => ['recursive' => false, 'path' => $mpath],
		'scripts'  => ['recursive' => true,  'path' => $spath],
		'resource' => ['recursive' => true,  'path' => $rpath],
		'lib'      => ['recursive' => true,  'path' => $mpath . '/lib'],
		'include'  => ['recursive' => true,  'path' => $mpath . '/include'],
		'install'  => ['recursive' => true,  'path' => $mpath . '/install'],
		'formats'  => ['recursive' => true,  'path' => $mpath . '/formats'],
		'locales'  => ['recursive' => true,  'path' => $mpath . '/locales'],
		'images'   => ['recursive' => true,  'path' => $mpath . '/images'],
		'mibs'     => ['recursive' => true,  'path' => $mpath . '/mibs'],
		'cli'      => ['recursive' => true,  'path' => $mpath . '/cli']
	];

	$pollers = db_fetch_cell('SELECT COUNT(*) FROM poller WHERE disabled=""', '', true, $db_conn);

	if ($poller_id == 1 && $pollers > 1) {
		foreach ($paths as $type => $path) {
			if (is_readable($path['path'])) {
				$pathinfo = pathinfo($path['path']);

				if (isset($pathinfo['extension'])) {
					$extension = cacti_strtolower($pathinfo['extension']);
				} else {
					$extension = '';
				}

				// exclude spurious extensions directories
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

		// handle plugin paths; .staging is where the plugin installer unpacks archives
		$files_and_dirs = array_diff(scandir($mpath . '/plugins'), ['..', '.', '.staging']);

		if (cacti_sizeof($files_and_dirs)) {
			foreach ($files_and_dirs as $path) {
				if (is_dir($mpath . '/plugins/' . $path)) {
					if (file_exists($mpath . '/plugins/' . $path . '/INFO')) {
						$info            = parse_ini_file($mpath . '/plugins/' . $path . '/INFO', true);
						$dir_exclusions  = ['..', '.', '.git', '.github', '.gitattributes', 'tests'];
						$file_exclusions = $excluded_extensions;

						if (isset($info['info']['nosync'])) {
							$exclude_paths = explode(',', $info['info']['nosync']);

							if (cacti_sizeof($exclude_paths)) {
								foreach ($exclude_paths as $epath) {
									if (str_contains($epath, '*.')) {
										$file_exclusions[] = trim(str_replace('*.', '', $epath));
									} else {
										$dir_exclusions[]  = trim($epath);
									}
								}
							}
						}

						$fod = array_diff(scandir($mpath . '/plugins/' . $path), $dir_exclusions);

						if (cacti_sizeof($fod)) {
							foreach ($fod as $file_or_dir) {
								$fpath = $mpath . '/plugins/' . $path . '/' . $file_or_dir;

								if (is_dir($fpath)) {
									cache_in_path($fpath, $path . '_' . basename($file_or_dir), true);
								} else {
									$pathinfo = pathinfo($fpath);

									if (isset($pathinfo['extension'])) {
										$extension = cacti_strtolower($pathinfo['extension']);
									} else {
										$extension = '';
									}

									// exclude spurious extensions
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

		// purge old entries, including any that predate an exclusion rule (for
		// example a plugin's tests/ tree cached before it was excluded) whose
		// source files still exist on disk and would otherwise never be dropped
		$cache = db_fetch_assoc('SELECT path FROM poller_resource_cache');

		if (cacti_sizeof($cache)) {
			foreach ($cache as $item) {
				if (!file_exists($item['path']) || should_ignore_from_replication($item['path'])) {
					db_execute_prepared('DELETE FROM poller_resource_cache
						WHERE `path` = ?',
						[$item['path']]);
				}
			}
		}
	} elseif ($poller_id > 1 && CACTI_CONNECTION == 'online') {
		if (read_config_option('disable_cache_replication') == 'on') {
			cacti_log('NOTE: Resource Cache Replication is currently Disabled!  Skipping Replication.', true, 'REPLICATE');

			return false;
		}

		$paths['plugins'] = ['recursive' => true, 'path' => $mpath . '/plugins'];
		$plugin_paths     = db_fetch_assoc('SELECT resource_type, `path`
			FROM poller_resource_cache
			WHERE `path` LIKE "plugins/%"', true, $db_conn);

		if (cacti_sizeof($plugin_paths)) {
			foreach ($plugin_paths as $path) {
				// Skip excluded rows (e.g. plugins/foo/tests/Bar.php) so the
				// collector never materializes their parent directories before
				// resource_cache_out() declines to write the files themselves.
				if (should_ignore_from_replication($path['path'])) {
					continue;
				}

				$paths[$path['resource_type']] = ['recursive' => false, 'path' => dirname($mpath . '/' . $path['path'])];
			}
		}

		foreach ($paths as $type => $path) {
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

	return true;
}

/**
 * cache_in_path - check to see if the directory in question has changed.
 * If so, send its data into the resource cache table
 *
 * @param string $path      The path to look for changes
 * @param string $type      The patch types being cached
 * @param bool   $recursive Should the path be scanned recursively
 */
function cache_in_path(string $path, string $type, bool $recursive = true) : void {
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
		$last_md5      = is_string($last_md5) ? $last_md5 : '';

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
		$spath               = ltrim(trim(str_replace(CACTI_PATH_BASE, '', $path), '/ \\'), '/ \\');
		$excluded_extensions = ['tar', 'gz', 'zip', 'tgz', 'ttf', 'z', 'exe', 'pack', 'swp', 'swo'];
		$excluded_dirs_files = ['.git', '.travis.yml', '.gitattributes', '.github'];
		$pathinfo            = pathinfo($path);

		if (isset($pathinfo['extension'])) {
			$extension = cacti_strtolower($pathinfo['extension']);
		} else {
			$extension = '';
		}

		// exclude spurious extensions directories
		$exclude = false;

		if (array_search($extension, $excluded_extensions, true) !== false) {
			$exclude = true;
		}

		if (basename($path) == 'config.php' && str_contains($path, 'plugins')) {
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

		// exclude spurious extensions
		if (!$exclude) {
			$curr_md5 = md5_file($path);
			$last_md5 = db_fetch_cell_prepared('SELECT md5sum FROM poller_resource_cache WHERE path = ?', [$spath]);

			if (str_starts_with($spath, 'plugins/')) {
				$ppath = CACTI_PATH_BASE . '/' . $spath;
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
 * update_db_from_path - store the actual file in the databases resource cache.
 * Skip the include/config.php if it exists
 *
 * @param string $path      The path to look for changes
 * @param string $type      The patch types being cached
 * @param bool   $recursive Should the path be scanned recursively
 *
 * @return bool False when an entry must be retried on the next scan.
 */
function update_db_from_path(string $path, string $type, bool $recursive = true) : bool {
	$excluded_extensions = ['tar', 'gz', 'zip', 'tgz', 'ttf', 'z', 'exe', 'pack', 'swp', 'swo'];

	if (is_dir($path)) {
		$pobject = dir($path);
		$success = true;

		// md5sum_path() leaves a directory it cannot open out of the checksum, so skip it here too.
		if ($pobject === false) {
			cacti_log("WARNING: Unable to open directory '$path' for the resource cache", false, 'REPLICATE');

			return true;
		}

		while (($entry = $pobject->read()) !== false) {
			if (!should_ignore_from_replication($entry)) {
				$spath = ltrim(trim(str_replace(CACTI_PATH_BASE, '', $path), '/ \\') . '/' . $entry, '/ \\');

				if (is_dir($path . DIRECTORY_SEPARATOR . $entry)) {
					if ($recursive && !update_db_from_path($path . DIRECTORY_SEPARATOR . $entry, $type, true)) {
						$success = false;
					}
				} elseif (basename($spath) == 'config.php' && !str_contains($path, 'plugins')) {
					// Don't cache Cacti's config.php
					continue;
				} elseif (basename($path) == '.travis.yml') {
					continue;
				} else {
					$pathinfo = pathinfo($entry);

					if (isset($pathinfo['extension'])) {
						$extension = cacti_strtolower($pathinfo['extension']);
					} else {
						$extension = '';
					}

					// exclude spurious extensions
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
				$extension = cacti_strtolower($pathinfo['extension']);
			} else {
				$extension = '';
			}

			// exclude spurious extensions
			if (array_search($extension, $excluded_extensions, true) === false) {
				$spath = ltrim(trim(str_replace(CACTI_PATH_BASE, '', $path), '/ \\'), '/ \\');

				return poller_cache_resource_file($path, $spath, $type);
			}
		}
	}

	return true;
}

/**
 * Store one resource and its checksum from the same read.
 *
 * An entry that is not readable is logged and skipped.  md5sum_path() leaves
 * it out of the directory checksum too, so it is cached once the checksum
 * changes when it becomes readable.  A row whose checksum and permissions
 * already match is not written again.
 *
 * @return bool False when the entry must be retried on the next scan.
 */
function poller_cache_resource_file(string $path, string $relative_path, string $type) : bool {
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
		[$relative_path]);

	if (is_array($cached) && isset($cached['md5sum']) && $cached['md5sum'] === $md5sum && (int) $cached['attributes'] === $attributes) {
		return true;
	}

	$saved = db_execute_prepared('INSERT INTO poller_resource_cache
		(resource_type, md5sum, `path`, update_time, contents, attributes)
		VALUES (?, ?, ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE resource_type = VALUES(resource_type), md5sum = VALUES(md5sum),
			update_time = VALUES(update_time), contents = VALUES(contents), attributes = VALUES(attributes)', [
		$type,
		$md5sum,
		$relative_path,
		date('Y-m-d H:i:s'),
		base64_encode($contents),
		$attributes,
	], true) !== false;

	if (!$saved) {
		cacti_log("WARNING: Unable to save '$path' into the resource cache", false, 'REPLICATE');
	}

	return $saved;
}

/**
 * resource_cache_out - push the cache from the cacti database to the
 * remote database.  Check PHP files for errors before placing
 * them on the remote pollers file system.
 *
 * @param string                               $type The path type being cached
 * @param array{path: string, recursive: bool} $path The path to store the contents
 */
function resource_cache_out(string $type, array $path) : void {
	global $remote_db_cnn_id;

	$settings_path = "md5dirsum_$type";
	$php_path      = read_config_option('path_php_binary');
	$php_path      = is_string($php_path) ? $php_path : '';
	$last_md5      = read_config_option($settings_path);
	$curr_md5      = md5sum_path($path['path'], $path['recursive']);

	if (empty($last_md5) || $last_md5 != $curr_md5) {
		/** @var list<array{id: int|numeric-string, path: string|null, md5sum: string|null, attributes: int|numeric-string|null}>|false $entries */
		$entries = db_fetch_assoc_prepared('SELECT id, `path`, md5sum, attributes
			FROM poller_resource_cache
			WHERE resource_type = ?',
			[$type], true, $remote_db_cnn_id);

		if (is_array($entries)) {
			foreach ($entries as $e) {
				if ($e['path'] === null || $e['path'] === '' || should_ignore_from_replication($e['path'])) {
					continue;
				}

				// Earlier releases stored unreadable source files with an empty checksum and no contents.
				if ($e['md5sum'] === null || $e['md5sum'] === '') {
					continue;
				}

				$mypath = CACTI_PATH_BASE . DIRECTORY_SEPARATOR . $e['path'];

				if (file_exists($mypath)) {
					$md5sum = md5_file($mypath);
				} else {
					$md5sum = '';
				}

				if (!is_dir(dirname($mypath))) {
					$relative_dir = str_replace(CACTI_PATH_BASE, '', dirname($mypath));
					mkdir('./' . $relative_dir, 0755, true);
				}

				if (is_dir(dirname($mypath))) {
					if ($md5sum != $e['md5sum'] && $e['path'] != 'include/config.php') {
						// If for some reason, the attributes are empty, assume 0644
						$attributes = empty($e['attributes']) ? 33188 : (int) $e['attributes'];

						$extension = substr((string) strrchr($e['path'], '.'), 1);
						$exit      = -1;
						$encoded   = db_fetch_cell_prepared('SELECT contents
							FROM poller_resource_cache
							WHERE id = ?',
							[$e['id']], '', true, $remote_db_cnn_id);
						$contents = is_string($encoded) ? base64_decode($encoded, true) : false;

						if ($contents === false || md5($contents) !== $e['md5sum']) {
							cacti_log("WARNING: Unable to verify cached contents for '$mypath'", false, 'REPLICATE');

							continue;
						}

						// if the file type is PHP check syntax
						if ($extension == 'php' && $contents != '') {
							// Executable check
							$executable = false;

							if (!str_contains($e['path'], 'lib/poller.php')) {
								if (str_contains($contents, '#!/usr/bin/env php')) {
									$executable = true;
								} elseif (str_contains($contents, '#!/usr/bin/php')) {
									$executable = true;
								}
							}

							$tmpdir  = sys_get_temp_dir();
							$tmpfile = tempnam($tmpdir,'ccp');

							if ((is_writable($tmpdir) && !file_exists($tmpfile)) || (file_exists($tmpfile) && is_writable($tmpfile))) {
								if (file_put_contents($tmpfile, $contents) !== false) {
									// GHSA-4p7f-qcc2-vmx7: path_php_binary is an admin-set value that reaches this shell; escape it like every other consumer.
									$output = system(cacti_escapeshellcmd($php_path) . ' -l ' . cacti_escapeshellarg($tmpfile), $exit);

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
										cacti_log("ERROR: PHP Source File '$mypath'': " . str_replace("\n", ' ', str_replace("\t", ' ', (string) $output)), false, 'REPLICATE');
									}

									unlink($tmpfile);
								} else {
									cacti_log("ERROR: Unable to write file '" . $tmpfile . "' for PHP Syntax verification", false, 'REPLICATE');
								}
							} else {
								cacti_log("ERROR: Cache in cannot write to '" . $tmpfile . "', purge this location", false, 'REPLICATE');
							}
						} elseif (is_writable($mypath) || (!file_exists($mypath) && is_writable(dirname($mypath)))) {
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
 * md5sum_path - get a recursive md5sum on an entire directory.
 *
 * @param string $path      The path to check for the md5sum
 * @param bool   $recursive The path should be verified recursively
 */
function md5sum_path(string $path, bool $recursive = true) : string|false {
	if (!is_dir($path)) {
		return false;
	}

	$filemd5s = [];
	$pobject  = dir($path);

	if ($pobject === false) {
		return false;
	}

	$excluded_extensions = ['tar', 'gz', 'zip', 'tgz', 'ttf', 'z', 'exe', 'pack', 'swp', 'swo'];

	while (($entry = $pobject->read()) !== false) {
		if (!should_ignore_from_replication($entry)) {
			$pathinfo = pathinfo($entry);

			if (isset($pathinfo['extension'])) {
				$extension = cacti_strtolower($pathinfo['extension']);
			} else {
				$extension = '';
			}

			// exclude spurious extensions
			if (array_search($extension, $excluded_extensions, true) !== false) {
				continue;
			}

			$entry_path = $path . DIRECTORY_SEPARATOR . $entry;

			// An entry that cannot be read is logged and left out of the checksum, so it cannot stop the rest of the tree from replicating.
			if (is_dir($entry_path)) {
				if (!$recursive) {
					continue;
				}
				$hash = md5sum_path($entry_path, true);
			} elseif (is_readable($entry_path)) {
				$hash = md5_file($entry_path);
			} else {
				cacti_log("WARNING: Unable to read file '$entry_path' into Cacti resource cache.", false, 'REPLICATE');

				continue;
			}

			if ($hash === false) {
				cacti_log("WARNING: Unable to calculate resource checksum for '$entry_path'.", false, 'REPLICATE');

				continue;
			}

			$filemd5s[] = $hash;
		}
	}

	$pobject->close();

	return md5(implode('', $filemd5s));
}

/**
 * poller_push_to_remote_db_connect - given the device or poller_id connect
 * to the data collector.
 *
 * @param int  $device_or_poller The id of the object
 * @param bool $is_poller        Don't let cacti guess, the id is a poller
 *
 * @return mixed The connection or false when the connection fails
 */
function poller_push_to_remote_db_connect(int $device_or_poller, bool $is_poller = false) : mixed {
	static $device_poller_ids = [];

	$rcnn_id = false;

	if ($is_poller) {
		$poller_id = $device_or_poller;
	} elseif (!isset($device_poller_ids[$device_or_poller])) {
		$poller_id = db_fetch_cell_prepared('SELECT poller_id
			FROM host
			WHERE id = ?',
			[$device_or_poller]);

		if (!empty($poller_id)) {
			$device_poller_ids[$device_or_poller] = $poller_id;
		} elseif (POLLER_ID > 1) {
			$poller_id = POLLER_ID;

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
 * poller_connect_to_remote - this function connects to the remote
 * data collector and returns either false or the connection
 * resource.
 *
 * @param int $poller_id The remote poller id
 *
 * @return mixed The connection or false when the connection fails
 */
function poller_connect_to_remote(int $poller_id) : mixed {
	global $local_db_cnn_id;

	if ($poller_id === 1) {
		return false;
	}

	if (POLLER_ID > 1) {
		if ($poller_id === POLLER_ID) {
			return $local_db_cnn_id;
		}
	}

	if (POLLER_ID == 1) {
		$cinfo = db_fetch_row_prepared('SELECT *
			FROM poller
			WHERE id = ?',
			[$poller_id]);

		if (!cacti_sizeof($cinfo)) {
			cacti_log('ERROR: Remote Data Collector ID[' . $poller_id . '] to be Sync\'d does not exist!', false, 'REPLICATE');
			raise_message('poller_notfound');

			return false;
		}

		if ($cinfo['dbhost'] == 'localhost' || $cinfo['dbhost'] == '127.0.0.1') {
			return false;
		}

		// cacti.sql leaves the TLS file columns NULL for a collector saved without TLS settings.
		$rcnn_id = db_connect_real(
			$cinfo['dbhost'],
			$cinfo['dbuser'],
			$cinfo['dbpass'],
			$cinfo['dbdefault'],
			'mysql',
			$cinfo['dbport'],
			$cinfo['dbretries'],
			(bool) $cinfo['dbssl'],
			$cinfo['dbsslkey'] ?? '',
			$cinfo['dbsslcert'] ?? '',
			$cinfo['dbsslca'] ?? '',
			$cinfo['dbsslcapath'] ?? '',
			(bool) ($cinfo['dbsslverifyservercert'] ?? 'on'));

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
 * poller_item_delete_for_data_source - deletes poller_item rows for one or
 * more data sources, optionally mirroring the delete to an already-open
 * remote Data Collector connection. This is the single chokepoint for
 * "DELETE FROM poller_item ... WHERE local_data_id ..." so a data source
 * being disabled, removed, or reassigned can't accidentally leave a stale
 * row behind on its former remote poller.
 *
 * Connection resolution (poller_push_to_remote_db_connect(), remote_poller_up()
 * checks, etc.) stays with the caller, which already knows whether it holds
 * an open remote connection or needs to open one.
 *
 * @param int|array $local_data_ids One or more local_data_id values
 * @param mixed     $rcnn_id        An open remote connection to mirror the
 *                                  delete to, or false to skip the mirror
 * @param bool      $delete_local   Whether to delete the local row too. Pass
 *                                  false when the caller already deleted it
 *                                  (or intentionally handles it elsewhere)
 *                                  and only the remote mirror is needed.
 */
function poller_item_delete_for_data_source(int|array $local_data_ids, mixed $rcnn_id = false, bool $delete_local = true) : void {
	if (!is_array($local_data_ids)) {
		$local_data_ids = [$local_data_ids];
	}

	$local_data_ids = array_map(intval(...), $local_data_ids);

	if (!cacti_sizeof($local_data_ids)) {
		return;
	}

	[$in, $params] = db_in_params($local_data_ids);

	if ($delete_local) {
		db_execute_prepared("DELETE FROM poller_item WHERE local_data_id IN ($in)", $params);
	}

	if ($rcnn_id !== false && $rcnn_id !== null) {
		db_execute_prepared("DELETE FROM poller_item WHERE local_data_id IN ($in)", $params, true, $rcnn_id);
	}
}

/**
 * poller_item_delete_for_host - deletes poller_item rows for one or more
 * devices, optionally mirroring the delete to an already-open remote Data
 * Collector connection. Sibling of poller_item_delete_for_data_source() for
 * the host_id-keyed delete sites (device removal/purge).
 *
 * @param int|array $host_ids     One or more host_id values
 * @param mixed     $rcnn_id      An open remote connection to mirror the
 *                                delete to, or false to skip the mirror
 * @param bool      $delete_local Whether to delete the local row too. Pass
 *                                false when the caller already deleted it
 *                                and only the remote mirror is needed.
 */
function poller_item_delete_for_host(int|array $host_ids, mixed $rcnn_id = false, bool $delete_local = true) : void {
	if (!is_array($host_ids)) {
		$host_ids = [$host_ids];
	}

	$host_ids = array_map(intval(...), $host_ids);

	if (!cacti_sizeof($host_ids)) {
		return;
	}

	[$in, $params] = db_in_params($host_ids);

	if ($delete_local) {
		db_execute_prepared("DELETE FROM poller_item WHERE host_id IN ($in)", $params);
	}

	if ($rcnn_id !== false && $rcnn_id !== null) {
		db_execute_prepared("DELETE FROM poller_item WHERE host_id IN ($in)", $params, true, $rcnn_id);
	}
}

/**
 * Copies the Admin Notification settings to a Remote Data Collector, for the
 * times it is offline and uses its own database.  It keeps its own debounce
 * state, so admin_notifications_state is only created there if it is
 * missing.
 *
 * @param mixed $db_conn          The Remote Data Collector database connection.
 * @param int   $remote_poller_id The Remote Data Collector id.
 */
function replicate_out_admin_notifications(mixed $db_conn, int $remote_poller_id) : void {
	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications'") || !db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_state'")) {
		return;
	}

	// replicate_out_table() empties a table it is given no rows for, so the state table is only created
	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_state'", '', false, $db_conn)) {
		$create = db_fetch_row('SHOW CREATE TABLE admin_notifications_state');

		if (is_array($create) && isset($create['Create Table'])) {
			$create_sql = (string) $create['Create Table'];

			db_execute($create_sql, true, $db_conn);
		}
	}

	// a state table created before the recovery columns existed gets them, so the Data Collector can keep its counts while offline
	$columns = [
		'pending_logged'      => "ALTER TABLE admin_notifications_state ADD COLUMN `pending_logged` int(10) unsigned NOT NULL DEFAULT '0' AFTER `last_sent`",
		'pending_sent'        => "ALTER TABLE admin_notifications_state ADD COLUMN `pending_sent` int(10) unsigned NOT NULL DEFAULT '0' AFTER `pending_logged`",
		'recovery_generation' => "ALTER TABLE admin_notifications_state ADD COLUMN `recovery_generation` int(10) unsigned NOT NULL DEFAULT '0' AFTER `pending_sent`",
		'recovery_logged'     => "ALTER TABLE admin_notifications_state ADD COLUMN `recovery_logged` int(10) unsigned NOT NULL DEFAULT '0' AFTER `recovery_generation`",
		'recovery_sent'       => "ALTER TABLE admin_notifications_state ADD COLUMN `recovery_sent` int(10) unsigned NOT NULL DEFAULT '0' AFTER `recovery_logged`",
	];

	foreach ($columns as $column => $sql) {
		if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "admin_notifications_state" AND COLUMN_NAME = ?', [$column], '', false, $db_conn)) {
			db_execute($sql, true, $db_conn);
		}
	}

	$data = db_fetch_assoc('SELECT * FROM admin_notifications');

	if (is_array($data)) {
		replicate_out_table($db_conn, $data, 'admin_notifications', $remote_poller_id);

		// the copied patterns have the main ids, so each id the collector recorded is matched to its pattern again
		db_execute('UPDATE admin_notifications_state AS ans
			SET ans.notification_id = COALESCE((
				SELECT an.id
				FROM admin_notifications AS an
				WHERE (an.match_type = "exact" AND an.pattern = ans.instance)
				OR (an.match_type = "prefix" AND an.pattern != "" AND LEFT(ans.instance, CHAR_LENGTH(an.pattern)) = an.pattern)
				ORDER BY an.match_type = "exact" DESC, CHAR_LENGTH(an.pattern) DESC
				LIMIT 1
			), 0)', true, $db_conn);
	}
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
 * @param mixed $local_conn The connection to this Data Collector's database.
 * @param mixed $main_conn  The connection to the main Cacti database.
 * @param int   $poller_id  This Data Collector's id.
 *
 * @return bool True when every pending instance was sent, none were pending, or another recovery is sending them.
 */
function admin_notifications_recover(mixed $local_conn, mixed $main_conn, int $poller_id) : bool {
	// the database helpers read a missing connection as the local database, so nothing is sent without both
	$receipts = is_object($main_conn) ? db_fetch_assoc('SELECT TABLE_NAME
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = "admin_notifications_receipts"', false, $main_conn) : false;

	$columns = is_object($local_conn) ? db_fetch_assoc('SELECT COLUMN_NAME
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = "admin_notifications_state"
		AND COLUMN_NAME = "recovery_generation"', false, $local_conn) : false;

	// a connection or lookup that failed is retried by the next run
	if (!is_array($receipts) || !is_array($columns)) {
		return false;
	}

	// a database without the recovery tables has nothing to send
	if (!cacti_sizeof($receipts) || !cacti_sizeof($columns)) {
		return true;
	}

	$lock = db_fetch_cell("SELECT GET_LOCK('cacti_admin_notifications_recovery', 0)", '', false, $local_conn);

	// a lock another recovery holds leaves the batches to it, while a lock that could not be asked for is retried
	if ((string) $lock !== '1') {
		return (string) $lock === '0';
	}

	// stage the pending counts of each instance that has no batch in flight
	$staged = db_fetch_assoc('SELECT hash
		FROM admin_notifications_state
		WHERE recovery_logged = 0
		AND recovery_sent = 0
		AND (pending_logged > 0 OR pending_sent > 0)', false, $local_conn);

	$success = is_array($staged);

	foreach (is_array($staged) ? $staged : [] as $row) {
		// each batch has a later generation than the last, even after the database was rebuilt
		$success = db_execute_prepared('UPDATE admin_notifications_state
			SET recovery_generation = GREATEST(recovery_generation + 1, UNIX_TIMESTAMP()),
				recovery_logged = pending_logged, recovery_sent = pending_sent,
				pending_logged = 0, pending_sent = 0
			WHERE hash = ?
			AND recovery_logged = 0
			AND recovery_sent = 0',
			[$row['hash']], true, $local_conn) && $success;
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

	foreach (is_array($rows) ? $rows : [] as $row) {
		if (!admin_notifications_recover_batch($row, $main_conn, $poller_id)) {
			$success = false;

			continue;
		}

		// the acknowledgement is not retried or reconnected, as a lost connection has released the lock, so the run stops
		if (!db_execute_prepared('UPDATE admin_notifications_state
			SET recovery_logged = 0, recovery_sent = 0
			WHERE hash = ?
			AND recovery_generation = ?',
			[$row['hash'], $row['recovery_generation']], false, $local_conn)) {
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
 * @param array<string,mixed> $row       The staged instance, with the Data Collector's pattern for it.
 * @param mixed               $main_conn The connection to the main Cacti database.
 * @param int                 $poller_id This Data Collector's id.
 *
 * @return bool True when the batch is on the main Cacti server.
 */
function admin_notifications_recover_batch(array $row, mixed $main_conn, int $poller_id) : bool {
	$notification_id = admin_notifications_recover_pattern($row, $main_conn);

	if ($notification_id == 0 || !db_begin_transaction($main_conn)) {
		return false;
	}

	// a pattern deleted since it was found rolls the batch back, to be found again by the next run
	$pattern = db_fetch_row_prepared('SELECT id
		FROM admin_notifications
		WHERE id = ?
		FOR UPDATE',
		[$notification_id], false, $main_conn);

	$receipt = db_fetch_row_prepared('SELECT generation
		FROM admin_notifications_receipts
		WHERE poller_id = ?
		AND hash = ?
		FOR UPDATE',
		[$poller_id, $row['hash']], false, $main_conn);

	$saved = is_array($pattern) && cacti_sizeof($pattern) && is_array($receipt);

	// a statement is not retried on its own, as a deadlock rolls back the whole transaction
	// a batch no later than the last one applied was counted, by this run or a stale one
	if ($saved && (int) ($receipt['generation'] ?? 0) < (int) $row['recovery_generation']) {
		$saved = db_execute_prepared('INSERT INTO admin_notifications_state
			(hash, notification_id, instance, last_logged, last_sent)
			VALUES (?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE notification_id = VALUES(notification_id),
				last_logged = GREATEST(last_logged, VALUES(last_logged)),
				last_sent = GREATEST(last_sent, VALUES(last_sent))',
			[$row['hash'], $notification_id, $row['instance'], $row['last_logged'], $row['last_sent']], false, $main_conn)
			&& db_execute_prepared('UPDATE admin_notifications
				SET total_logged = total_logged + ?,
					total_sent = total_sent + ?,
					last_logged = GREATEST(last_logged, ?),
					last_sent = GREATEST(last_sent, ?)
				WHERE id = ?',
				[$row['recovery_logged'], $row['recovery_sent'], $row['last_logged'], $row['last_sent'], $notification_id], false, $main_conn)
			&& db_execute_prepared('REPLACE INTO admin_notifications_receipts
				(poller_id, hash, generation, received)
				VALUES (?, ?, ?, ?)',
				[$poller_id, $row['hash'], $row['recovery_generation'], time()], false, $main_conn);
	}

	if (!$saved) {
		// this does nothing when a deadlock has already rolled the transaction back
		db_rollback_transaction($main_conn);

		return false;
	}

	// an uncertain commit is retried with the same token, so it is never counted twice
	return db_commit_transaction($main_conn);
}

/**
 * Returns the main Cacti server's pattern for an instance a remote Data
 * Collector recorded while offline, registering the Data Collector's pattern
 * when the main Cacti server has none that matches it.
 *
 * @param array<string,mixed> $row       The instance, with the Data Collector's pattern for it.
 * @param mixed               $main_conn The connection to the main Cacti database.
 *
 * @return int The admin_notifications id on the main Cacti server, or 0 when it could not be found.
 */
function admin_notifications_recover_pattern(array $row, mixed $main_conn) : int {
	$find = 'SELECT id
		FROM admin_notifications
		WHERE (match_type = "exact" AND pattern = ?)
		OR (match_type = "prefix" AND pattern != "" AND LEFT(?, CHAR_LENGTH(pattern)) = pattern)
		ORDER BY match_type = "exact" DESC, CHAR_LENGTH(pattern) DESC
		LIMIT 1';

	$id = (int) db_fetch_cell_prepared($find, [$row['instance'], $row['instance']], '', true, $main_conn);

	if ($id > 0) {
		return $id;
	}

	// a pattern the Data Collector no longer has is registered as the discovery of its instance
	if ($row['pattern'] === null) {
		[$text, $match_type] = admin_notification_parse_pattern($row['instance']);

		$row = array_merge($row, [
			'pattern'    => $text,
			'match_type' => $match_type,
			'name'       => 'Discovered Debounce',
			'source'     => 'unknown',
			'enabled'    => 'on',
			'frequency'  => 7200,
			'discovered' => 'on',
		]);
	}

	db_execute_prepared('INSERT IGNORE INTO admin_notifications
		(pattern, match_type, name, source, enabled, frequency, discovered)
		VALUES (?, ?, ?, ?, ?, ?, ?)',
		[$row['pattern'], $row['match_type'], $row['name'], $row['source'], $row['enabled'], $row['frequency'], $row['discovered']], true, $main_conn);

	return (int) db_fetch_cell_prepared($find, [$row['instance'], $row['instance']], '', true, $main_conn);
}

/**
 * Copy the built-in tables that use unfiltered reads and full replacement.
 * Core tables belong to the full sync only. Preserve the order within each group.
 */
function replicate_out_full_tables(mixed $db_conn, string $class, int $remote_poller_id) : void {
	$table_groups = [
		'all' => [
			'automation_graph_rule_items',
			'automation_graph_rules',
			'automation_match_rule_items',
			'automation_snmp',
			'automation_snmp_items',
			'automation_templates',
			'automation_tree_rule_items',
			'automation_tree_rules',
			'data_input',
			'host_template',
			'host_template_graph',
			'host_template_snmp_query',
			'snmp_query',
			'data_input_fields',
			'poller',
			'version'
		],
		'plugins' => [
			'plugin_config',
			'plugin_hooks',
			'plugin_realms'
		],
		'auth' => [
			'user_auth',
			'user_auth_group',
			'user_auth_group_members',
			'user_auth_group_perms',
			'user_auth_group_realm',
			'user_auth_perms',
			'user_auth_realm',
			'user_auth_row_cache',
			'login_providers'
		]
	];

	foreach ($table_groups as $group => $tables) {
		if ($class !== 'all' && $class !== $group) {
			continue;
		}

		foreach ($tables as $table) {
			$data = db_fetch_assoc('SELECT * FROM ' . $table);

			if (!is_array($data)) {
				cacti_log('WARNING: Unable to read ' . $table . ', not replicating it to Remote Poller ' . $remote_poller_id, false, 'REPLICATE');

				continue;
			}

			// A successful empty read clears the remote table.
			replicate_out_table($db_conn, $data, $table, $remote_poller_id);
		}
	}
}

/**
 * Copy one of a collector's own tables, read with a query filtered on its
 * poller id.  A failed read is logged and leaves the collector's rows
 * untouched, so it cannot stop the tables after it from synchronizing.
 *
 * @return bool Whether the read succeeded and the table was copied.
 */
function replicate_out_filtered_table(mixed $db_conn, string $table, int $remote_poller_id, string $sql, bool $truncate = true, mixed $exclude = false) : bool {
	$data = db_fetch_assoc_prepared($sql, [$remote_poller_id]);

	if (!is_array($data)) {
		cacti_log('WARNING: Unable to read ' . $table . ', not replicating it to Remote Poller ' . $remote_poller_id, false, 'REPLICATE');

		return false;
	}

	return replicate_out_table($db_conn, $data, $table, $remote_poller_id, $truncate, $exclude);
}

/**
 * Removes the poller items from a Remote Data Collector that the main server no longer has.
 *
 * The main table is read again directly before each delete, as items can be saved while a
 * full synchronization runs.  They are stored on the main server before the collector.
 *
 * @param mixed $db_conn          The connection of the Remote Data Collector.
 * @param int   $remote_poller_id The ID of the Remote Data Collector.
 *
 * @return bool Whether all reads and deletes succeeded.
 */
function replicate_out_stale_poller_items(mixed $db_conn, int $remote_poller_id) : bool {
	$items = db_fetch_assoc('SELECT local_data_id, rrd_name FROM poller_item', true, $db_conn);

	if (!is_array($items)) {
		return false;
	}

	foreach (array_chunk($items, 500) as $chunk) {
		$current = db_fetch_assoc_prepared('SELECT local_data_id, rrd_name
			FROM poller_item
			WHERE poller_id = ?
			AND local_data_id IN (' . implode(', ', array_unique(array_map(intval(...), array_column($chunk, 'local_data_id')))) . ')',
			[$remote_poller_id]);

		if (!is_array($current)) {
			cacti_log('WARNING: Unable to read poller_item, keeping the stale items of Remote Poller ' . $remote_poller_id, false, 'REPLICATE');

			return false;
		}

		// rrd_name is compared without case, as the database does
		$keys   = array_map(static fn (array $item) : string => $item['local_data_id'] . ':' . strtolower($item['rrd_name']), $current);
		$keys   = array_flip($keys);
		$params = [];

		foreach ($chunk as $item) {
			if (!isset($keys[$item['local_data_id'] . ':' . strtolower($item['rrd_name'])])) {
				array_push($params, $item['local_data_id'], $item['rrd_name']);
			}
		}

		if (cacti_sizeof($params)) {
			if (!db_execute_prepared('DELETE FROM poller_item
				WHERE (local_data_id, rrd_name) IN (' . implode(', ', array_fill(0, intdiv(cacti_sizeof($params), 2), '(?, ?)')) . ')',
				$params, true, $db_conn)) {
				return false;
			}
		}
	}

	return true;
}

/**
 * replicate_out - this function sends table changes from the resource
 * cache to the remote database.  This happens as a result of a full
 * sync within Cacti.
 *
 * @param int    $remote_poller_id The poller to send data to
 * @param string $class            The class of data to push to the poller
 */
function replicate_out(int $remote_poller_id = 1, string $class = 'all') : bool {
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
			AND name NOT LIKE "md5dirsum%"
			UNION
			SELECT *
			FROM settings
			WHERE name LIKE "path_spine%"
			AND name="poller_type"');
		replicate_table_to_poller($rcnn_id, $data, 'settings');

		replicate_out_admin_notifications($rcnn_id, $remote_poller_id);
	}

	replicate_out_full_tables($rcnn_id, $class, $remote_poller_id);

	if ($class == 'all' || $class == 'data') {
		replicate_out_filtered_table($rcnn_id, 'host_snmp_query', $remote_poller_id, 'SELECT hsq.*
			FROM host_snmp_query AS hsq
			INNER JOIN host AS h
			ON h.id=hsq.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""');

		replicate_out_filtered_table($rcnn_id, 'poller_command', $remote_poller_id, 'SELECT pc.*
			FROM poller_command AS pc
			WHERE pc.poller_id = ?');

		replicate_out_filtered_table($rcnn_id, 'host', $remote_poller_id, 'SELECT h.*
			FROM host AS h
			WHERE h.poller_id = ?
			AND h.deleted = ""');

		replicate_out_filtered_table($rcnn_id, 'host_errors', $remote_poller_id, 'SELECT h.*
			FROM host_errors AS h
			WHERE h.poller_id = ?');

		replicate_out_filtered_table($rcnn_id, 'host_snmp_cache', $remote_poller_id, 'SELECT hsc.*
			FROM host_snmp_cache AS hsc
			INNER JOIN host AS h
			ON h.id=hsc.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""');

		replicate_out_filtered_table($rcnn_id, 'host_value_cache', $remote_poller_id, 'SELECT hvc.*
			FROM host_value_cache AS hvc
			INNER JOIN host AS h
			ON h.id = hvc.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""
			UNION
			SELECT 0, "dummy", 0, 30, NOW()');

		// Special class of 'update' for the table following tables 'poller_reindex', 'poller_item'
		replicate_out_filtered_table($rcnn_id, 'poller_reindex', $remote_poller_id, 'SELECT pri.*
			FROM poller_reindex AS pri
			INNER JOIN host AS h
			ON h.id=pri.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""', false, ['assert_value']);

		// Since we are doing an update, remove stale data
		db_execute('DELETE pr
			FROM poller_reindex AS pr
			LEFT JOIN host_snmp_query AS hsq
			ON pr.host_id = hsq.host_id
			AND pr.data_query_id = hsq.snmp_query_id
			WHERE hsq.host_id IS NULL', false, $rcnn_id);

		$poller_items = replicate_out_filtered_table($rcnn_id, 'poller_item', $remote_poller_id, 'SELECT pi.*
			FROM poller_item AS pi
			WHERE pi.poller_id = ?', false, ['last_updated', 'rrd_next_step']);

		// Keep existing items if any batch failed. Finish the other tables before reporting failure.
		$poller_items = $poller_items && replicate_out_stale_poller_items($rcnn_id, $remote_poller_id);

		replicate_out_filtered_table($rcnn_id, 'data_local', $remote_poller_id, 'SELECT dl.*
			FROM data_local AS dl
			INNER JOIN host AS h
			ON h.id=dl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""');

		replicate_out_filtered_table($rcnn_id, 'graph_local', $remote_poller_id, 'SELECT gl.*
			FROM graph_local AS gl
			INNER JOIN host AS h
			ON h.id=gl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""');

		replicate_out_filtered_table($rcnn_id, 'data_template_data', $remote_poller_id, 'SELECT dtd.*
			FROM data_template_data AS dtd
			INNER JOIN data_local AS dl
			ON dtd.local_data_id=dl.id
			INNER JOIN host AS h
			ON h.id=dl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""');

		replicate_out_filtered_table($rcnn_id, 'data_template_rrd', $remote_poller_id, 'SELECT dtr.*
			FROM data_template_rrd AS dtr
			INNER JOIN data_local AS dl
			ON dtr.local_data_id=dl.id
			INNER JOIN host AS h
			ON h.id=dl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""');

		replicate_out_filtered_table($rcnn_id, 'graph_templates_item', $remote_poller_id, 'SELECT gti.*
			FROM graph_templates_item AS gti
			INNER JOIN graph_local AS gl
			ON gti.local_graph_id=gl.id
			INNER JOIN host AS h
			ON h.id=gl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""');

		replicate_out_filtered_table($rcnn_id, 'data_input_data', $remote_poller_id, 'SELECT did.*
			FROM data_input_data AS did
			INNER JOIN data_template_data AS dtd
			ON did.data_template_data_id=dtd.id
			INNER JOIN data_local AS dl
			ON dl.id=dtd.local_data_id
			INNER JOIN host AS h
			ON h.id=dl.host_id
			WHERE h.poller_id = ?
			AND h.deleted = ""');
	}

	if ($class == 'all') {
		api_plugin_hook_function('replicate_out', ['remote_poller_id' => $remote_poller_id, 'rcnn_id' => $rcnn_id, 'class' => $class]);
	}

	$stats = db_fetch_row_prepared('SELECT
		SUM(CASE WHEN action=0 THEN 1 ELSE 0 END) AS snmp,
		SUM(CASE WHEN action=1 THEN 1 ELSE 0 END) AS script,
		SUM(CASE WHEN action=2 THEN 1 ELSE 0 END) AS server
		FROM poller_item
		WHERE poller_id = ?',
		[$remote_poller_id]);

	if (cacti_sizeof($stats)) {
		db_execute_prepared('UPDATE poller
			SET snmp = ?, script = ?, server = ?
			WHERE id = ?',
			[$stats['snmp'], $stats['script'], $stats['server'], $remote_poller_id]);
	}

	if (isset($poller_items) && !$poller_items) {
		return false;
	}

	if ($class != 'plugins' && CACTI_WEB) {
		replicate_log('Synchronization of Poller ' . $remote_poller_id . ' completed', POLLER_VERBOSITY_LOW);
		raise_message('poller_sync');
	}

	return true;
}

/**
 * replicate_out_table - replicate out an entire table to
 * remote database.  Optionally, performs update rather
 * than a truncate and excluding columns from the on duplicate
 * clause. By default, the remote table will be recreated
 * if it's table structure does not match the main table.
 *
 * @param mixed  $db_conn          to remote database
 * @param array  $data             Associative array of the table data
 * @param string $table            The remote table to replicate to
 * @param int    $remote_poller_id The remote data collector's id
 * @param bool   $truncate         A flag that if true, truncates, otherwise updates
 * @param mixed  $exclude          An array of column names to not update on replication
 * @param int    $level            The logging level
 */
function replicate_out_table(mixed $db_conn, array &$data, string $table, int $remote_poller_id, bool $truncate = true,
	mixed $exclude = false, int $level = POLLER_VERBOSITY_NONE) : bool {
	// the table name lands in DDL and SHOW statements, which cannot bind it
	if (!db_schema_identifiers_valid('replicate_out_table', [$table])) {
		return false;
	}

	if (cacti_sizeof($data)) {
		if (!db_table_exists($table)) {
			cacti_log('WARNING: Unable to replicate table ' . $table . ' because it does not exist locally', false, 'REPLICATE');

			return false;
		}

		// check if the table structure changed, and if so, recreate
		$local_columns  = db_fetch_assoc('SHOW COLUMNS FROM ' . $table);
		$remote_columns = db_fetch_assoc('SHOW COLUMNS FROM ' . $table, false, $db_conn);
		$remote_rows    = db_fetch_cell('SELECT COUNT(*) FROM ' . $table, '', false, $db_conn);

		if (!is_array($local_columns) || !$local_columns || ($remote_columns && $remote_rows === false)) {
			return false;
		}

		if ($exclude !== false) {
			if (!is_array($exclude)) {
				$exclude = [$exclude];
			}
		}

		if ($remote_rows == 0) {
			$exclude = false;
		}

		if (!is_array($remote_columns) || count($local_columns) != count($remote_columns)) {
			replicate_log('NOTE: Replicate Out Detected a Table Structure Change for ' . $table, $level);
			$create = db_fetch_row('SHOW CREATE TABLE ' . $table);
			$ddl    = $create["CREATE TABLE `$table`"] ?? $create['Create Table'] ?? null;

			if (!$ddl) {
				return false;
			}

			replicate_log('NOTE: Replication Recreating Remote Table Structure for ' . $table, $level);

			// A failed SHOW COLUMNS does not prove the table is missing. CREATE alone
			// will fail harmlessly if the collector already has a table we could not read.
			if ($remote_columns && !db_execute('DROP TABLE IF EXISTS ' . $table, true, $db_conn)) {
				return false;
			}

			if (!db_execute($ddl, true, $db_conn)) {
				return false;
			}

			$remote_columns = $local_columns;
		}

		$fields = array_column($remote_columns, 'Field', 'Field');

		if ($table === 'poller_item' && array_diff_key($data[0], $fields)) {
			return false;
		}

		if ($truncate) {
			$prefix = "REPLACE INTO $table (";
			$suffix = '';

			if (!db_execute("TRUNCATE TABLE $table", true, $db_conn)) {
				return false;
			}
		} else {
			$prefix = "INSERT INTO $table (";
			$suffix = ' ON DUPLICATE KEY UPDATE ';

			$cols = array_rekey($local_columns, 'Field', 'Field');

			$i = 0;

			foreach ($cols as $col) {
				if ($exclude !== false) {
					if (array_search($col, $exclude, true) === false) {
						$suffix .= ($i > 0 ? ', ' : '') . " `$col`=VALUES($col)";
						$i++;
					}
				} else {
					$suffix .= ($i > 0 ? ', ' : '') . " `$col`=VALUES($col)";
					$i++;
				}
			}
		}

		$sql       = '';
		$colcnt    = 0;
		$rows_done = 0;
		$columns   = array_keys($data[0]);
		$skipcols  = [];

		// Find columns to skip, or exclude from updates
		foreach ($columns as $index => $c) {
			if (!isset($fields[$c])) {
				$skipcols[$index] = $c;
			} else {
				$prefix .= ($colcnt > 0 ? ', ' : '') . "`$c`";
				$colcnt++;
			}
		}
		$prefix .= ') VALUES ';

		$rowcnt = 0;

		foreach ($data as $row) {
			$colcnt  = 0;
			$sql_row = '(';

			foreach ($row as $col => $value) {
				if (array_search($col, $skipcols, true) === false) {
					$sql_row .= ($colcnt > 0 ? ', ' : '') . db_qstr($value);
					$colcnt++;
				}
			}
			$sql_row .= ')';
			$sql .= ($rowcnt > 0 ? ', ' : '') . $sql_row;

			$rowcnt++;

			if ($rowcnt > 1000) {
				if (!db_execute($prefix . $sql . $suffix, true, $db_conn)) {
					return false;
				}

				$rows_affected = db_affected_rows($db_conn);
				$rows_log      = ((($rows_done % 100000) + $rows_affected) > 100000);
				$rows_done    += $rows_affected;

				if ($rows_log) {
					replicate_log('NOTE: Table ' . $table . ' Replicated to Remote Poller ' . $remote_poller_id . ' With ' . $rows_done . ' Rows Updated', $level);
				}
				$sql    = '';
				$rowcnt = 0;
			}
		}

		if ($rowcnt > 0) {
			if (!db_execute($prefix . $sql . $suffix, true, $db_conn)) {
				return false;
			}

			$rows_done += db_affected_rows($db_conn);
		}

		replicate_log('INFO: Table ' . $table . ' Replicated to Remote Poller ' . $remote_poller_id . ' With ' . $rows_done . ' Rows Updated', $level);
	} else {
		if (!db_table_exists($table, false, $db_conn)) {
			replicate_log('NOTE: Replicate Out Detected a missing remote table for ' . $table, $level);

			$create = db_fetch_row('SHOW CREATE TABLE ' . $table);
			$ddl    = $create["CREATE TABLE `$table`"] ?? $create['Create Table'] ?? null;

			if (!$ddl) {
				return false;
			}

			replicate_log('NOTE: Replication Creating Remote Table Structure for ' . $table, $level);

			if (!db_execute($ddl, true, $db_conn)) {
				return false;
			}
		} else {
			replicate_log('INFO: Table ' . $table . ' Not Replicated to Remote Poller ' . $remote_poller_id . ' Due to No Rows Found', $level);

			if (!db_execute("TRUNCATE TABLE $table", true, $db_conn)) {
				return false;
			}
		}
	}

	return true;
}

function replicate_log(string $text, int $level = POLLER_VERBOSITY_NONE) : void {
	if (defined('IN_CACTI_INSTALL') && !defined('IN_PLUGIN_INSTALL')) {
		log_install_and_file($level, $text, 'REPLICATE', true);
	} elseif ($level != POLLER_VERBOSITY_NONE) {
		cacti_log($text, false, 'REPLICATE', $level);
	}
}

function poller_push_reindex_only_data_to_main(int $device_id, int $data_query_id) : void {
	global $remote_db_cnn_id;

	$poller_id = db_fetch_cell_prepared('SELECT poller_id
		FROM host
		WHERE id = ?',
		[$device_id]);

	if ($poller_id > 1) {
		$poller_reindex = db_fetch_assoc_prepared('SELECT *
			FROM poller_reindex
			WHERE host_id = ?
			AND data_query_id = ?',
			[$device_id, $data_query_id]);

		replicate_table_to_poller($remote_db_cnn_id, $poller_reindex, 'poller_reindex');
	}
}

function poller_push_reindex_data_to_poller(int $device_id = 0, int $data_query_id = 0, bool $force = false, mixed $db_conn = false) : void {
	global $remote_db_cnn_id, $local_db_cnn_id, $database_hostname, $rdatabase_hostname;

	// If the hostnames are the same, replication is from main to remote
	if ($db_conn) {
		// We are pushing forcibly to remote
	} elseif (isset($rdatabase_hostname) && $database_hostname == $rdatabase_hostname) {
		$db_conn = $local_db_cnn_id;
	} else {
		$db_conn = $remote_db_cnn_id;
	}

	$sql_params  = [];
	$sql_params1 = [];
	$sql_where   = '';
	$sql_where1  = '';
	$sql_where2  = '';

	if ($device_id > 0) {
		$sql_where .= 'WHERE host_id = ?';
		$sql_where1 .= 'WHERE host_id = ?';

		$sql_params[]  = $device_id;
		$sql_params1[] = $device_id;
	}

	if ($data_query_id > 0) {
		$sql_where .= ($sql_where !== '' ? ' AND' : 'WHERE') . ' snmp_query_id = ?';
		$sql_where1 .= ($sql_where1 != '' ? ' AND' : 'WHERE') . ' snmp_query_id = ?';

		$sql_params[]  = $data_query_id;
		$sql_params1[] = $data_query_id;
	}

	// Give the snmp query up to an hour to run
	$min_reindex_cache = db_fetch_cell_prepared("SELECT MIN(UNIX_TIMESTAMP(last_updated)-3600)
		FROM host_snmp_cache
		$sql_where",
		$sql_params);

	if (!$force) {
		$sql_where2    = $sql_where1 . ($sql_where1 != '' ? ' AND' : 'WHERE') . ' UNIX_TIMESTAMP(last_updated) > ?';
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
		$sql_where1 .= ($sql_where1 != '' ? ' AND' : 'WHERE') . ' host_id IN (' . implode(', ', $recache_hosts) . ')';

		$local_data_ids = db_fetch_assoc_prepared("SELECT *
			FROM data_local
			$sql_where1",
			$sql_params1);

		replicate_table_to_poller($db_conn, $local_data_ids, 'data_local');

		$local_graph_ids = db_fetch_assoc_prepared("SELECT *
			FROM graph_local
			$sql_where1",
			$sql_params1);

		replicate_table_to_poller($db_conn, $local_graph_ids, 'graph_local');

		$host_snmp_cache = db_fetch_assoc_prepared("SELECT *
			FROM host_snmp_cache
			$sql_where1",
			$sql_params1);

		replicate_table_to_poller($db_conn, $host_snmp_cache, 'host_snmp_cache');

		// TODO: Make schema's equivalent renamed snmp_query_id to data_query_id everywhere
		$sql_where1 = str_replace('snmp_query_id', 'data_query_id', $sql_where1);

		$poller_reindex = db_fetch_assoc_prepared("SELECT *
			FROM poller_reindex
			$sql_where1",
			$sql_params1);

		replicate_table_to_poller($db_conn, $poller_reindex, 'poller_reindex', ['assert_value']);
	}
}

function replicate_table_to_poller(mixed $db_conn, array &$data, string $table, mixed $exclude = false) : void {
	// the table name lands in the INSERT and SHOW statements, which cannot bind it
	if (!db_schema_identifiers_valid('replicate_table_to_poller', [$table])) {
		return;
	}

	$max_packet  = db_fetch_row("SHOW GLOBAL VARIABLES LIKE 'max_allowed_packet'", true, $db_conn);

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
		$skipcols  = [];

		$remote_rows = db_fetch_cell("SELECT COUNT(*) FROM $table", '', true, $db_conn);

		if ($exclude !== false && !is_array($exclude)) {
			$exclude = [$exclude];
		}

		if ($remote_rows == 0) {
			$exclude = false;
		}

		/**
		 * Excluded columns are still inserted so new rows do not depend on a
		 * column default, which strict mode refuses when there is none.  They
		 * are only left out of the update, so existing rows keep their value.
		 */
		foreach ($columns as $index => $c) {
			if (!db_column_exists($table, $c, false, $db_conn)) {
				$skipcols[$index] = $c;
			} else {
				$prefix .= ($colcnt > 0 ? ', ' : '') . $c;
				$colcnt++;

				if ($exclude === false || array_search($c, $exclude, true) === false) {
					$suffix .= ($updcnt > 0 ? ', ' : '') . "$c=VALUES($c)";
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

		foreach ($data as $row) {
			$colcnt  = 0;
			$sql_row = '(';

			foreach ($row as $col => $value) {
				if (array_search($col, $skipcols, true) === false) {
					$sql_row .= ($colcnt > 0 ? ', ' : '') . db_qstr($value);
					$colcnt++;
				}
			}
			$sql_row .= ')';

			// write the rows before this one, when this row does not fit into the same packet
			if ($rowcnt > 0 && ($rowcnt >= 150000 || $sqllen + strlen($sql_row) + 1000 > $max_packet)) {
				db_execute($prefix . $sql . $suffix, true, $db_conn);
				$rows_done += db_affected_rows($db_conn);
				$sql    = '';
				$rowcnt = 0;
				$sqllen = $ohead;
			}

			$sql_row = ($rowcnt > 0 ? ', ' : '') . $sql_row;
			$sql .= $sql_row;

			$rowcnt++;
			$sqllen += strlen($sql_row);
		}

		if ($rowcnt > 0) {
			db_execute($prefix . $sql . $suffix, true, $db_conn);
			$rows_done += db_affected_rows($db_conn);
		}

		cacti_log('NOTE: Table ' . $table . ' Replicated to Poller With ' . $rows_done . ' Rows Updated', true, 'REPLICATE', POLLER_VERBOSITY_MEDIUM);
	}
}

function poller_recovery_flush_boost(int $poller_id) : void {
	if ($poller_id > 1) {
		if (CACTI_CONNECTION == 'recovery') {
			$command_string = cacti_escapeshellcmd((string) read_config_option('path_php_binary'));
			$extra_args     = '-q ' . cacti_escapeshellarg(CACTI_PATH_BASE . '/poller_recovery.php');
			exec_background($command_string, $extra_args);
		}
	}
}

function poller_push_data_to_main() : void {
	global $remote_db_cnn_id;

	if (POLLER_ID > 1) {
		$host_records = db_fetch_assoc_prepared('SELECT id, snmp_sysDescr, snmp_sysObjectID,
			snmp_sysUpTimeInstance, snmp_sysContact, snmp_sysName, snmp_sysLocation,
			status, status_event_count, status_fail_date, status_rec_date,
			status_last_error, min_time, max_time, cur_time, avg_time, polling_time,
			total_polls, failed_polls, availability, last_updated
			FROM host
			WHERE poller_id = ?',
			[POLLER_ID]);

		$updates = [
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
		];

		poller_push_table($remote_db_cnn_id, $host_records, 'host', true, $updates);

		/**
		 * poller_item.rrd_next_step is deliberately not pushed.  The Remote Data
		 * Collector owns its own poll schedule, and the replication paths no
		 * longer overwrite it, so pushing every poller_item row each polling
		 * cycle only generated traffic and load on the main database.
		 */

		$host_errors = db_fetch_assoc_prepared('SELECT *
			FROM host_errors
			WHERE poller_id = ?',
			[POLLER_ID]);

		$updates = [
			'errors',
			'local_data_ids'
		];

		poller_push_table($remote_db_cnn_id, $host_errors, 'host_errors', true, $updates);
	}
}

function poller_push_table(object $db_cnn, array $records, string $table, bool $ignore = false, array $dupes = []) : int {
	$prefix = 'INSERT ' . ($ignore ? 'IGNORE' : '') . ' INTO ' . $table . ' ';
	$first  = true;
	$dupe   = '';
	$sql    = [];

	if (cacti_sizeof($records)) {
		foreach ($records as $r) {
			if ($first) {
				$prefix .= '(`' . implode('`,`', array_keys($r)) . '`) VALUES ';
				$first = false;
			}

			$string = '(';

			foreach ($r as $c) {
				$string .= ($string == '(' ? '' : ', ') . db_qstr($c);
			}
			$string .= ')';

			$sql[] = $string;
		}

		if (cacti_sizeof($dupes)) {
			$dupe = ' ON DUPLICATE KEY UPDATE ';
			$i    = 0;

			foreach ($dupes as $item) {
				$dupe .= ($i == 0 ? '' : ', ') . "$item=VALUES($item)";
				$i++;
			}
		}

		$sqln = array_chunk($sql, 1000);

		foreach ($sqln as $sql) {
			$osql = implode(',', $sql);
			db_execute($prefix . $osql . $dupe, true, $db_cnn);
		}
	}

	return cacti_sizeof($records);
}

/**
 * remote_poller_up - Given a remote poller id, check if it has responded
 * recently, and if so, return true else return false.
 *
 * @param int $poller_id The remote poller id
 *
 * @return bool True if up else false
 */
function remote_poller_up(int $poller_id) : bool {
	$gone_time = intval(read_config_option('poller_interval')) * 2;

	if (empty($poller_id) || $poller_id <= 1) {
		return false;
	}

	$up_poller = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM poller
		WHERE UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) < ?
		AND id = ?
		AND disabled = ""',
		[$gone_time, $poller_id]);

	if ($up_poller) {
		return true;
	} else {
		return false;
	}
}

function should_ignore_from_replication(string $path) : bool {
	$entry = basename($path);

	if ($entry == '.' || $entry == '..' || $entry == '.git' || $entry == '') {
		return true;
	}

	// Never replicate repository and tooling metadata files that may live in
	// Cacti's base directory or any other cached directory (scripts, resource,
	// plugins, etc.). These are development artifacts with no runtime purpose
	// on a remote data collector.
	if (in_array($entry, ['.gitignore', '.htaccess.dist', '.mdl_style.rb', '.mdlrc'], true)) {
		return true;
	}

	$normalized = str_replace('\\', '/', $path);

	// update_db_from_path() consults this helper with absolute file paths, so
	// strip the installation root first. Otherwise an ancestor directory that
	// merely happens to be named 'tests' (e.g. Cacti installed under
	// /srv/tests/cacti) would reject every ordinary file. Cache-relative
	// paths (plugins/foo/tests/Bar.php) do not start with the root and are
	// left unchanged.
	if (defined('CACTI_PATH_BASE') && CACTI_PATH_BASE != '') {
		$base = rtrim(str_replace('\\', '/', CACTI_PATH_BASE), '/');

		if ($base != '' && str_starts_with($normalized, $base . '/')) {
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

function get_remote_poller_ids_from_graphs(mixed $graphs) : array {
	// callers pass either an array of ids or a comma separated list
	if (!is_array($graphs)) {
		$graphs = explode(',', (string) $graphs);
	}

	[$in, $params] = db_in_params($graphs);

	if ($in !== '') {
		return array_rekey(
			db_fetch_assoc_prepared("SELECT DISTINCT poller_id
				FROM host AS h
				INNER JOIN graph_local AS gl
				ON h.id = gl.host_id
				WHERE poller_id != 1
				AND gl.id IN ($in)", $params),
			'poller_id', 'poller_id'
		);
	} else {
		return [];
	}
}

function get_remote_poller_ids_from_data_sources(mixed $data_sources) : array {
	// callers pass either an array of ids or a comma separated list
	if (!is_array($data_sources)) {
		$data_sources = explode(',', (string) $data_sources);
	}

	[$in, $params] = db_in_params($data_sources);

	if ($in !== '') {
		return array_rekey(
			db_fetch_assoc_prepared("SELECT DISTINCT poller_id
				FROM host AS h
				INNER JOIN data_local AS dl
				ON h.id = dl.host_id
				WHERE poller_id != 1
				AND dl.id IN ($in)", $params),
			'poller_id', 'poller_id'
		);
	} else {
		return [];
	}
}

function get_remote_poller_ids_from_devices(mixed $devices) : array {
	// callers pass either an array of ids or a comma separated list
	if (!is_array($devices)) {
		$devices = explode(',', (string) $devices);
	}

	[$in, $params] = db_in_params($devices);

	if ($in !== '') {
		return array_rekey(
			db_fetch_assoc_prepared("SELECT DISTINCT poller_id
				FROM host AS h
				WHERE poller_id != 1
				AND id IN ($in)", $params),
			'poller_id', 'poller_id'
		);
	} else {
		return [];
	}
}

/**
 * is_process_running - Check to see if a process is running
 * or has timed out.
 *
 * @param string $tasktype The Task Type
 * @param string $taskname The Task Name
 * @param int    $taskid   The Task ID
 *
 * @return mixed false if not running, true if running, 97 exited but not unregistered, 98 timeout and running, 99 timeout and dead
 */
function is_process_running(string $tasktype, string $taskname, int $taskid = 0) : mixed {
	if (!db_table_exists('processes')) {
		return true;
	}

	$r = db_fetch_row_prepared('SELECT *,
		IF(UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP(), UNIX_TIMESTAMP(started), 0) AS timeout_exceeded,
		UNIX_TIMESTAMP() AS `current_timestamp`
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		[$tasktype, $taskname, $taskid]);

	if (!cacti_sizeof($r)) {
		// Process is not registered or running
		return false;
	}

	if ($r['timeout_exceeded']) {
		// Process Timeed Out
		if ($r['pid'] > 0) {
			return 98;
		} else {
			return 99;
		}
	} elseif (!cacti_process_registry_row_is_local($r) || cacti_process_still_running((int) $r['pid'])) {
		// Process Running and fine, or held on another host where its pid cannot be checked
		return true;
	} else {
		// Exited process but not unregistered
		unregister_process($tasktype, $taskname, $taskid);

		return 97;
	}
}

/**
 * Determines whether a registered pid is still alive and, where observable,
 * has the same command identity as the current CLI process.
 *
 * A bare posix_kill($pid, 0) only proves that some process owns the pid. Once a
 * registered process dies without unregistering, the system is free to recycle
 * its pid for an unrelated program, and trusting the bare pid then either
 * blocks a legitimate task from starting or sends SIGTERM to a stranger. On
 * Linux the executable behind /proc gives an identity check the processes
 * table cannot (it records no start time), falling back to the command name
 * where that link cannot be read. Where /proc is unavailable, or where the
 * caller is not itself a CLI process, the bare existence test stands, which is
 * the behaviour this replaces.
 *
 * @param int $pid The pid recorded in the processes table.
 *
 * @return bool True when the pid is running and cannot be shown to belong to a
 *              different program.
 */
function cacti_process_still_running(int $pid) : bool {
	if (!cacti_process_pid_exists($pid)) {
		return false;
	}

	/* Only compare identities between processes of the same kind. The registry
	   holds CLI tasks; when the web UI asks about one, our own comm is php-fpm
	   or httpd and would never match, so the check would call a live task dead
	   and let a second copy start. Under any other SAPI, fall back. */
	if (PHP_SAPI !== 'cli') {
		return true;
	}

	/* Compare the executable each process was started from, not its command
	   name. Children are spawned from path_php_binary, so a /usr/bin/php8.1
	   child and a parent started as plain php report php8.1 against php for the
	   same interpreter; comparing names there calls a live task dead and lets a
	   second copy start. The exe link resolves both spellings to one path. */
	$self_exe  = '/proc/' . getmypid() . '/exe';
	$other_exe = '/proc/' . $pid . '/exe';

	if (is_link($self_exe) && is_link($other_exe)) {
		$mine   = readlink($self_exe);
		$theirs = readlink($other_exe);

		if ($mine !== false && $theirs !== false) {
			return $mine === $theirs;
		}
	}

	/* The exe link is only readable for our own processes, so fall back to the
	   command name where it is not. */
	$self  = '/proc/' . getmypid() . '/comm';
	$other = '/proc/' . $pid . '/comm';

	if (is_readable($self) && is_readable($other)) {
		$mine   = file_get_contents($self);
		$theirs = file_get_contents($other);

		if ($mine !== false && $theirs !== false) {
			return trim($mine) === trim($theirs);
		}
	}

	/* Re-test rather than trusting the check above, which the reads have had
	   time to make stale. */
	return cacti_process_pid_exists($pid);
}

/**
 * Returns the largest process id accepted by the platform signal adapter.
 *
 * Windows process IDs are unsigned 32-bit values and Cacti's posix_kill()
 * compatibility shim does not narrow them through the POSIX pid_t type.
 */
function cacti_process_pid_max() : int {
	return PHP_OS_FAMILY === 'Windows' && PHP_INT_SIZE >= 8 ? 4294967295 : 2147483647;
}

/**
 * Whether this process could deliver a signal to $pid.
 *
 * Two things separate this from cacti_process_still_running(). It reads EPERM as
 * stale rather than live, because a pid this process cannot signal has been
 * recycled by somebody else and the row naming it is dead. And it skips the
 * /proc identity check, because its caller reads false as "stale, clear the row
 * and run"; an identity check that answered no for a live process would clear a
 * row out from under a running collector and let a second one start.
 *
 * Bounded first, so a value pid_t cannot hold never reaches the kernel as -1.
 *
 * @param int $pid The pid recorded in a table.
 *
 * @return bool True when a signal from this process would reach that pid.
 */
function cacti_process_signalable(int $pid) : bool {
	if ($pid <= 1 || $pid > cacti_process_pid_max() || !function_exists('posix_kill')) {
		return false;
	}

	return posix_kill($pid, 0);
}

/**
 * Sends a signal to a pid that was read from a process table.
 *
 * A stored pid can hold a value the kernel will not read as the caller means
 * it. processes.pid is int(10) unsigned, so a corrupted row can carry
 * 4294967295, and posix_kill() narrows that to a 32 bit pid_t of -1, which
 * kill(2) reads as every process the caller is permitted to signal. From PHP
 * 8.5 the same value raises a ValueError and ends the collector. Refusing it
 * ahead of the call covers both, and logs the row so an operator can find it.
 *
 * init is refused as well, since a recycled or tampered row naming pid 1 would
 * otherwise reach the host's own service manager. The floor stops there.
 * Taking in the rest of the low range would exclude Cacti's own children
 * inside a pid namespace, where they hold single and double digit pids, and
 * every caller below unregisters the row whether or not the signal lands.
 * Refusing there would leave a live collector with no registry row and a
 * second one free to start against the same RRDs.
 *
 * This bounds the pid only. It deliberately does not test liveness, so the
 * call sites keep the semantics they had; those that want an identity check
 * still call cacti_process_still_running() first. A caller that owns the
 * process it is signalling, a child it started itself for instance, already
 * knows the pid is real and does not need this.
 *
 * @param int    $pid     The pid recorded in a process table.
 * @param int    $signal  The signal to send.
 * @param string $environ The log environment to record a refusal under.
 *
 * @return bool True when the signal was sent.
 */
function cacti_process_kill(int $pid, int $signal = SIGTERM, string $environ = 'POLLER') : bool {
	/* Split, because the two refusals are refused for different reasons and an
	   operator reading the log should be told which. A non-positive pid is not
	   out of pid_t range at all: kill(2) reads 0 as this process group and -1
	   as every process the caller may signal. */
	if ($pid <= 1) {
		cacti_log(sprintf('WARNING: Refusing to signal PID %s from a process table, which does not name a process a Cacti task can own!', $pid), false, $environ);

		return false;
	}

	if ($pid > cacti_process_pid_max()) {
		cacti_log(sprintf('WARNING: Refusing to signal PID %s from a process table, which is wider than pid_t and would reach the kernel as -1!', $pid), false, $environ);

		return false;
	}

	if (!function_exists('posix_kill')) {
		return false;
	}

	return posix_kill($pid, $signal);
}

/**
 * End the database connection of a registered process that was just signaled or found gone. A
 * signal does not stop a statement the process is running: the server keeps running it and
 * holding its locks until it finishes, and PHP does not run the process's signal handler until
 * then. The running statement is killed first, then the connection, which rolls back any
 * transaction it left open and releases its locks. Only another connection of this database
 * user is ended.
 *
 * @param array  $process The process table row, with the connection it recorded.
 * @param string $environ The log environment to record the action under.
 *
 * @return bool True when the statement or the connection was ended.
 */
function cacti_process_kill_db_connection(array $process, string $environ = 'POLLER') : bool {
	$connection_id = (int) ($process['connection_id'] ?? 0);

	if ($connection_id <= 0 || empty($process['started'])) {
		return false;
	}

	// connection ids start over when the server restarts, so the recorded id still names this
	// process's connection only if the server has been up since the process registered
	$uptime = db_fetch_row("SHOW GLOBAL STATUS LIKE 'Uptime'", false);

	if (!isset($uptime['Value'])) {
		return false;
	}

	// every column, since QUERY_ID exists only on MariaDB
	$thread = db_fetch_row_prepared('SELECT *
		FROM information_schema.PROCESSLIST
		WHERE ID = ?
		AND ID != CONNECTION_ID()
		AND USER = SUBSTRING_INDEX(CURRENT_USER(), "@", 1)
		AND UNIX_TIMESTAMP() - ? <= UNIX_TIMESTAMP(?)',
		[$connection_id, (int) $uptime['Value'], $process['started']]);

	if (!is_array($thread) || !cacti_sizeof($thread)) {
		return false;
	}

	cacti_log(sprintf('WARNING: Ending database connection %d of the killed process, busy for %d seconds.', $connection_id, $thread['TIME']), false, $environ);

	// MariaDB kills a statement by its own query id, which is not the connection id, so a
	// statement that has already finished is never mistaken for the next one. MySQL has no
	// query id and kills the statement the connection is running.
	$query_killed = false;

	if (($thread['COMMAND'] ?? '') !== 'Sleep') {
		if (isset($thread['QUERY_ID'])) {
			$query_killed = (bool) db_execute_prepared('KILL QUERY ID ?', [(int) $thread['QUERY_ID']], false);
		} else {
			$query_killed = (bool) db_execute_prepared('KILL QUERY ?', [$connection_id], false);
		}
	}

	// the process may already have closed the connection once its statement ended
	$connection_killed = (bool) db_execute_prepared('KILL CONNECTION ?', [$connection_id], false);

	return $query_killed || $connection_killed;
}

/**
 * Tests whether a pid exists without treating a permissions failure as exit.
 *
 * POSIX kill(2) reports EPERM when the process exists but the caller cannot
 * signal it. PHP exposes errno through posix_get_last_error(), while the
 * numeric EPERM constant is supplied by ext-sockets rather than ext-posix.
 *
 * A pid wider than pid_t is refused before it reaches posix_kill(). Through PHP
 * 8.4 that call narrows its argument to a 32 bit pid_t, so a processes.pid of
 * 4294967295, the maximum its int(10) unsigned column holds, arrives as -1 and
 * kill(2) reads it as every process the caller may signal; a caller that asks
 * here first then reads a dead registry row as live and SIGTERMs it. From PHP
 * 8.5 the same value raises a ValueError, which ends the poller instead. Sites
 * that signal a stored pid without asking are unaffected by this bound.
 *
 * @param int $pid The pid to check.
 *
 * @return bool True when the process exists or signalling it is forbidden.
 */
function cacti_process_pid_exists(int $pid) : bool {
	if ($pid <= 0 || $pid > cacti_process_pid_max() || !function_exists('posix_kill')) {
		return false;
	}

	if (posix_kill($pid, 0)) {
		return true;
	}

	$eperm = defined('SOCKET_EPERM') ? SOCKET_EPERM : 1;

	return function_exists('posix_get_last_error') && posix_get_last_error() === $eperm;
}

/**
 * Returns the name this host records against the process registrations it
 * makes.
 *
 * A pid only means something on the host that issued it.  When a poller moves
 * to another host mid-run, the rows its old host registered must not be read
 * against the new host's process table.
 *
 * @return string The host name, truncated to the width of processes.hostname.
 */
function cacti_process_registry_hostname() : string {
	static $hostname = null;

	if ($hostname === null) {
		$name     = gethostname();
		$hostname = substr($name !== false && $name !== '' ? $name : php_uname('n'), 0, 100);
	}

	return $hostname;
}

/**
 * Whether a registry row was registered by this host, so that its pid can be
 * tested or signalled here.
 *
 * Rows written before the hostname column existed carry an empty name and are
 * treated as local, which is how every row was read before.
 *
 * @param array $r A row from the processes table.
 *
 * @return bool True when the row's pid belongs to this host.
 */
function cacti_process_registry_row_is_local(array $r) : bool {
	$hostname = (string) ($r['hostname'] ?? '');

	return $hostname === '' || $hostname === cacti_process_registry_hostname();
}

/**
 * Removes registry rows whose process no longer exists on this host.
 *
 * A process that is killed, or a host that restarts, leaves its rows behind now
 * that they are no longer held in memory.
 *
 * Only rows this host registered are examined.  A row from another host names
 * a pid in that host's process table, and testing it here would remove the
 * registration of a task still running there.  Rows without a host name, from
 * before the column existed, are left to their task's timeout for the same
 * reason.
 *
 * Only the existence of the pid is tested. cacti_process_still_running() also
 * compares the target with the calling script, which suits a task checking its
 * own previous run but would report every other task's process as gone when
 * called from here. A pid that has been reused by an unrelated program keeps
 * its row until the task's timeout retires it.
 *
 * @return int The number of rows removed.
 */
function cacti_process_registry_prune() : int {
	// without a way to test a pid, every row would look dead
	if (!function_exists('posix_kill') || !db_table_exists('processes') || !db_column_exists('processes', 'hostname')) {
		return 0;
	}

	$removed   = 0;
	$processes = db_fetch_assoc_prepared('SELECT *
		FROM processes
		WHERE hostname = ?',
		[cacti_process_registry_hostname()]);

	if (is_array($processes)) {
		foreach ($processes as $r) {
			// a pid this account may not signal still exists
			if (cacti_process_pid_exists((int) $r['pid'])) {
				continue;
			}

			cacti_log(sprintf('NOTE: Removing registered process that is no longer running! (%s, %s, %s, %s)', $r['tasktype'], $r['taskname'], $r['taskid'], $r['pid']), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

			if (cacti_process_registry_retire($r)) {
				$removed++;
			}
		}
	}

	return $removed;
}

/**
 * Deletes exactly the registry row that was read, and no row that has replaced
 * it since.
 *
 * Retiring a row by task alone, or by task and pid, can delete a registration
 * another process made after the row was read, and pids can coincide across
 * hosts.  The row id cannot.
 *
 * @param array $r A row read from the processes table, including its id.
 *
 * @return bool True when the row was deleted.
 */
function cacti_process_registry_retire(array $r) : bool {
	$deleted = db_execute_prepared('DELETE FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?
		AND pid = ?',
		[$r['id'], $r['tasktype'], $r['taskname'], $r['taskid'], $r['pid']]);

	// a failed statement's error logging can overwrite the shared affected-row count
	return $deleted !== false && db_affected_rows() > 0;
}

/**
 * Creates a database-backed mutex for one logical process-registry entry.
 *
 * @param string $tasktype The task type.
 * @param string $taskname The task name.
 * @param int    $taskid   The task id.
 * @param int    $ttl      Seconds the lock lasts.
 *
 * @return CactiProcessLock|false The lock, or false when it cannot be created.
 */
function cacti_process_registry_lock(string $tasktype, string $taskname, int $taskid, int $ttl = CactiProcessLock::TTL) : CactiProcessLock|false {
	global $database_default, $database_hostname, $database_port, $database_sessions;

	$key        = "$database_hostname:$database_port:$database_default";
	$connection = $database_sessions[$key] ?? null;

	if (!$connection instanceof PDO) {
		cacti_log(sprintf('ERROR: Process registry lock has no database connection! (%s, %s, %s)', $tasktype, $taskname, $taskid), false, 'POLLER');

		return false;
	}

	try {
		return CactiProcessLock::fromPdo($connection, $tasktype, $taskname, $taskid, $ttl);
	} catch (Throwable $e) {
		cacti_log(sprintf('ERROR: Unable to create process registry lock! (%s, %s, %s): %s', $tasktype, $taskname, $taskid, $e->getMessage()), false, 'POLLER');

		return false;
	}
}

/**
 * register_process_start - public function to register a process
 * in Cacti's process table
 *
 * @param string $tasktype Mandatory task type
 * @param string $taskname Mandatory task name
 * @param int    $taskid   Optional task id
 * @param int    $timeout  Optional timeout
 *
 * @return bool success true if you can start running, else false if
 *              another version is running and has not ended.
 */
function register_process_start(string $tasktype, string $taskname, int $taskid = 0, int $timeout = 300) : bool {
	if (!db_table_exists('processes')) {
		return true;
	}

	$lock = cacti_process_registry_lock($tasktype, $taskname, $taskid);

	if ($lock === false) {
		return false;
	}

	try {
		if (!$lock->acquire()) {
			cacti_log(sprintf('NOTE: Process registry is being updated by another process! (%s, %s, %s)', $tasktype, $taskname, $taskid), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

			return false;
		}
	} catch (Throwable $e) {
		cacti_log(sprintf('ERROR: Unable to acquire process registry lock! (%s, %s, %s): %s', $tasktype, $taskname, $taskid, $e->getMessage()), false, 'POLLER');

		return false;
	}

	try {
		return register_process_start_locked($tasktype, $taskname, $taskid, $timeout);
	} finally {
		try {
			$lock->release();
		} catch (Throwable $e) {
			cacti_log(sprintf('WARNING: Unable to release process registry lock! (%s, %s, %s): %s', $tasktype, $taskname, $taskid, $e->getMessage()), false, 'POLLER');
		}
	}
}

/**
 * Performs registration while register_process_start() owns the task mutex.
 *
 * @param string $tasktype Mandatory task type.
 * @param string $taskname Mandatory task name.
 * @param int    $taskid   Task id supplied by register_process_start().
 * @param int    $timeout  Timeout supplied by register_process_start().
 *
 * @return bool True when this process may start.
 */
function register_process_start_locked(string $tasktype, string $taskname, int $taskid, int $timeout) : bool {
	$pid        = getmypid();
	$registered = false;

	$r = db_fetch_row_prepared('SELECT *,
		IF(UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP(), UNIX_TIMESTAMP(started), 0) AS timeout_exceeded,
		UNIX_TIMESTAMP() AS `current_timestamp`
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		[$tasktype, $taskname, $taskid]);

	if (!cacti_sizeof($r)) {
		cacti_log(sprintf('NOTE: Registering process! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $pid), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

		$registered = register_process($tasktype, $taskname, $taskid, (int) $pid, $timeout);
	} elseif ($r['timeout_exceeded']) {
		if ($r['pid'] > 0) {
			if (!cacti_process_registry_row_is_local($r)) {
				cacti_log(sprintf('WARNING: Retiring timed-out process registered on another host without signalling it! (%s, %s, %s, Process %s, Host %s)', $tasktype, $taskname, $taskid, $r['pid'], $r['hostname']), false, 'POLLER');
			} elseif (cacti_process_still_running((int) $r['pid'])) {
				cacti_log(sprintf('ERROR: Process being killed due to timeout! (%s, %s, %s, Process %s, Time %s, Timeout %s, Timestamp %s)', $tasktype, $taskname, $taskid, $r['pid'], $r['timeout_exceeded'], $r['timeout'], $r['current_timestamp']), false, 'POLLER');

				cacti_process_kill((int) $r['pid'], SIGTERM);
			}

			if (cacti_process_registry_row_is_local($r)) {
				cacti_process_kill_db_connection($r);
			}

			cacti_process_registry_retire($r);
			$registered = register_process($tasktype, $taskname, $taskid, (int) $pid, $timeout);
		} else {
			// Should never be reached
			cacti_log(sprintf('ERROR: Failed registering process.  Invalid pid found.  Unable to kill! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $r['pid']), false, 'POLLER');

			return false;
		}
	} elseif (!cacti_process_registry_row_is_local($r)) {
		cacti_log(sprintf('NOTE: Failed registering process.  Process is registered on another host and has not timed out! (%s, %s, %s, %s, Host %s)', $tasktype, $taskname, $taskid, $pid, $r['hostname']), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

		return false;
	} elseif (cacti_process_still_running((int) $r['pid'])) {
		cacti_log(sprintf('NOTE: Failed registering process.  Old process still running and has not timed out! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $pid), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

		return false;
	} else {
		cacti_log(sprintf('WARNING: Detected process that is exited and did not unregister first! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $pid), false, 'POLLER');
		cacti_process_kill_db_connection($r);

		cacti_process_registry_retire($r);
		$registered = register_process($tasktype, $taskname, $taskid, (int) $pid, $timeout);
	}

	if (!$registered) {
		cacti_log(sprintf('NOTE: Failed registering process.  Another process registered first! (%s, %s, %s, %s)', $tasktype, $taskname, $taskid, $pid), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);
	}

	// Publish our registration first. If both scopes start together, at least one sees the other.
	if ($registered && $tasktype === 'psync' && poller_sync_overlaps($taskname)) {
		unregister_process($tasktype, $taskname, $taskid, (int) $pid);

		return false;
	}

	return $registered;
}

/** An all-collector sync (POLLER:0) shares every targeted sync's pending request. */
function poller_sync_overlaps(string $taskname) : bool {
	$others = db_fetch_assoc_prepared('SELECT *, UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP() AS expired
		FROM processes WHERE tasktype = ? AND taskname != ?', ['psync', $taskname]);

	if (!is_array($others)) {
		return true;
	}

	$id = (int) substr($taskname, strlen('POLLER:'));

	foreach ($others as $other) {
		$other_id = (int) substr($other['taskname'], strlen('POLLER:'));

		if ($id && $other_id && $id !== $other_id) {
			continue;
		}

		// A long local sync may still be working after its registration timeout.
		if (cacti_process_registry_row_is_local($other) && function_exists('posix_kill')) {
			if (cacti_process_pid_exists((int) $other['pid'])) {
				return true;
			}
		} elseif (!$other['expired']) {
			return true;
		}
	}

	return false;
}

/**
 * Returns the rows of a cleanup loop that this host may test and signal,
 * retiring another host's rows once they have timed out.
 *
 * A pid registered on another host names a process there, so a cleanup loop
 * must not test or signal it here.  Left in place for good, though, the row of
 * a child that died with its host would hold a task, or a parent waiting for
 * its children to drain, until someone retired it by hand.  Once its timeout
 * has passed it is retired by id, without a signal.
 *
 * @param mixed $rows Rows read from the processes table, including their ids.
 *
 * @return array The rows registered by this host, or before hostnames were recorded.
 */
function cacti_process_registry_local_rows(mixed $rows) : array {
	$local = [];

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
			[$r['id'], $r['pid']]);
	}

	return $local;
}

/**
 * Retires the timed-out registrations another host made for a task, without
 * signalling anything.
 *
 * For callers that count registrations rather than reading them, such as a
 * parent waiting for its children to drain after its poller moved host.
 *
 * @param string $tasktype The task type.
 * @param string $taskname The task name.
 *
 * @return int The number of rows retired.
 */
function cacti_process_registry_retire_expired_foreign(string $tasktype, string $taskname) : int {
	if (!db_column_exists('processes', 'hostname')) {
		return 0;
	}

	$deleted = db_execute_prepared('DELETE FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND hostname NOT IN (\'\', ?)
		AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
		[$tasktype, $taskname, cacti_process_registry_hostname()]);

	return $deleted === false ? 0 : (int) db_affected_rows();
}

/**
 * register_process - register a process in Cacti's process table
 *
 * @param string $tasktype Mandatory task type
 * @param string $taskname Mandatory task name
 * @param int    $taskid   Mandatory task id
 * @param int    $pid      Mandatory pid
 * @param int    $timeout  Mandatory timeout
 *
 * @return bool True when this process now holds the task, false when another
 *              process holds it or the task key does not fit the table.
 */
function register_process(string $tasktype, string $taskname, int $taskid, int $pid, int $timeout) : bool {
	if (!db_table_exists('processes')) {
		return true;
	}

	/* INSERT IGNORE would store a truncated key that no lookup or release matches,
	   and that the unique key would then hold against every task sharing its prefix */
	if (mb_strlen($tasktype) > 64 || mb_strlen($taskname) > 40) {
		cacti_log(sprintf('ERROR: Refusing to register a process whose task type or name is too long for the process table! (%s, %s, %s)', $tasktype, $taskname, $taskid), false, 'POLLER');

		return false;
	}

	$columns = 'tasktype, taskname, taskid, pid, timeout';
	$values  = '?, ?, ?, ?, ?';
	$params  = [$tasktype, $taskname, $taskid, $pid, $timeout];

	if (db_column_exists('processes', 'hostname')) {
		$columns .= ', hostname';
		$values .= ', ?';
		$params[] = cacti_process_registry_hostname();
	}

	// A pooled web worker can keep its connection beyond this request.
	if (PHP_SAPI === 'cli' && db_column_exists('processes', 'connection_id')) {
		$columns .= ', connection_id';
		$values .= ', CONNECTION_ID()';
	}

	$inserted = db_execute_prepared("INSERT IGNORE INTO processes ($columns, started, last_update)
		VALUES ($values, NOW(), NOW())", $params);

	/* the unique task key lets one insert through when two processes register together;
	   a failed statement's error logging can overwrite the shared affected-row count */
	return $inserted !== false && db_affected_rows() > 0;
}

/**
 * unregister_process - remove a process from Cacti's process table
 *
 * Only rows this host registered, or rows from before the hostname column
 * existed, are removed.  A worker left running on a host its poller has moved
 * away from would otherwise release the registration its replacement made.
 *
 * @param string $tasktype Mandatory task type
 * @param string $taskname Mandatory task name
 * @param int    $taskid   Optional task id
 * @param int    $pid      Optional task pid
 */
function unregister_process(string $tasktype, string $taskname, int $taskid = 0, int $pid = -1) : bool {
	if (!db_table_exists('processes')) {
		return true;
	}

	if (db_column_exists('processes', 'hostname')) {
		$hostname = cacti_process_registry_hostname();

		if ($pid === -1) {
			db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND hostname IN (\'\', ?)',
				[$tasktype, $taskname, $taskid, $hostname]);
		} else {
			db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND pid = ?
				AND hostname IN (\'\', ?)',
				[$tasktype, $taskname, $taskid, $pid, $hostname]);
		}
	} elseif ($pid === -1) {
		db_execute_prepared('DELETE FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?',
			[$tasktype, $taskname, $taskid]);
	} else {
		db_execute_prepared('DELETE FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?
			AND pid = ?',
			[$tasktype, $taskname, $taskid, $pid]);
	}

	return true;
}

/**
 * heartbeat_process - update the process table last_update timestamp
 *
 * @param string $tasktype Mandatory task type
 * @param string $taskname Mandatory task name
 * @param int    $taskid   Optional task id
 */
function heartbeat_process(string $tasktype, string $taskname, int $taskid = 0) : bool {
	if (!db_table_exists('processes')) {
		return true;
	}

	db_execute_prepared('UPDATE processes
		SET last_update = NOW()
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		[$tasktype, $taskname, $taskid]);

	return true;
}

/**
 * timeout_kill_registered_processes - allow a Cacti plugin or scheduled task to
 * be bulk cleaned.
 *
 * @param string $tasktype Optional task type
 * @param string $taskname Optional task name
 * @param int    $taskid   Optional task id
 * @param int    $pid      Optional pid
 */
function timeout_kill_registered_processes(string $tasktype = '', string $taskname = '', int $taskid = 0, int $pid = -1) : bool {
	if (!db_table_exists('processes')) {
		return true;
	}

	$sql_where = '';
	$params    = [];

	if ($tasktype !== '') {
		$sql_where .= ' AND tasktype = ?';
		$params[] = $tasktype;
	}

	if ($taskname !== '') {
		$sql_where .= ' AND taskname = ?';
		$params[] = $taskname;
	}

	if ($taskid !== 0) {
		$sql_where .= ' AND taskid = ?';
		$params[] = $taskid;
	}

	if ($pid !== -1) {
		$sql_where .= ' AND pid = ?';
		$params[] = $pid;
	}

	$processes = db_fetch_assoc_prepared("SELECT *
		FROM processes
		WHERE UNIX_TIMESTAMP() > UNIX_TIMESTAMP(started) + timeout
		$sql_where", $params);

	if (cacti_sizeof($processes)) {
		foreach ($processes as $r) {
			if (!cacti_process_registry_row_is_local($r)) {
				cacti_log(sprintf('ERROR: Process registered on another host timed out and was not signalled! (%s, %s, %s, %s, Host %s)', $r['tasktype'], $r['taskname'], $r['taskid'], $r['pid'], $r['hostname']), false, 'POLLER');
			} elseif (cacti_process_still_running((int) $r['pid'])) {
				cacti_log(sprintf('ERROR: Process killed due to timeout! (%s, %s, %s, %s)', $r['tasktype'], $r['taskname'], $r['taskid'], $r['pid']), false, 'POLLER');
				cacti_process_kill((int) $r['pid'], SIGTERM);
			} else {
				cacti_log(sprintf('ERROR: Detected process that is gone and did not unregister first! (%s, %s, %s, %s)', $r['tasktype'], $r['taskname'], $r['taskid'], $r['pid']), false, 'POLLER');
			}

			if (cacti_process_registry_row_is_local($r)) {
				cacti_process_kill_db_connection($r);
			}

			cacti_process_registry_retire($r);
		}
	}

	return true;
}
