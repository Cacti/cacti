<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

/*
 * Runs the MikroTik script server data query scripts against in-memory copies
 * of the mikrotik plugin tables.  The database helpers answer from
 * $GLOBALS['mikrotik'], keyed by table and Cacti host id.
 */

function check($condition, $message) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

$GLOBALS['mikrotik'] = array(
	'tables' => true,
	'plugin_mikrotik_wireless_aps' => array(
		array('host_id' => 1, 'index' => 1, 'apSSID' => 'office', 'apBSSID' => 'F4:1E:57:F3:7D:57', 'apBand' => '5ghz-ax', 'apClientCount' => 6, 'apAuthClientCount' => 5, 'apNoiseFloor' => -107, 'apOverallTxCCQ' => 53, 'apTxRate' => 0, 'apRxRate' => 0, 'apFreq' => 5180, 'present' => 1),
		array('host_id' => 1, 'index' => 2, 'apSSID' => 'guest', 'apBSSID' => 'F4:1E:57:F3:7D:58', 'apBand' => '2ghz-n', 'apClientCount' => 2, 'apAuthClientCount' => 2, 'apNoiseFloor' => null, 'apOverallTxCCQ' => 0, 'apTxRate' => 0, 'apRxRate' => 0, 'apFreq' => 2412, 'present' => 0),
	),
	'plugin_mikrotik_storage' => array(
		array('host_id' => 1, 'index' => 65536, 'description' => 'main memory', 'allocationUnits' => 1024, 'size' => 1048576, 'used' => 394708, 'present' => 1),
		array('host_id' => 1, 'index' => 131072, 'description' => 'system disk', 'allocationUnits' => 1024, 'size' => 131072, 'used' => null, 'present' => 1),
		array('host_id' => 1, 'index' => 196608, 'description' => 'usb disk', 'allocationUnits' => 1024, 'size' => 4096, 'used' => 10, 'present' => 0),
		// the plugin stores 0 allocation units until the device reports them
		array('host_id' => 4, 'index' => 65536, 'description' => 'main memory', 'allocationUnits' => 0, 'size' => 1048576, 'used' => 10, 'present' => 1),
	),
	'plugin_mikrotik_health_sensors' => array(
		array('host_id' => 1, 'name' => 'psu1-voltage', 'unit' => 'V', 'value' => 23.9, 'present' => 1),
		array('host_id' => 1, 'name' => 'cpu-temperature', 'unit' => 'C', 'value' => 48, 'present' => 1),
		array('host_id' => 1, 'name' => 'temperature', 'unit' => 'C', 'value' => 37, 'present' => 0),
	),
	'plugin_mikrotik_wireless_registrations' => array(
		array('host_id' => 1, 'index' => 'AA:BB:CC:DD:EE:FF', 'Strength' => -47, 'SignalToNoise' => null, 'TxBytes' => 5000, 'present' => 1),
		array('host_id' => 1, 'index' => '11:22:33:44:55:66', 'Strength' => -63, 'SignalToNoise' => 30, 'TxBytes' => 10, 'present' => 1),
		array('host_id' => 2, 'index' => 'DE:AD:BE:EF:00:01', 'Strength' => -80, 'SignalToNoise' => 20, 'TxBytes' => 0, 'present' => 0),
	),
);

function mikrotik_table($sql) {
	preg_match('/FROM (plugin_mikrotik_\w+)/', $sql, $match);

	return $match[1];
}

/** The rows of a host, and for a value lookup the present row of one index (or sensor name). */
function mikrotik_rows($sql, $params) {
	$table = mikrotik_table($sql);
	$key   = $table == 'plugin_mikrotik_health_sensors' ? 'name' : 'index';
	$rows  = array();

	foreach ($GLOBALS['mikrotik'][$table] as $row) {
		if ($row['host_id'] != $params[0]) {
			continue;
		}

		if (isset($params[1]) && ((string) $row[$key] !== (string) $params[1] || $row['present'] != 1)) {
			continue;
		}

		$rows[] = $row;
	}

	usort($rows, function ($a, $b) use ($key) {
		return strnatcmp((string) $a[$key], (string) $b[$key]);
	});

	return $rows;
}

function db_table_exists($table, $log = true, $db_conn = false) {
	return $GLOBALS['mikrotik']['tables'];
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	preg_match('/SELECT (.*?)\s+FROM/s', $sql, $select);
	$result = array();

	foreach (mikrotik_rows($sql, $params) as $row) {
		$out = array();

		foreach (array_map('trim', explode(',', $select[1])) as $column) {
			if (preg_match('/^`?(\w+)`? AS (\w+)$/', $column, $m)) {
				$out[$m[2]] = $row[$m[1]];
			} else {
				$out[$column] = $row[$column];
			}
		}

		$result[] = $out;
	}

	return $result;
}

function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	preg_match('/SELECT `?(\w+)`?/', $sql, $column);
	$rows = mikrotik_rows($sql, $params);

	return count($rows) ? $rows[0][$column[1]] : false;
}

function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	preg_match('/SELECT `(\w+)` AS value, allocationUnits/', $sql, $column);
	$rows = mikrotik_rows($sql, $params);

	return count($rows) ? array('value' => $rows[0][$column[1]], 'allocationUnits' => $rows[0]['allocationUnits']) : array();
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

/** Capture what a command prints. */
function output($callable) {
	ob_start();
	$callable();

	return ob_get_clean();
}

$called_by_script_server = true;

$root = dirname(__DIR__, 3);

foreach (array('wireless_aps', 'storage', 'health_sensors', 'wireless_reg') as $name) {
	require $root . '/scripts/ss_mikrotik_' . $name . '.php';
}

// wireless access points
check(output(function () { ss_mikrotik_wireless_aps(1, 'index'); }) === "1\n2\n", 'access points are indexed by interface index');
check(ss_mikrotik_wireless_aps(1, 'num_indexes') === '2' && ss_mikrotik_wireless_aps(3, 'num_indexes') === '0', 'access points are counted per device');
check(output(function () { ss_mikrotik_wireless_aps(1, 'query', 'apSSID'); }) === "1!office\n2!guest\n", 'access point SSIDs are queried');
check(output(function () { ss_mikrotik_wireless_aps(1, 'query', 'apClientCount'); }) === '', 'an output field is not queried');
check(ss_mikrotik_wireless_aps(1, 'get', 'apClientCount', '1') === '6' && ss_mikrotik_wireless_aps(1, 'get', 'apNoiseFloor', '1') === '-107', 'access point values are returned');
check(ss_mikrotik_wireless_aps(1, 'get', 'apClientCount', '2') === 'U', 'an access point that is not present is unknown');
check(ss_mikrotik_wireless_aps(1, 'get', 'apSSID', '1') === 'U', 'an input field has no value');
check(ss_mikrotik_wireless_aps(1, 'bogus') === '', 'an unknown command returns nothing');

// storage
check(output(function () { ss_mikrotik_storage(1, 'index'); }) === "65536\n131072\n196608\n", 'storage is indexed by storage index');
check(ss_mikrotik_storage(1, 'num_indexes') === '3', 'storage entries are counted');
check(strpos(output(function () { ss_mikrotik_storage(1, 'query', 'storageDescription'); }), "131072!system disk\n") !== false, 'storage descriptions are queried');
check(output(function () { ss_mikrotik_storage(1, 'query', 'storageSize'); }) === '', 'an output field is not queried');
check(ss_mikrotik_storage(1, 'get', 'storageSize', '65536') === '1073741824' && ss_mikrotik_storage(1, 'get', 'storageUsed', '65536') === '404180992', 'storage is reported in bytes');
check(ss_mikrotik_storage(1, 'get', 'storageUsed', '131072') === 'U' && ss_mikrotik_storage(1, 'get', 'storageUsed', '196608') === 'U', 'missing or absent storage is unknown');
check(ss_mikrotik_storage(1, 'get', 'description', '65536') === 'U', 'an input field has no value');
check(ss_mikrotik_storage(4, 'get', 'storageSize', '65536') === 'U', 'storage without allocation units is unknown');
check(ss_mikrotik_storage(1, 'bogus') === '', 'an unknown command returns nothing');

// health sensors
check(output(function () { ss_mikrotik_health_sensors(1, 'index'); }) === "cpu-temperature\npsu1-voltage\ntemperature\n", 'sensors are indexed by name');
check(ss_mikrotik_health_sensors(1, 'num_indexes') === '3', 'sensors are counted');
check(strpos(output(function () { ss_mikrotik_health_sensors(1, 'query', 'sensorUnit'); }), "psu1-voltage!V\n") !== false, 'sensor units are queried');
check(output(function () { ss_mikrotik_health_sensors(1, 'query', 'sensorValue'); }) === '', 'an output field is not queried');
check(ss_mikrotik_health_sensors(1, 'get', 'sensorValue', 'cpu-temperature') === '48', 'a sensor value is returned');
check(ss_mikrotik_health_sensors(1, 'get', 'sensorValue', 'temperature') === 'U' && ss_mikrotik_health_sensors(1, 'get', 'sensorUnit', 'cpu-temperature') === 'U', 'an absent sensor or other field is unknown');
check(ss_mikrotik_health_sensors(1, 'bogus') === '', 'an unknown command returns nothing');

// wireless registrations: U for a field a present registration does not report, zero once it is gone
check(ss_mikrotik_wireless_reg(1, 'get', 'Strength', 'AA:BB:CC:DD:EE:FF') === '-47', 'a reported signal strength is returned');
check(ss_mikrotik_wireless_reg(1, 'get', 'SignalToNoise', 'AA:BB:CC:DD:EE:FF') === 'U', 'an unreported field is unknown');
check(ss_mikrotik_wireless_reg(1, 'get', 'SignalToNoise', '11:22:33:44:55:66') === '30', 'a reported signal to noise is returned');
check(ss_mikrotik_wireless_reg(2, 'get', 'Strength', 'DE:AD:BE:EF:00:01') === '0', 'a disconnected registration keeps the zero');

// without the plugin tables
$GLOBALS['mikrotik']['tables'] = false;

foreach (array('wireless_aps', 'storage', 'health_sensors') as $name) {
	$function = 'ss_mikrotik_' . $name;

	check($function(1, 'num_indexes') === '0' && $function(1, 'get', 'value', '1') === 'U' && $function(1, 'index') === '', "$name answers without the plugin tables");
}

print json_encode(array('passed' => 'mikrotik-data-query-scripts')) . "\n";
