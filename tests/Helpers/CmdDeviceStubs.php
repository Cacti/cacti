<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Stand-ins for the database, ping, SNMP and Script Server boundaries of
 * cmd.php's collect_device_data() and ping_and_reindex_check(), shared by the
 * cmd.php log masking unit test and its request-coverage fixture.  Load the
 * cmd.php functions into this namespace with cacti_fixture_source_function().
 *
 * $GLOBALS['cmd_device_reply']   is the Script Server reply.
 * $GLOBALS['cmd_device_reindex'] holds the poller_reindex rows.
 * $GLOBALS['cmd_device_inputs']  holds the input fields of the script data input methods.
 * $GLOBALS['cmd_device_input_reads'] counts the reads of those fields.
 * $GLOBALS['cmd_device_server_items'] records the item of each Script Server call.
 * $GLOBALS['cmd_device_verbosity'] is the log verbosity, DEBUG when it is not set.
 * $GLOBALS['cmd_device_clock']   is added to the time, in seconds.
 * $GLOBALS['cmd_device_executed'] records the statements that were executed.
 */

namespace CactiCmdDeviceFixture;

$GLOBALS['cmd_device_reply']   = '42';
$GLOBALS['cmd_device_reindex'] = [];
$GLOBALS['cmd_device_inputs'] ??= [];

function read_config_option($name, $force = false) {
	return ['spine_log_level' => 2, 'log_verbosity' => $GLOBALS['cmd_device_verbosity'] ?? POLLER_VERBOSITY_DEBUG][$name] ?? '';
}

function get_selective_log_level() : mixed {
	return -1;
}

function time() : int {
	return \time() + ($GLOBALS['cmd_device_clock'] ?? 0);
}

function debug_level(int $host_id, int $level) : int {
	return $level;
}

function exec_poll_php(string $command, bool $using_proc_function, array|false $pipes, mixed $proc_fd, float $timeout = 0.0, bool &$worker_healthy = true, array $item = []) : string {
	$worker_healthy = $GLOBALS['cmd_device_worker_healthy'] ?? true;

	$GLOBALS['cmd_device_server_items'][] = $item;

	return $GLOBALS['cmd_device_reply'] . "\n";
}

function script_server_replace(mixed &$process, array|false &$pipes, bool &$using_process, string $environment, int|string $poller_id, string $connection_mode = 'online', float $timeout = 0.0) : bool {
	$GLOBALS['cmd_device_replacements'][] = [$environment, $poller_id, $connection_mode, $timeout];

	return true;
}

function exec_into_array(string $command) : array {
	return ['1', '2', '3'];
}

function db_fetch_row_prepared($sql, $params = []) {
	return ['hostname' => 'host1', 'ping_port' => 0, 'ping_method' => 0, 'ping_retries' => 1, 'ping_timeout' => 400, 'availability_method' => 0];
}

function db_fetch_assoc_prepared($sql, $params = []) {
	if (str_contains($sql, 'FROM data_input AS di')) {
		$GLOBALS['cmd_device_input_reads'] = ($GLOBALS['cmd_device_input_reads'] ?? 0) + 1;

		return $GLOBALS['cmd_device_inputs'];
	}

	return $GLOBALS['cmd_device_reindex'];
}

function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['cmd_device_executed'][] = [$sql, $params];

	return true;
}

function update_host_status(...$arguments) {
}

function update_system_mibs($host_id) {
}

function open_snmp_session($host_id, &$item) {
	return 'session';
}

function cacti_snmp_session_get($session, $oid, $strip_alpha = false) {
	return '42';
}

function cacti_snmp_session_walk($session, $oid) {
	return [['oid' => $oid . '.1', 'value' => '1']];
}

function cacti_snmp_select_uptime(...$arguments) {
	return '42';
}

class Net_Ping {
	public $host = [];

	public $port = 0;

	public function ping($avail_method, $ping_type, $timeout, $retries) {
		return true;
	}
}
