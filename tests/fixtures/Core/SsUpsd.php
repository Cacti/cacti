<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

/*
 * Runs scripts/ss_upsd.php against stub apcupsd tables and prints each call's
 * output as JSON. The stats are keyed by Cacti host id; a host without an
 * entry has no UPS.
 */

$columns = array(
	'ups_status', 'ups_load_percent', 'ups_nominal_power', 'ups_ambtemp', 'ups_humidity', 'ups_tonbatt',
	'ups_battery_charge', 'ups_mbattchg', 'ups_timeleft', 'ups_mintimel', 'ups_battery_voltage',
	'ups_nominal_batt_voltage', 'ups_hitrans', 'ups_line_voltage', 'ups_lowtrans', 'ups_nominal_voltage',
	'ups_max_line_voltage', 'ups_min_line_voltage', 'ups_output_voltage', 'ups_line_frequency',
	'ups_internal_temp', 'ups_cumonbatt', 'ups_numxfers'
);

$GLOBALS['upsd_stats'] = array(
	// a Back-UPS on line power, without an environmental probe
	1 => array_merge(array_fill_keys($columns, null), array(
		'ups_status' => 'ONLINE', 'ups_load_percent' => 20, 'ups_nominal_power' => 900, 'ups_tonbatt' => 0,
		'ups_battery_charge' => 100, 'ups_mbattchg' => 5, 'ups_timeleft' => 33.7, 'ups_mintimel' => 3,
		'ups_battery_voltage' => 27.3, 'ups_nominal_batt_voltage' => 24, 'ups_hitrans' => 139,
		'ups_line_voltage' => 122, 'ups_lowtrans' => 88, 'ups_nominal_voltage' => 120,
		'ups_max_line_voltage' => 124, 'ups_min_line_voltage' => 118, 'ups_output_voltage' => 121,
		'ups_line_frequency' => 60, 'ups_internal_temp' => 31, 'ups_cumonbatt' => 9, 'ups_numxfers' => 1,
	)),
	// a UPS on battery with an environmental probe
	2 => array_merge(array_fill_keys($columns, null), array(
		'ups_status' => 'ONBATT LOWBATT', 'ups_load_percent' => 50, 'ups_nominal_power' => 1500,
		'ups_ambtemp' => 24.5, 'ups_humidity' => 41, 'ups_tonbatt' => 95,
	)),
	// a UPS that has reported nothing yet
	3 => array_fill_keys($columns, null),
	// NUT UPSes, which never report time on battery: one on line power, one on battery
	4 => array_merge(array_fill_keys($columns, null), array('ups_status' => 'ONLINE')),
	5 => array_merge(array_fill_keys($columns, null), array('ups_status' => 'ONBATT')),
);

function db_table_exists($table, $log = true, $db_conn = false) {
	return true;
}

function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	return isset($GLOBALS['upsd_stats'][$params[0]]) ? $params[0] + 10 : false;
}

function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	return $GLOBALS['upsd_stats'][$params[0] - 10];
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

$called_by_script_server = true;

require dirname(__DIR__, 3) . '/scripts/ss_upsd.php';

$functions = array(
	'upsd_watts', 'upsd_environment', 'upsd_power_status', 'upsd_bcharge_thold', 'upsd_timeleft_thold',
	'upsd_battvolts_thold', 'upsd_bvoltages_thold', 'upsd_voltages', 'upsd_bvoltages', 'upsd_timeleft',
	'upsd_load', 'upsd_frequency', 'upsd_temp', 'upsd_battvolts', 'upsd_batttimes', 'upsd_bcharge', 'upsd_nothing'
);

$results = array();

foreach (array(1, 2, 3, 99) as $host_id) {
	foreach ($functions as $function) {
		$results['host' . $host_id][$function] = ss_upsd($function, $host_id);
	}
}

$results['load_watts'] = array(
	ss_upsd_load_watts(865, 15), ss_upsd_load_watts(0, 15), ss_upsd_load_watts(900, -1), ss_upsd_load_watts(null, 15)
);

$results['on_battery'] = array(
	ss_upsd_on_battery('ONLINE'), ss_upsd_on_battery('onbatt'), ss_upsd_on_battery('ONLINE CHARGING'),
	ss_upsd_on_battery('COMMLOST'), ss_upsd_on_battery(' '), ss_upsd_on_battery(null)
);

$results['nut_power_status'] = array(ss_upsd('upsd_power_status', 4), ss_upsd('upsd_power_status', 5));

print json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
