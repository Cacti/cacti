<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Exercises the real boost_poller_on_demand() and boost_poller_bottom() after
 * Boost is turned off with samples still buffered, and prints a JSON verdict.
 *
 *   php BoostDisableDrainProbe.php
 */

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

// boost_poller_bottom() includes lib/poller.php, so point it at an empty stand-in
$config = ['poller_id' => 1, 'connection' => 'online', 'library_path' => __DIR__ . '/BoostDisableDrain', 'base_path' => $root, 'cacti_server_os' => 'unix'];
$state  = [];

function boost_drain_reset(array $settings, int $rows, array $execute = [], bool $queued = false, array $busy = []) {
	$GLOBALS['state'] = ['settings' => $settings, 'rows' => $rows, 'row_checks' => 0, 'execute' => $execute, 'sql' => [], 'launched' => [], 'queued' => $queued, 'logs' => [], 'busy' => $busy, 'events' => []];
}
function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true, $db_conn = false) {
	$GLOBALS['state']['events'][] = (str_contains($sql, 'RELEASE_LOCK') ? 'release:' : 'lock:') . $params[0];

	return str_contains($sql, 'GET_LOCK') && in_array($params[0], $GLOBALS['state']['busy'], true) ? 0 : 1;
}
function boost_failure_table_exists_uncached() {
	return true;
}
function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
	return str_contains($sql, 'poller_output_boost_failures') && $GLOBALS['state']['queued'] ? 1 : false;
}
function read_config_option($name, $force = false) {
	return $GLOBALS['state']['settings'][$name] ?? '';
}
function set_config_option($name, $value) {
	$GLOBALS['state']['settings'][$name] = $value;
}
function boost_get_total_rows($stop_after = 0) {
	$GLOBALS['state']['row_checks']++;
	$GLOBALS['state']['events'][] = 'rows';

	return $GLOBALS['state']['rows'];
}
function db_qstr($value) {
	return "'" . addslashes((string) $value) . "'";
}
function db_fetch_row($sql, $log = true, $db_conn = false) {
	return ['Value' => 1048576];
}
function db_execute($sql, $log = true, $db_conn = false) {
	$GLOBALS['state']['sql'][]    = $sql;
	$GLOBALS['state']['events'][] = 'insert';

	return array_key_exists(0, $GLOBALS['state']['execute']) ? array_shift($GLOBALS['state']['execute']) : true;
}
function db_affected_rows($db_conn = false) {
	return PHP_INT_MAX;
}
function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['state']['logs'][] = $message;
}
function boost_debug($message) {
}
function boost_update_snmp_statistics() {
}
function cacti_escapeshellarg($value) {
	return "'" . $value . "'";
}
function exec_background($command, $args, $redirect = '') {
	$GLOBALS['state']['launched'][] = $args;
}

cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', '');

foreach (['boost_poller_on_demand', 'boost_acquire_disabled_drain_lock', 'boost_release_disabled_drain_lock', 'boost_acquire_archive_lifecycle_lock', 'boost_release_archive_lifecycle_lock', 'boost_failure_queue_pending', 'boost_flush_output_batch', 'boost_poller_bottom'] as $function) {
	cacti_fixture_source_function($root . '/lib/boost.php', $function, '');
}

$samples = [
	['local_data_id' => 1388, 'rrd_name' => 'proc', 'time' => '2026-12-13 23:25:00', 'output' => '150'],
	['local_data_id' => 1394, 'rrd_name' => '', 'time' => '2026-12-13 23:25:00', 'output' => "in:1 out:2"],
];

$verdict = [];

// Boost was just turned off and its buffer still holds samples: keep buffering.
boost_drain_reset(['boost_rrd_update_enable' => '', 'boost_rrd_update_system_enable' => 'on'], 1453);
$results = $samples;
$verdict['buffered'] = ['direct' => boost_poller_on_demand($results), 'sql' => $GLOBALS['state']['sql'], 'events' => $GLOBALS['state']['events']];

// The buffer is empty: write directly again.
boost_drain_reset(['boost_rrd_update_enable' => '', 'boost_rrd_update_system_enable' => 'on'], 0);
$verdict['drained'] = ['direct' => boost_poller_on_demand($results), 'sql' => $GLOBALS['state']['sql'], 'events' => $GLOBALS['state']['events']];

// Boost holds the drain lock while it decides on the flag: keep the samples for the next pass.
boost_drain_reset(['boost_rrd_update_enable' => '', 'boost_rrd_update_system_enable' => 'on'], 1453, [], false, ['boost.disabled.drain']);
$results = $samples;
$verdict['lock_busy'] = ['direct' => boost_poller_on_demand($results), 'acknowledged' => count($results), 'events' => $GLOBALS['state']['events']];

// Boost has been off for a while: no buffer lookup at all.
boost_drain_reset(['boost_rrd_update_enable' => '', 'boost_rrd_update_system_enable' => ''], 1453);
$verdict['off'] = ['direct' => boost_poller_on_demand($results), 'row_checks' => $GLOBALS['state']['row_checks']];

// A Boost run is rotating or draining an archive while the live table looks empty: keep buffering.
boost_drain_reset(['boost_rrd_update_enable' => '', 'boost_rrd_update_system_enable' => 'on'], 0, [], false, ['boost.archive.lifecycle']);
$results = $samples;
$verdict['rotating'] = ['direct' => boost_poller_on_demand($results), 'events' => $GLOBALS['state']['events']];

// Only queued retries remain, even ones not yet due: keep buffering.
boost_drain_reset(['boost_rrd_update_enable' => '', 'boost_rrd_update_system_enable' => 'on'], 0, [], true);
$results = $samples;
$verdict['queued'] = ['direct' => boost_poller_on_demand($results), 'staged' => count($GLOBALS['state']['sql'])];

// Buffering failed: neither write directly nor acknowledge, so poller_output keeps the samples.
boost_drain_reset(['boost_rrd_update_enable' => '', 'boost_rrd_update_system_enable' => 'on'], 1453, [false]);
$results = $samples;
$verdict['stage_failed'] = ['direct' => boost_poller_on_demand($results), 'acknowledged' => count($results), 'logs' => count($GLOBALS['state']['logs'])];

// The poller keeps launching Boost until it has drained the buffer.
foreach (['disabled_draining' => '', 'disabled_idle' => ''] as $case => $enabled) {
	boost_drain_reset(['boost_rrd_update_enable' => $enabled, 'boost_rrd_update_system_enable' => ($case == 'disabled_draining' ? 'on' : ''), 'path_php_binary' => '/usr/bin/php'], 0);
	boost_poller_bottom();
	$verdict['bottom'][$case] = count($GLOBALS['state']['launched']);
}

print json_encode($verdict);
