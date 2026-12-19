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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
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

	print call_user_func_array('ss_mariadb_mysql', $_SERVER['argv']);
}

/**
 * Script Server entry point for MariaDB and MySQL operational metrics.
 *
 * @param string $host     Hostname or IP address (or 'localhost' for socket).
 * @param string $port     TCP port (default 3306).
 * @param string $user     Database monitoring username.
 * @param string $password Database monitoring password.
 * @param string $section  Metric section to emit (connections, threadpool, queries,
 *                         innodb_bp, innodb_io, innodb_locks, tmp_tables,
 *                         replication, galera, traffic, or all).
 * @param string $socket   Optional Unix socket path when $host is localhost.
 *
 * @return string Space-separated key:value pairs, or 'U' on error.
 */
function ss_mariadb_mysql(
	string $host = '',
	string $port = '3306',
	string $user = '',
	string $password = '',
	string $section = 'all',
	string $socket = ''
): string {
	$host = trim($host);

	if ($host === '' || preg_match('/[\/?#@\\\\\s;]/', $host)) {
		cacti_log('ERROR: ss_mariadb_mysql - Invalid or missing host parameter', false, 'POLLER');

		return 'U';
	}

	$portNum = (int) $port;

	if ($portNum < 1 || $portNum > 65535) {
		$portNum = 3306;
	}

	$section = trim($section);

	if ($section === '') {
		$section = 'all';
	}

	if ($user === '') {
		cacti_log('ERROR: ss_mariadb_mysql - Missing database username for ' . $host, false, 'POLLER');

		return 'U';
	}

	$pdo = ss_mariadb_mysql_connect($host, $portNum, $user, $password, $socket);

	if ($pdo === null) {
		return 'U';
	}

	return ss_mariadb_mysql_collect($pdo, $host, $section);
}

/**
 * Collect and format metrics from an active PDO handle.
 *
 * @param PDO    $pdo     Active database connection.
 * @param string $host    Host label for logging.
 * @param string $section Metric section to emit.
 *
 * @return string Space-separated key:value pairs, or 'U' on query error.
 */
function ss_mariadb_mysql_collect(PDO $pdo, string $host, string $section): string {
	try {
		$status  = ss_mariadb_mysql_fetch_kv($pdo, 'SHOW GLOBAL STATUS');
		$vars    = ss_mariadb_mysql_fetch_kv($pdo, 'SHOW GLOBAL VARIABLES');
		$replica = ss_mariadb_mysql_fetch_replica($pdo);
		$innodb  = ss_mariadb_mysql_fetch_innodb_metrics($pdo);
	} catch (Throwable $e) {
		cacti_log('ERROR: ss_mariadb_mysql - Query failed for ' . $host . ': ' . $e->getMessage(), false, 'POLLER');

		return 'U';
	}

	return ss_mariadb_mysql_format($status, $vars, $replica, $innodb, $section);
}

/**
 * Open a read-only PDO connection to MariaDB/MySQL.
 *
 * @param string $host     Validated hostname or IP.
 * @param int    $port     TCP port.
 * @param string $user     Username.
 * @param string $password Password.
 * @param string $socket   Optional Unix socket path.
 *
 * @return PDO|null Connected PDO handle or null on failure.
 */
function ss_mariadb_mysql_connect(string $host, int $port, string $user, string $password, string $socket = ''): ?PDO {
	if (!class_exists('PDO')) {
		cacti_log('ERROR: ss_mariadb_mysql - PDO extension is not available', false, 'POLLER');

		return null;
	}

	if ($socket !== '' && ($host === 'localhost' || $host === '127.0.0.1')) {
		if (preg_match('/[;\s\x00]/', $socket)) {
			cacti_log('ERROR: ss_mariadb_mysql - Invalid socket parameter for ' . $host, false, 'POLLER');

			return null;
		}
		$dsn = 'mysql:unix_socket=' . $socket . ';charset=utf8mb4';
	} else {
		$dsn = 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4';
	}

	try {
		return new PDO($dsn, $user, $password, [
			PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
			PDO::ATTR_TIMEOUT            => 5,
		]);
	} catch (Throwable $e) {
		cacti_log('ERROR: ss_mariadb_mysql - Connection failed for ' . $host . ':' . $port, false, 'POLLER');

		return null;
	}
}

/**
 * Fetch key/value pairs from SHOW GLOBAL STATUS or SHOW GLOBAL VARIABLES.
 *
 * @param PDO    $pdo   Active connection.
 * @param string $query SQL statement returning (Variable_name, Value).
 *
 * @return array<string, string>
 */
function ss_mariadb_mysql_fetch_kv(PDO $pdo, string $query): array {
	$stmt = $pdo->query($query);

	if ($stmt === false) {
		return [];
	}

	$out = [];

	foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
		if (isset($row[0], $row[1])) {
			$out[(string) $row[0]] = (string) $row[1];
		}
	}

	return $out;
}

/**
 * Fetch replica status using SHOW REPLICA STATUS (with SHOW SLAVE STATUS fallback).
 *
 * @param PDO $pdo Active connection.
 *
 * @return array<string, string>
 */
function ss_mariadb_mysql_fetch_replica(PDO $pdo): array {
	foreach (['SHOW REPLICA STATUS', 'SHOW SLAVE STATUS'] as $sql) {
		try {
			$stmt = $pdo->query($sql);

			if ($stmt !== false) {
				$row = $stmt->fetch(PDO::FETCH_ASSOC);

				if (is_array($row)) {
					$out = [];

					foreach ($row as $k => $v) {
						$out[(string) $k] = $v === null ? '' : (string) $v;
					}

					return $out;
				}

				return [];
			}
		} catch (Throwable $e) {
			// Try legacy SHOW SLAVE STATUS or ignore if insufficient privilege.
		}
	}

	return [];
}

/**
 * Fetch selected InnoDB internal metrics from information_schema.INNODB_METRICS.
 *
 * @param PDO $pdo Active connection.
 *
 * @return array<string, int|float>
 */
function ss_mariadb_mysql_fetch_innodb_metrics(PDO $pdo): array {
	$sql = "SELECT NAME, COUNT FROM information_schema.INNODB_METRICS WHERE NAME IN (
		'log_lsn_current',
		'log_lsn_last_checkpoint',
		'log_lsn_checkpoint_age',
		'innodb_checkpoint_max_age',
		'log_max_modified_age_async',
		'lock_deadlocks'
	) AND STATUS = 'enabled'";

	try {
		$stmt = $pdo->query($sql);

		if ($stmt === false) {
			return [];
		}

		$out = [];

		foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
			if (isset($row[0], $row[1]) && is_numeric($row[1])) {
				$out[(string) $row[0]] = (float) $row[1];
			}
		}

		return $out;
	} catch (Throwable $e) {
		return [];
	}
}

/**
 * Format collected MariaDB/MySQL status, variables, replica, and InnoDB metrics into Cacti output.
 *
 * @param array<string, string>    $status  SHOW GLOBAL STATUS map.
 * @param array<string, string>    $vars    SHOW GLOBAL VARIABLES map.
 * @param array<string, string>    $replica SHOW REPLICA/SLAVE STATUS row.
 * @param array<string, int|float> $innodb  information_schema.INNODB_METRICS map.
 * @param string                   $section Requested section name.
 *
 * @return string Space-separated key:value pairs, or 'U' for unknown sections.
 */
function ss_mariadb_mysql_format(
	array $status,
	array $vars,
	array $replica,
	array $innodb,
	string $section = 'all'
): string {
	$num = static function (array $map, string $key, string $default = '0'): string {
		return isset($map[$key]) && is_numeric($map[$key]) ? (string) $map[$key] : $default;
	};

	$checkpointAge = '0';

	if (isset($innodb['log_lsn_checkpoint_age'])) {
		$checkpointAge = (string) max(0, (int) $innodb['log_lsn_checkpoint_age']);
	} elseif (isset($innodb['log_lsn_current'], $innodb['log_lsn_last_checkpoint'])) {
		$checkpointAge = (string) max(0, (int) ($innodb['log_lsn_current'] - $innodb['log_lsn_last_checkpoint']));
	}

	$checkpointMax = '0';

	if (isset($innodb['innodb_checkpoint_max_age'])) {
		$checkpointMax = (string) max(0, (int) $innodb['innodb_checkpoint_max_age']);
	} elseif (isset($innodb['log_max_modified_age_async'])) {
		$checkpointMax = (string) max(0, (int) $innodb['log_max_modified_age_async']);
	}

	$ioRunning = '0';
	$ioVal     = $replica['Replica_IO_Running'] ?? ($replica['Slave_IO_Running'] ?? '');

	if (strcasecmp($ioVal, 'Yes') === 0) {
		$ioRunning = '1';
	}

	$sqlRunning = '0';
	$sqlVal     = $replica['Replica_SQL_Running'] ?? ($replica['Slave_SQL_Running'] ?? '');

	if (strcasecmp($sqlVal, 'Yes') === 0) {
		$sqlRunning = '1';
	}

	$secBehind = $replica['Seconds_Behind_Source'] ?? ($replica['Seconds_Behind_Master'] ?? '0');

	if (!is_numeric($secBehind)) {
		$secBehind = '0';
	}

	$deadlocks = $num($status, 'Innodb_deadlocks', $num($innodb, 'lock_deadlocks'));

	$sections = [
		'connections' => [
			'threads_connected' => $num($status, 'Threads_connected'),
			'threads_running'   => $num($status, 'Threads_running'),
			'max_used_conn'     => $num($status, 'Max_used_connections'),
			'max_connections'   => $num($vars, 'max_connections'),
			'aborted_connects'  => $num($status, 'Aborted_connects'),
			'aborted_clients'   => $num($status, 'Aborted_clients'),
			'conn_err_max'      => $num($status, 'Connection_errors_max_connections'),
		],
		'threadpool' => [
			'tp_threads' => $num($status, 'Threadpool_threads'),
			'tp_active'  => $num($status, 'Threadpool_active_threads'),
			'tp_idle'    => $num($status, 'Threadpool_idle_threads'),
			'tp_waiting' => $num($status, 'Threadpool_waiting_threads'),
		],
		'queries' => [
			'queries'           => $num($status, 'Queries'),
			'questions'         => $num($status, 'Questions'),
			'slow_queries'      => $num($status, 'Slow_queries'),
			'select_full_join'  => $num($status, 'Select_full_join'),
			'select_scan'       => $num($status, 'Select_scan'),
			'sort_merge_passes' => $num($status, 'Sort_merge_passes'),
			'com_select'        => $num($status, 'Com_select'),
			'com_insert'        => $num($status, 'Com_insert'),
			'com_update'        => $num($status, 'Com_update'),
			'com_delete'        => $num($status, 'Com_delete'),
			'com_replace'       => $num($status, 'Com_replace'),
			'com_commit'        => $num($status, 'Com_commit'),
			'com_rollback'      => $num($status, 'Com_rollback'),
		],
		'innodb_bp' => [
			'bp_pages_data'     => $num($status, 'Innodb_buffer_pool_pages_data'),
			'bp_pages_dirty'    => $num($status, 'Innodb_buffer_pool_pages_dirty'),
			'bp_pages_misc'     => $num($status, 'Innodb_buffer_pool_pages_misc'),
			'bp_pages_free'     => $num($status, 'Innodb_buffer_pool_pages_free'),
			'bp_pages_total'    => $num($status, 'Innodb_buffer_pool_pages_total'),
			'bp_read_requests'  => $num($status, 'Innodb_buffer_pool_read_requests'),
			'bp_reads'          => $num($status, 'Innodb_buffer_pool_reads'),
			'bp_wait_free'      => $num($status, 'Innodb_buffer_pool_wait_free'),
		],
		'innodb_io' => [
			'os_log_written'     => $num($status, 'Innodb_os_log_written'),
			'log_waits'          => $num($status, 'Innodb_log_waits'),
			'log_pend_fsyncs'    => $num($status, 'Innodb_os_log_pending_fsyncs'),
			'log_pend_writes'    => $num($status, 'Innodb_os_log_pending_writes'),
			'dblwr_writes'       => $num($status, 'Innodb_dblwr_writes'),
			'pages_read'         => $num($status, 'Innodb_pages_read'),
			'pages_written'      => $num($status, 'Innodb_pages_written'),
			'checkpoint_age'     => $checkpointAge,
			'checkpoint_max_age' => $checkpointMax,
		],
		'innodb_locks' => [
			'row_lock_cur_waits' => $num($status, 'Innodb_row_lock_current_waits'),
			'row_lock_waits'     => $num($status, 'Innodb_row_lock_waits'),
			'row_lock_time'      => $num($status, 'Innodb_row_lock_time'),
			'deadlocks'          => $deadlocks,
			'handler_read_key'   => $num($status, 'Handler_read_key'),
			'handler_read_next'  => $num($status, 'Handler_read_next'),
			'handler_rnd_next'   => $num($status, 'Handler_read_rnd_next'),
			'handler_read_rnd'   => $num($status, 'Handler_read_rnd'),
		],
		'tmp_tables' => [
			'tmp_tables'       => $num($status, 'Created_tmp_tables'),
			'tmp_disk_tables'  => $num($status, 'Created_tmp_disk_tables'),
			'tmp_files'        => $num($status, 'Created_tmp_files'),
			'open_tables'      => $num($status, 'Open_tables'),
			'table_open_cache' => $num($vars, 'table_open_cache'),
			'opened_tables'    => $num($status, 'Opened_tables'),
			'open_files'       => $num($status, 'Open_files'),
			'open_files_limit' => $num($vars, 'open_files_limit'),
		],
		'replication' => [
			'binlog_bytes_wr'     => $num($status, 'Binlog_bytes_written'),
			'binlog_cache_use'    => $num($status, 'Binlog_cache_use'),
			'binlog_cache_disk'   => $num($status, 'Binlog_cache_disk_use'),
			'seconds_behind'      => (string) $secBehind,
			'replica_io_running'  => $ioRunning,
			'replica_sql_running' => $sqlRunning,
			'relay_log_space'     => $num($replica, 'Relay_Log_Space'),
		],
		'galera' => [
			'wsrep_cluster_sz'   => $num($status, 'wsrep_cluster_size'),
			'wsrep_send_queue'   => $num($status, 'wsrep_local_send_queue'),
			'wsrep_recv_queue'   => $num($status, 'wsrep_local_recv_queue'),
			'wsrep_fc_paused'    => $num($status, 'wsrep_flow_control_paused'),
			'wsrep_cert_fail'    => $num($status, 'wsrep_local_cert_failures'),
		],
		'traffic' => [
			'bytes_received' => $num($status, 'Bytes_received'),
			'bytes_sent'     => $num($status, 'Bytes_sent'),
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
		cacti_log('ERROR: ss_mariadb_mysql - Unknown section: ' . $section, false, 'POLLER');

		return 'U';
	}

	$parts = [];

	foreach ($selected as $k => $v) {
		$parts[] = $k . ':' . $v;
	}

	return implode(' ', $parts);
}
