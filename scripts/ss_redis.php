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
 *
 * @return string Space-separated key:value pairs, or 'U' on error.
 */
function ss_redis(
	string $host = '',
	string $port = '6379',
	string $password = '',
	string $section = 'all',
	string $socket = '',
	string $tls = '0'
): string {
	$host = trim($host);

	if ($host === '' || preg_match('/[\/?#@\\\\\s;]/', $host)) {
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

	$useTls = in_array(strtolower(trim($tls)), ['1', 'true', 'yes', 'on'], true);

	$stream = ss_redis_connect($host, $portNum, $socket, $useTls);

	if ($stream === null) {
		return 'U';
	}

	try {
		return ss_redis_collect($stream, $host, $password, $section);
	} finally {
		fclose($stream);
	}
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
		$scheme = $useTls ? 'tls' : 'tcp';
		$target = $scheme . '://' . $host . ':' . $port;
	}

	$errno  = 0;
	$errstr = '';
	$stream = @stream_socket_client($target, $errno, $errstr, 5.0);

	if (!is_resource($stream)) {
		cacti_log('ERROR: ss_redis - Connection failed for ' . $host . ':' . $port, false, 'POLLER');

		return null;
	}

	stream_set_timeout($stream, 5);

	return $stream;
}

/**
 * Authenticate (if needed), run INFO ALL, and format the requested section.
 *
 * @param resource $stream   Connected stream resource.
 * @param string   $host     Host label for logging.
 * @param string   $password Optional password.
 * @param string   $section  Metric section.
 *
 * @return string Formatted metric output or 'U' on error.
 */
function ss_redis_collect($stream, string $host, string $password, string $section): string {
	if ($password !== '') {
		ss_redis_write_command($stream, ['AUTH', $password]);
		$authReply = ss_redis_read_reply($stream);

		if ($authReply === null || str_starts_with($authReply, '-')) {
			cacti_log('ERROR: ss_redis - Authentication failed for ' . $host, false, 'POLLER');

			return 'U';
		}
	}

	ss_redis_write_command($stream, ['INFO', 'ALL']);
	$infoRaw = ss_redis_read_reply($stream);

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
 * @param resource $stream Stream handle.
 *
 * @return string|null Reply string (or '-ERR ...' on error), or null on EOF/timeout.
 */
function ss_redis_read_reply($stream): ?string {
	$line = fgets($stream);

	if ($line === false || $line === '') {
		return null;
	}

	$prefix  = $line[0];
	$payload = rtrim(substr($line, 1), "\r\n");

	if ($prefix === '+' || $prefix === '-' || $prefix === ':') {
		return $prefix === '-' ? '-' . $payload : $payload;
	}

	if ($prefix !== '$') {
		return null;
	}

	$len = (int) $payload;

	if ($len < 0) {
		return '';
	}

	$buf = '';

	while (strlen($buf) < $len + 2) {
		$remaining = max(1, ($len + 2) - strlen($buf));
		$chunk     = fread($stream, $remaining);

		if ($chunk === false || $chunk === '') {
			return null;
		}

		$buf .= $chunk;
	}

	return substr($buf, 0, $len);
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

		return is_numeric($val) ? (string) $val : 'U';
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
