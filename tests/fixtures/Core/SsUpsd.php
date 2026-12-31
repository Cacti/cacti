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

function read_config_option($name) {
	return $name === 'poller_interval' ? 60 : '';
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$id = $params[0];

	if (!isset($GLOBALS['upsd_stats'][$id])) {
		return array();
	}

	$stats = $GLOBALS['upsd_stats'][$id];
	$row   = $stats + array('ups_id' => $id + 10, 'type_id' => 1, 'status' => 3, 'sample_age' => 0, 'error_message' => '', 'snmp_skipped' => '', 'ups_end_rec' => date('Y-m-d H:i:s'));

	/* UPS Monitor 1.x misspells this column */
	$plugin = $GLOBALS['upsd_plugin'] ?? '2.x';

	if ($plugin !== 'unknown') {
		$row[$plugin === '1.x' ? 'ups_dispsw' : 'ups_dipsw'] = '';
	}

	return !empty($GLOBALS['upsd_shared']) ? array($row, array('ups_id' => null)) : array($row);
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

// Reuse one host in a persistent script server across changes of state.
foreach (array(
	'limit'     => array('sample_age' => 120),
	'expired'   => array('sample_age' => 121),
	'future'    => array('sample_age' => -1),
	'unknown'   => array('sample_age' => null),
	'failed'    => array('status' => 1, 'error_message' => 'timeout'),
	'pending'   => array('status' => 0),
	'missing'   => array('ups_id' => null),
	'battery'   => array('status' => 1, 'ups_load_percent' => 0),
	'conflict'  => array(),
	'recovered' => array('ups_load_percent' => 87)
) as $case => $changes) {
	$GLOBALS['upsd_shared'] = $case === 'conflict';
	$GLOBALS['upsd_stats'][6] = $changes + $GLOBALS['upsd_stats'][1];
	$results['load'][$case] = ss_upsd('upsd_load', 6);
}

// UPS Monitor 1.x: no update time for an SNMP UPS (type 2), and an error that stays after a good reading.
$recent = date('Y-m-d H:i:s', time() - 60);
$old    = date('Y-m-d H:i:s', time() - 600);
$all    = 'AMBTEMP,APCMODEL,BATTDATE,BATTSTAT,BATTV,BCHARGE,DLOWBATT,FIRMWARE,HITRANS,ITEMP,LINEFREQ,LINEV,LOADPCT,LOTRANS,MANDATE,MAXLINEV,MINLINEV,MODEL,NOMBATTV,NOMINV,NOMOUTV,NOMPOWER,OUTPUTV,SELFTEST,SENSE,SERIALNO,STATUS,LASTSTEST,STESTI,TIMELEFT,TONBATT,UPSNA';

foreach (array(
	'snmp healthy'      => array('type_id' => 2, 'sample_age' => 86400, 'ups_end_rec' => $recent),
	'snmp old error'    => array('type_id' => 2, 'sample_age' => 86400, 'ups_end_rec' => $recent, 'error_message' => 'timeout'),
	'snmp failed'       => array('type_id' => 2, 'sample_age' => 86400, 'ups_end_rec' => $recent, 'status' => 1),
	'snmp stopped'      => array('type_id' => 2, 'sample_age' => 86400, 'ups_end_rec' => $old),
	'network recovered' => array('ups_end_rec' => $old, 'error_message' => 'timeout'),
	'network battery'   => array('ups_end_rec' => $old, 'error_message' => 'timeout', 'status' => 1, 'ups_status' => 'ONBATT'),
	'network failed'    => array('error_message' => 'timeout', 'status' => 1),
	'network slave'     => array('error_message' => 'timeout', 'status' => 1, 'ups_status' => 'ONLINE SLAVE'),
	'network lost'      => array('sample_age' => 121, 'ups_end_rec' => $recent, 'error_message' => 'timeout', 'status' => 1, 'ups_status' => 'ONBATT'),
	'network old list'  => array('snmp_skipped' => $all),
	'snmp timeout'      => array('type_id' => 2, 'snmp_skipped' => $all),
	'snmp cut list'     => array('type_id' => 2, 'snmp_skipped' => substr(str_replace('LOADPCT,', '', $all) . ',LOADPCT', 0, 255)),
	'snmp some skipped' => array('type_id' => 2, 'snmp_skipped' => 'AMBTEMP,NOMOUTV,NOMPOWER,SELFTEST,STATUS'),
	'snmp first miss'   => array('type_id' => 2, 'snmp_skipped' => '?LINEV,?LOADPCT')
) as $case => $changes) {
	foreach (array('1.x', '2.x', 'unknown') as $plugin) {
		$GLOBALS['upsd_plugin']   = $plugin;
		$GLOBALS['upsd_stats'][6] = $changes + $GLOBALS['upsd_stats'][1];
		$results['plugin'][$case][$plugin] = ss_upsd('upsd_load', 6);
	}
}

// One lost SNMP answer: only the values that use it are unknown.
foreach (explode(',', $all) as $name) {
	$GLOBALS['upsd_stats'][6] = array('type_id' => 2, 'snmp_skipped' => $name, 'ups_ambtemp' => 21, 'ups_tonbatt' => 7, 'ups_status' => 'ONBATT') + $GLOBALS['upsd_stats'][1];

	foreach ($functions as $function) {
		$results['skipped'][$name][$function] = ss_upsd($function, 6);
	}
}

print json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
