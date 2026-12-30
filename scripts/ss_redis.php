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

// An INFO ALL reply is a few kilobytes; a larger one is refused unread.
const SS_REDIS_MAX_REPLY_BYTES = 4194304;

// A reply header is a type byte and a length or a short status line.
const SS_REDIS_MAX_LINE_BYTES = 1024;

// No counter Redis reports is this long; a longer value is reported as U.
const SS_REDIS_MAX_VALUE_BYTES = 32;

// Seconds allowed for the whole exchange, connect excluded.
const SS_REDIS_TIMEOUT = 5.0;

if (!isset($called_by_script_server)) {
	include_once(__DIR__ . '/../include/cli_check.php');
	include_once(__DIR__ . '/../lib/snmp.php');

	array_shift($_SERVER['argv']);

	print call_user_func_array('ss_redis', $_SERVER['argv']);
}

/**
 * Script Server entry point for Redis and Valkey operational metrics.
 *
 * @param string $host     Hostname or IP address (or 'localhost' for socket).
 * @param string $port     TCP port (default 6379).
 * @param string $password Optional Redis/Valkey password (AUTH).
 * @param string $section  Metric section (clients, memory, commands, persistence,
 *                         replication, cpu_network, or all).
 * @param string $socket   Optional Unix socket path when $host is localhost.
 * @param string $tls      Use TLS ('1' or 'true') for TCP connections.
 * @param string $username Optional ACL user (Redis 6 and later); AUTH sends it with the password, which it requires.
 *
 * @return string Space-separated key:value pairs, or 'U' on error.
 */
function ss_redis(
	string $host = '',
	string $port = '6379',
	string $password = '',
	string $section = 'all',
	string $socket = '',
	string $tls = '0',
	string $username = ''
): string {
	$host = trim($host);

	if ($host === '' || preg_match('/[\/?#@\\\\\s;]/', $host) || !ss_redis_host_ok($host)) {
		cacti_log('ERROR: ss_redis - Invalid or missing host parameter', false, 'POLLER');

		return 'U';
	}

	$portNum = (int) $port;

	if ($portNum < 1 || $portNum > 65535) {
		$portNum = 6379;
	}

	$section = trim($section);

	if ($section === '') {
		$section = 'all';
	}

	$useTls   = in_array(strtolower(trim($tls)), ['1', 'true', 'yes', 'on'], true);
	$username = trim($username);

	// checked before connecting, so a setup error opens no connection
	if (!ss_redis_credentials_ok($host, $password, $username)) {
		return 'U';
	}

	$stream = ss_redis_connect($host, $portNum, $socket, $useTls);

	if ($stream === null) {
		return 'U';
	}

	try {
		return ss_redis_collect($stream, $host, $password, $section, $username);
	} finally {
		fclose($stream);
	}
}

/**
 * Check that a username comes with a password.  AUTH needs a password, so a
 * username alone is a setup error, not an anonymous login; it is logged.
 *
 * @param string $host     Host label for logging.
 * @param string $password Optional password.
 * @param string $username Optional ACL user.
 *
 * @return bool False when a username is set without a password.
 */
function ss_redis_credentials_ok(string $host, string $password, string $username): bool {
	if ($username !== '' && $password === '') {
		cacti_log('WARNING: ss_redis - A username is set for ' . $host . ' but no password; set both for an ACL user, or neither', false, 'POLLER');

		return false;
	}

	return true;
}

/**
 * Check for an IPv6 address without brackets, such as 2001:db8::7 or fe80::1%eth0.
 *
 * @param string $host Host to check.
 *
 * @return bool True for an IPv6 address, with or without a zone.
 */
function ss_redis_is_ipv6(string $host) : bool {
	$parts = explode('%', $host, 2);

	return filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
		&& (!isset($parts[1]) || preg_match('/^[\w.-]+$/D', $parts[1]) === 1);
}

/**
 * Check that the host does not carry a port, which would replace the Port field.
 *
 * @param string $host Host from the data source.
 *
 * @return bool False when a colon is not part of an IPv6 address, bare or in brackets.
 */
function ss_redis_host_ok(string $host) : bool {
	return !str_contains($host, ':') || ss_redis_is_ipv6((string) preg_replace('/^\[(.*)\]$/D', '$1', $host));
}

/**
 * Build the stream address of a Redis/Valkey server.
 *
 * @param string $host   Validated hostname or IP.
 * @param int    $port   TCP port.
 * @param bool   $useTls Whether to wrap TCP in TLS.
 *
 * @return string Address for stream_socket_client().
 */
function ss_redis_target(string $host, int $port, bool $useTls) : string {
	// without brackets the port would read as part of an IPv6 address
	if (ss_redis_is_ipv6($host)) {
		$host = '[' . $host . ']';
	}

	return ($useTls ? 'tls' : 'tcp') . '://' . $host . ':' . $port;
}

/**
 * Open a socket connection to Redis/Valkey.
 *
 * @param string $host   Validated hostname or IP.
 * @param int    $port   TCP port.
 * @param string $socket Optional Unix socket path.
 * @param bool   $useTls Whether to wrap TCP in TLS.
 *
 * @return resource|null Connected stream resource or null on failure.
 */
function ss_redis_connect(string $host, int $port, string $socket = '', bool $useTls = false) {
	if ($socket !== '' && ($host === 'localhost' || $host === '127.0.0.1')) {
		if (preg_match('/[;\s\x00]/', $socket)) {
			cacti_log('ERROR: ss_redis - Invalid socket parameter for ' . $host, false, 'POLLER');

			return null;
		}
		$target = 'unix://' . $socket;
	} else {
		$target = ss_redis_target($host, $port, $useTls);
	}

	$errno  = 0;
	$errstr = '';
	$stream = @stream_socket_client($target, $errno, $errstr, 5.0);

	if (!is_resource($stream)) {
		cacti_log('ERROR: ss_redis - Connection failed for ' . $host . ':' . $port, false, 'POLLER');

		return null;
	}

	return $stream;
}

/**
 * Authenticate (if needed), run INFO ALL, and format the requested section.
 *
 * @param resource $stream   Connected stream resource.
 * @param string   $host     Host label for logging.
 * @param string   $password Optional password.
 * @param string   $section  Metric section.
 * @param string   $username Optional ACL user, sent as AUTH <username> <password>; without a password it is an error.
 *
 * @return string Formatted metric output or 'U' on error.
 */
function ss_redis_collect($stream, string $host, string $password, string $section, string $username = ''): string {
	// one deadline for every read, so a slow server cannot hold the poller for long
	$deadline = microtime(true) + SS_REDIS_TIMEOUT;

	if (!ss_redis_credentials_ok($host, $password, $username)) {
		return 'U';
	}

	if ($password !== '') {
		ss_redis_write_command($stream, $username !== '' ? ['AUTH', $username, $password] : ['AUTH', $password]);
		$authReply = ss_redis_read_reply($stream, $deadline);

		if ($authReply === null || str_starts_with($authReply, '-')) {
			cacti_log('ERROR: ss_redis - Authentication failed for ' . $host, false, 'POLLER');

			return 'U';
		}
	}

	ss_redis_write_command($stream, ['INFO', 'ALL']);
	$infoRaw = ss_redis_read_reply($stream, $deadline);

	if ($infoRaw === null || str_starts_with($infoRaw, '-')) {
		cacti_log('ERROR: ss_redis - INFO command failed for ' . $host, false, 'POLLER');

		return 'U';
	}

	$info = ss_redis_parse_info($infoRaw);

	return ss_redis_format($info, $section);
}

/**
 * Encode and write a RESP2 array command to a stream.
 *
 * @param resource          $stream Stream handle.
 * @param array<int,string> $args   Command arguments.
 */
function ss_redis_write_command($stream, array $args): void {
	$cmd = '*' . count($args) . "\r\n";

	foreach ($args as $arg) {
		$cmd .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
	}

	fwrite($stream, $cmd);
}

/**
 * Read one RESP2 simple string, error, or bulk string reply.
 *
 * A header longer than SS_REDIS_MAX_LINE_BYTES, a bulk string longer than
 * SS_REDIS_MAX_REPLY_BYTES, or a reply not complete by $deadline is refused.
 * The stream is read without blocking, so a server that sends a few bytes
 * at a time cannot keep a read going past the deadline.
 *
 * @param resource   $stream   Stream handle.
 * @param float|null $deadline microtime(true) by which the reply must have arrived; null for SS_REDIS_TIMEOUT from now.
 *
 * @return string|null Reply string (or '-ERR ...' on error), or null on EOF, timeout or a refused reply.
 */
function ss_redis_read_reply($stream, ?float $deadline = null): ?string {
	$deadline ??= microtime(true) + SS_REDIS_TIMEOUT;

	stream_set_blocking($stream, false);

	try {
		$line = ss_redis_read_line($stream, $deadline);

		if ($line === null) {
			return null;
		}

		$prefix  = $line[0];
		$payload = rtrim(substr($line, 1), "\r\n");

		if ($prefix === '+' || $prefix === '-' || $prefix === ':') {
			return $prefix === '-' ? '-' . $payload : $payload;
		}

		if ($prefix !== '$' || !preg_match('/^-?\d+$/', $payload)) {
			return null;
		}

		$len = (int) $payload;

		if ($len < 0) {
			return '';
		}

		if ($len > SS_REDIS_MAX_REPLY_BYTES) {
			return null;
		}

		$body = ss_redis_read_bytes($stream, $len + 2, $deadline);

		return $body === null ? null : substr($body, 0, $len);
	} finally {
		stream_set_blocking($stream, true);
	}
}

/**
 * Read a reply header, up to and including its line end.
 *
 * @param resource $stream   Stream handle, in non-blocking mode.
 * @param float    $deadline microtime(true) the line must have arrived by.
 *
 * @return string|null The line, or null on EOF, timeout or no line end within SS_REDIS_MAX_LINE_BYTES.
 */
function ss_redis_read_line($stream, float $deadline): ?string {
	$line = '';

	// a byte at a time, so nothing after the line end is taken from the stream
	while (strlen($line) < SS_REDIS_MAX_LINE_BYTES) {
		$byte = ss_redis_read_bytes($stream, 1, $deadline);

		if ($byte === null) {
			return null;
		}

		$line .= $byte;

		if ($byte === "\n") {
			return $line;
		}
	}

	return null;
}

/**
 * Read exactly $length bytes.
 *
 * @param resource $stream   Stream handle, in non-blocking mode.
 * @param int      $length   Bytes to read, at least 1.
 * @param float    $deadline microtime(true) the bytes must have arrived by.
 *
 * @return string|null The bytes, or null on EOF or timeout.
 */
function ss_redis_read_bytes($stream, int $length, float $deadline): ?string {
	$buf = '';

	while (strlen($buf) < $length) {
		// data PHP or TLS has already buffered is not visible to stream_select()
		$chunk = fread($stream, max(1, $length - strlen($buf)));

		if ($chunk === false) {
			return null;
		}

		if ($chunk !== '') {
			$buf .= $chunk;

			continue;
		}

		if (feof($stream) || !ss_redis_wait($stream, $deadline)) {
			return null;
		}
	}

	return $buf;
}

/**
 * Wait until the stream has data to read or $deadline passes.
 *
 * @param resource $stream   Stream handle.
 * @param float    $deadline microtime(true) to wait until.
 *
 * @return bool True when there is data (or EOF) to read, false at the deadline.
 */
function ss_redis_wait($stream, float $deadline): bool {
	$left = $deadline - microtime(true);

	if ($left <= 0) {
		return false;
	}

	$read   = [$stream];
	$write  = null;
	$except = null;

	return @stream_select($read, $write, $except, (int) $left, (int) (($left - floor($left)) * 1000000)) > 0;
}

/**
 * Parse Redis/Valkey INFO output into a flat metric map.
 *
 * @param string $raw Raw INFO ALL response body.
 *
 * @return array<string, string>
 */
function ss_redis_parse_info(string $raw): array {
	$out         = [];
	$totalKeys   = 0;
	$hasKeyspace = false;
	$complete    = true;

	foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
		$line = trim($line);

		if ($line === '# Keyspace') {
			$hasKeyspace = true;
		}

		if ($line === '' || str_starts_with($line, '#')) {
			continue;
		}

		$pos = strpos($line, ':');

		if ($pos === false) {
			continue;
		}

		$k = substr($line, 0, $pos);
		$v = substr($line, $pos + 1);

		if (preg_match('/^db\d+$/', $k)) {
			$hasKeyspace = true;

			if (preg_match('/(?:^|,)keys=(\d+)(?:,|$)/', $v, $m)) {
				$totalKeys += (int) $m[1];
			} else {
				$complete = false;
			}
		}

		$out[$k] = $v;
	}

	$out['_total_keys'] = $hasKeyspace && $complete ? (string) $totalKeys : 'U';

	return $out;
}

/**
 * Format parsed Redis/Valkey INFO metrics into Cacti output.
 *
 * @param array<string, string> $info    Parsed INFO map.
 * @param string                $section Section name or 'all'.
 *
 * @return string Space-separated key:value pairs, or 'U' on unknown section.
 */
function ss_redis_format(array $info, string $section = 'all'): string {
	$num = static function (string $key) use ($info): string {
		$val = $info[$key] ?? null;

		return is_numeric($val) && strlen((string) $val) <= SS_REDIS_MAX_VALUE_BYTES ? (string) $val : 'U';
	};

	$sections = [
		'clients' => [
			'connected_clients'  => $num('connected_clients'),
			'blocked_clients'    => $num('blocked_clients'),
			'tracking_clients'   => $num('tracking_clients'),
			'rejected_conns'     => $num('rejected_connections'),
			'total_conns_rec'    => $num('total_connections_received'),
		],
		'memory' => [
			'used_memory'        => $num('used_memory'),
			'used_memory_rss'    => $num('used_memory_rss'),
			'used_memory_peak'   => $num('used_memory_peak'),
			'mem_frag_ratio'     => $num('mem_fragmentation_ratio'),
			'maxmemory'          => $num('maxmemory'),
		],
		'commands' => [
			'instant_ops_sec'    => $num('instantaneous_ops_per_sec'),
			'keyspace_hits'      => $num('keyspace_hits'),
			'keyspace_misses'    => $num('keyspace_misses'),
			'expired_keys'       => $num('expired_keys'),
			'evicted_keys'       => $num('evicted_keys'),
			'total_cmd_proc'     => $num('total_commands_processed'),
		],
		'persistence' => [
			'rdb_changes_unsaved' => $num('rdb_changes_since_last_save'),
			'rdb_last_bgsave_s'   => $num('rdb_last_bgsave_time_sec'),
			'aof_current_size'    => $num('aof_current_size'),
			'aof_base_size'       => $num('aof_base_size'),
		],
		'replication' => [
			'connected_slaves'   => $num('connected_slaves'),
			'master_repl_offset' => $num('master_repl_offset'),
			'repl_backlog_bytes' => $num('repl_backlog_size'),
			'sync_full'          => $num('sync_full'),
			'sync_partial_ok'    => $num('sync_partial_ok'),
		],
		'cpu_network' => [
			'used_cpu_sys'       => $num('used_cpu_sys'),
			'used_cpu_user'      => $num('used_cpu_user'),
			'total_net_in'       => $num('total_net_input_bytes'),
			'total_net_out'      => $num('total_net_output_bytes'),
			'total_keys'         => $num('_total_keys'),
		],
	];

	if ($section === 'all') {
		$merged = [];

		foreach ($sections as $pairs) {
			foreach ($pairs as $k => $v) {
				$merged[$k] = $v;
			}
		}
		$selected = $merged;
	} elseif (isset($sections[$section])) {
		$selected = $sections[$section];
	} else {
		cacti_log('ERROR: ss_redis - Unknown section: ' . $section, false, 'POLLER');

		return 'U';
	}

	$parts = [];

	foreach ($selected as $k => $v) {
		$parts[] = $k . ':' . $v;
	}

	return implode(' ', $parts);
}
