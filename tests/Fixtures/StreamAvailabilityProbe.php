<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\StreamAvailability;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$root = realpath(dirname(__DIR__, 2));

require $root . '/include/global_constants.php';
require $root . '/lib/Repository/DeviceRepository.php';

/*
 * Stream Availability combines a polled Device's own check with its Stream
 * data.  The checked-in host_stream_availability() and update_host_status()
 * run against a host row held here, and the upgrade step that adds the
 * columns runs against a recorder, so no database is needed.
 */

function __(string $text, mixed ...$args) : string {
	return $args ? sprintf($text, ...$args) : $text;
}

function read_config_option(string $name) : mixed {
	return ['ping_failure_count' => 2, 'ping_recovery_count' => 2, 'poller_interval' => 60][$name] ?? '';
}

function db_fetch_row_prepared(string $sql, array $params = []) : mixed {
	return $GLOBALS['fixture_host'];
}

// ping_and_reindex_check() reads the reindex cache, empty here
function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function debug_level(mixed $host_id, mixed $level) : mixed {
	return $level;
}

// Writes the UPDATE back to the held row, with FROM_UNIXTIME() dates read back as DATETIME strings
function db_execute_prepared(string $sql, array $params = []) : bool {
	preg_match_all('/(\w+) = (FROM_UNIXTIME\()?\?/', $sql, $columns, PREG_SET_ORDER);

	foreach ($columns as $index => $column) {
		$value = $params[$index];

		if (!empty($column[2])) {
			$value = empty($value) ? '' : date('Y-m-d H:i:s', (int) $value);
		}

		$GLOBALS['fixture_host'][$column[1]] = $value;
	}

	return true;
}

function cacti_log(string $message, mixed ...$args) : void {
	$GLOBALS['fixture_log'][] = $message;
}

function db_install_add_column(string $table, array $column) : void {
	$GLOBALS['fixture_columns'][] = $table . '.' . $column['name'] . ' after ' . $column['after'];
}

class Net_Ping {
	public $host;
	public $port;
	public $ping_status   = '1.00';
	public $ping_response = 'ICMP Ping Success';
	public $snmp_status   = '2.00';
	public $snmp_response = 'Device responded to SNMP';

	public function ping(mixed ...$args) : bool {
		return $GLOBALS['fixture_ping'];
	}
}

function fixture_device(array $values) : void {
	$GLOBALS['fixture_host'] = $values + [
		'id'                  => 5, 'hostname' => 'leaf5', 'ping_port' => 0, 'ping_method' => 1, 'ping_retries' => 1, 'ping_timeout' => 400,
		'availability_method' => AVAIL_SNMP, 'stream_availability' => STREAM_AVAIL_NONE, 'stream_state' => STREAM_STATE_UNKNOWN,
		'stream_state_time'   => time(), 'snmp_community' => 'public', 'snmp_version' => 2, 'status' => HOST_UP, 'status_event_count' => 0,
		'status_fail_date'    => '', 'status_rec_date' => '', 'status_last_error' => '', 'min_time' => 9.99999,
		'max_time'            => 0, 'cur_time' => 0, 'avg_time' => 0, 'total_polls' => 0, 'failed_polls' => 0, 'availability' => 100,
	];
	$GLOBALS['fixture_log'] = [];
}

function fixture_poll(int $status, string $state = '') : array {
	if ($state !== '') {
		$GLOBALS['fixture_host']['stream_state'] = constant($state);
	}

	$ping = new Net_Ping();

	$GLOBALS['fixture_returned'][] = update_host_status($status, 5, $ping, (int) $GLOBALS['fixture_host']['availability_method'], false);

	$host = $GLOBALS['fixture_host'];

	return [(int) $host['status'], (int) $host['status_event_count'], (int) $host['failed_polls'], $host['status_last_error']];
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'host_stream_availability', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'update_host_status', __NAMESPACE__);
\cacti_fixture_source_function($root . '/cmd.php', 'ping_and_reindex_check', __NAMESPACE__);

$result = ['cases' => [], 'flows' => []];

// The request coverage runner starts the probe without the cases of the test
foreach (json_decode($argv[1] ?? '[]', true) as $name => $case) {
	[$status, $error, $stream_up] = host_stream_availability(constant($case[0]), $case[1], 1000, 120);

	$result['cases'][$name] = [$status == HOST_UP ? 'up' : 'down', $error != '', $stream_up];
}

// And: down after the Ping Failure Count while the Stream data is silent, recovering and up once it arrives
fixture_device(['stream_availability' => STREAM_AVAIL_AND, 'stream_state' => STREAM_STATE_SILENT]);
$GLOBALS['fixture_returned']     = [];
$result['flows']['and']          = [fixture_poll(HOST_UP), fixture_poll(HOST_UP), fixture_poll(HOST_UP, 'STREAM_STATE_RECEIVING'), fixture_poll(HOST_UP)];
$result['flows']['and_log']      = $GLOBALS['fixture_log'];
$result['flows']['and_returned'] = $GLOBALS['fixture_returned'];

// Or: a failed own check stays up while the Stream data arrives, without a response time of its own, and fails once it is silent
fixture_device(['availability_method' => AVAIL_PING, 'stream_availability' => STREAM_AVAIL_OR, 'stream_state' => STREAM_STATE_RECEIVING]);
$result['flows']['or']       = [fixture_poll(HOST_DOWN)];
$result['flows']['or_times'] = [(float) $GLOBALS['fixture_host']['min_time'], (float) $GLOBALS['fixture_host']['cur_time'], (int) $GLOBALS['fixture_host']['total_polls']];
$result['flows']['or'][]     = fixture_poll(HOST_DOWN, 'STREAM_STATE_SILENT');

// Or: a Stream-only Up does not halve the first measured response time in the average
fixture_device(['availability_method' => AVAIL_PING, 'stream_availability' => STREAM_AVAIL_OR, 'stream_state' => STREAM_STATE_RECEIVING]);
fixture_poll(HOST_DOWN);
fixture_poll(HOST_UP);
$result['flows']['or_avg'] = [(float) $GLOBALS['fixture_host']['avg_time'], (int) $GLOBALS['fixture_host']['total_polls']];

// A Stream state the plugin stopped refreshing, as when it is disabled, changes nothing
fixture_device(['stream_availability' => STREAM_AVAIL_AND, 'stream_state' => STREAM_STATE_SILENT, 'stream_state_time' => time() - 600]);
$result['flows']['stale'] = [fixture_poll(HOST_UP), fixture_poll(HOST_UP)];

// cmd.php logs the status the Device's own check and its Stream data combine to
$item                            = ['host_id' => 5, 'hostname' => 'leaf5'];
$GLOBALS['print_data_to_stdout'] = false;

$result['flows']['cmd_log'] = [];

foreach ([[true, ['stream_availability' => STREAM_AVAIL_AND, 'stream_state' => STREAM_STATE_SILENT]], [false, ['availability_method' => AVAIL_PING, 'stream_availability' => STREAM_AVAIL_OR, 'stream_state' => STREAM_STATE_RECEIVING]]] as [$answers, $device]) {
	fixture_device($device);
	$GLOBALS['fixture_ping'] = $answers;
	ping_and_reindex_check($item, false, 10);
	$result['flows']['cmd_log'] = array_merge($result['flows']['cmd_log'], array_values(preg_grep('/STATUS: Device/', $GLOBALS['fixture_log'])));
}

// so does its loop for Devices that only have their up/down status checked
$result['flows']['validation_log'] = [];

foreach ([[true, ['stream_availability' => STREAM_AVAIL_AND, 'stream_state' => STREAM_STATE_SILENT]], [false, ['availability_method' => AVAIL_PING, 'stream_availability' => STREAM_AVAIL_OR, 'stream_state' => STREAM_STATE_RECEIVING]]] as [$answers, $device]) {
	fixture_device($device);
	$GLOBALS['fixture_ping'] = $answers;
	\cacti_fixture_source_block($root . '/cmd.php', __NAMESPACE__, '/^(\tforeach \(\$hosts as \$host\) \{\n.*?\n\t\})\n\}\n\n\/\/ record the process as having completed/ms', ['hosts' => [$GLOBALS['fixture_host']], 'print_data_to_stdout' => false]);
	$result['flows']['validation_log'] = array_merge($result['flows']['validation_log'], array_values(preg_grep('/STATUS: Device/', $GLOBALS['fixture_log'])));
}

// A Device deleted since it was polled keeps the result of its own check
$GLOBALS['fixture_host']    = false;
$missing_ping               = new Net_Ping();
$result['flows']['missing'] = update_host_status(HOST_UP, 9, $missing_ping, AVAIL_SNMP, false);

// A Stream Device's status comes from its Stream data alone
fixture_device(['availability_method' => AVAIL_STREAM, 'stream_availability' => STREAM_AVAIL_AND, 'stream_state' => STREAM_STATE_SILENT]);
$result['flows']['stream_device'] = [fixture_poll(HOST_UP)];

// the upgrade adds the three columns after availability_method
$upgrade                    = is_file($root . '/install/upgrades/1_3_0.php') ? '1_3_0.php' : '1_2_32.php';
$GLOBALS['fixture_columns'] = [];
\cacti_fixture_source_block($root . '/install/upgrades/' . $upgrade, __NAMESPACE__, '/^\t(?:\/\/|\/\*) how a Device\'s Stream data[^\n]*\n(\tdb_install_add_column\(\'host\'[^\n]*stream_availability[^\n]*\n\tdb_install_add_column\(\'host\'[^\n]*stream_state\'[^\n]*\n\tdb_install_add_column\(\'host\'[^\n]*stream_state_time[^\n]*)$/m');
$result['columns'] = $GLOBALS['fixture_columns'];

print json_encode($result, JSON_THROW_ON_ERROR);

namespace Cacti\Repository;

// update_host_status() loads the Device through DeviceRepository::find(),
// whose unqualified db_* calls resolve in this namespace first.
function db_fetch_row_prepared(string $sql, array $params = []) : mixed {
	return \Cacti\Test\StreamAvailability\db_fetch_row_prepared($sql, $params);
}

function cacti_sizeof(mixed $value) : int {
	return \Cacti\Test\StreamAvailability\cacti_sizeof($value);
}
