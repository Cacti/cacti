<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Behaviour of the apcupsd script server data collection script, which reads
 * the apcupsd plugin tables, so each test runs against an in-memory copy of them.
 */

global $called_by_script_server;
$called_by_script_server = true;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/scripts/ss_upsd.php';

/**
 * Run $body with the default database session pointing at an in-memory copy
 * of the apcupsd plugin tables, restoring the prior session afterwards.
 *
 * Host 1 is a Back-UPS on line power, host 2 a UPS on battery with an
 * environmental probe, host 3 a UPS that reported nothing yet, and hosts 4
 * and 5 NUT UPSes, which never report time on battery, on line power and on
 * battery.
 *
 * @param callable $body The test body
 */
function upsd_script_database(callable $body): void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$session = "$database_hostname:$database_port:$database_default";
	$prior   = $database_sessions[$session] ?? null;
	$conn    = new FakeMySQLPDO();

	$conn->exec('CREATE TABLE apcupsd_ups (id INTEGER PRIMARY KEY, host_id INTEGER)');
	$conn->exec('CREATE TABLE apcupsd_ups_stats (ups_id INTEGER, ups_status TEXT, ups_load_percent REAL,
		ups_nominal_power REAL, ups_ambtemp REAL, ups_humidity REAL, ups_tonbatt INTEGER, ups_battery_charge REAL,
		ups_mbattchg REAL, ups_timeleft REAL, ups_mintimel REAL, ups_battery_voltage REAL, ups_nominal_batt_voltage REAL,
		ups_hitrans REAL, ups_line_voltage REAL, ups_lowtrans REAL, ups_nominal_voltage REAL, ups_max_line_voltage REAL,
		ups_min_line_voltage REAL, ups_output_voltage REAL, ups_line_frequency REAL, ups_internal_temp REAL, ups_cumonbatt INTEGER,
		ups_numxfers INTEGER)');

	$conn->exec('INSERT INTO apcupsd_ups VALUES (11, 1), (12, 2), (13, 3), (14, 4), (15, 5)');
	$conn->exec("INSERT INTO apcupsd_ups_stats VALUES
		(11, 'ONLINE', 20, 900, NULL, NULL, 0, 100, 5, 33.7, 3, 27.3, 24, 139, 122, 88, 120, 124, 118, 121, 60, 31, 9, 1),
		(12, 'ONBATT LOWBATT', 50, 1500, 24.5, 41, 95, 40, 5, 4.2, 3, 23.1, 24, 136, 0, 96, 230, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
		(13, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
		(14, 'ONLINE', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
		(15, 'ONBATT', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL)");

	$database_sessions[$session] = $conn;

	try {
		$body();
	} finally {
		if ($prior === null) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $prior;
		}
	}
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('called_by_script_server');
});

test('a UPS on line power returns its watts, status and thresholds', function () {
	upsd_script_database(function () {
		expect(ss_upsd('upsd_watts', 1))->toBe('load_watts:180 nominal_power:900')
			->and(ss_upsd('upsd_power_status', 1))->toBe('on_battery:0 time_on_batt:0')
			->and(ss_upsd('upsd_bcharge_thold', 1))->toBe('batt_charge:100 min_batt_charge:5')
			->and(ss_upsd('upsd_timeleft_thold', 1))->toBe('timeleft:33.7 min_timeleft:3')
			->and(ss_upsd('upsd_battvolts_thold', 1))->toBe('batt_volts:27.3 nominal_batt_volts:24')
			->and(ss_upsd('upsd_bvoltages_thold', 1))->toBe('high_transfer:139 line_volts:122 low_transfer:88 nominal_volts:120');
	});
});

test('the original functions return the stored values', function ($function, $output) {
	upsd_script_database(function () use ($function, $output) {
		expect(ss_upsd($function, 1))->toBe($output);
	});
})->with([
	'voltages'        => ['upsd_voltages', 'high_transfer:139 line_volts:122 low_transfer:88 max_line_volts:124 min_line_volts:118 output_volts:121'],
	'brief voltages'  => ['upsd_bvoltages', 'high_transfer:139 line_volts:122 low_transfer:88'],
	'time left'       => ['upsd_timeleft', 'timeleft:33.7'],
	'load'            => ['upsd_load', 'loadpct:20'],
	'frequency'       => ['upsd_frequency', 'frequency:60'],
	'temperature'     => ['upsd_temp', 'internal_temp:31'],
	'battery voltage' => ['upsd_battvolts', 'batt_volts:27.3'],
	'battery times'   => ['upsd_batttimes', 'cumonbatt:9 numxfers:1'],
	'battery charge'  => ['upsd_bcharge', 'batt_charge:100'],
]);

test('the original functions return unknown values for a device without a UPS', function ($function, $output) {
	upsd_script_database(function () use ($function, $output) {
		expect(ss_upsd($function, 99))->toBe($output);
	});
})->with([
	'voltages'        => ['upsd_voltages', 'high_transfer:U line_volts:U low_transfer:U max_line_volts:U min_line_volts:U output_volts:U'],
	'brief voltages'  => ['upsd_bvoltages', 'high_transfer:U line_volts:U low_transfer:U'],
	'time left'       => ['upsd_timeleft', 'timeleft:U'],
	'load'            => ['upsd_load', 'loadpct:U'],
	'frequency'       => ['upsd_frequency', 'frequency:U'],
	'temperature'     => ['upsd_temp', 'internal_temp:U'],
	'battery voltage' => ['upsd_battvolts', 'batt_volts:U'],
	'battery times'   => ['upsd_batttimes', 'cumonbatt:U numxfers:U'],
	'battery charge'  => ['upsd_bcharge', 'batt_charge:U'],
]);

test('an unknown function returns U', function () {
	upsd_script_database(function () {
		expect(ss_upsd('upsd_nothing', 1))->toBe('U');
	});
});

test('a UPS without an environmental probe reports its environment as unknown', function () {
	upsd_script_database(function () {
		expect(ss_upsd('upsd_environment', 1))->toBe('ambient_temp:U humidity:U');
	});
});

test('a UPS on battery is flagged and reports its probe', function () {
	upsd_script_database(function () {
		expect(ss_upsd('upsd_power_status', 2))->toBe('on_battery:1 time_on_batt:95')
			->and(ss_upsd('upsd_environment', 2))->toBe('ambient_temp:24.5 humidity:41')
			->and(ss_upsd('upsd_watts', 2))->toBe('load_watts:750 nominal_power:1500');
	});
});

test('a UPS that reported nothing returns unknown values', function () {
	upsd_script_database(function () {
		expect(ss_upsd('upsd_watts', 3))->toBe('load_watts:U nominal_power:U')
			->and(ss_upsd('upsd_power_status', 3))->toBe('on_battery:U time_on_batt:U')
			->and(ss_upsd('upsd_bvoltages_thold', 3))->toBe('high_transfer:U line_volts:U low_transfer:U nominal_volts:U');
	});
});

test('a device without a UPS returns unknown values for every new function', function ($function, $output) {
	upsd_script_database(function () use ($function, $output) {
		expect(ss_upsd($function, 99))->toBe($output);
	});
})->with([
	'watts'           => ['upsd_watts', 'load_watts:U nominal_power:U'],
	'environment'     => ['upsd_environment', 'ambient_temp:U humidity:U'],
	'power status'    => ['upsd_power_status', 'on_battery:U time_on_batt:U'],
	'charge'          => ['upsd_bcharge_thold', 'batt_charge:U min_batt_charge:U'],
	'time left'       => ['upsd_timeleft_thold', 'timeleft:U min_timeleft:U'],
	'battery voltage' => ['upsd_battvolts_thold', 'batt_volts:U nominal_batt_volts:U'],
	'voltages'        => ['upsd_bvoltages_thold', 'high_transfer:U line_volts:U low_transfer:U nominal_volts:U'],
]);

test('load watts needs a positive rating and a non-negative load', function () {
	expect(ss_upsd_load_watts(865, 15))->toBe(129.75)
		->and(ss_upsd_load_watts(0, 15))->toBe('U')
		->and(ss_upsd_load_watts(900, -1))->toBe('U')
		->and(ss_upsd_load_watts(null, 15))->toBe('U');
});

test('only an ONBATT status flag counts as on battery', function () {
	expect(ss_upsd_on_battery('ONLINE'))->toBe(0)
		->and(ss_upsd_on_battery('onbatt'))->toBe(1)
		->and(ss_upsd_on_battery('ONLINE CHARGING'))->toBe(0)
		->and(ss_upsd_on_battery('COMMLOST'))->toBe(0)
		->and(ss_upsd_on_battery(' '))->toBe('U')
		->and(ss_upsd_on_battery(null))->toBe('U');
});

test('a NUT UPS without time on battery reports 0 on line power and U on battery', function () {
	upsd_script_database(function () {
		expect(ss_upsd('upsd_power_status', 4))->toBe('on_battery:0 time_on_batt:0')
			->and(ss_upsd('upsd_power_status', 5))->toBe('on_battery:1 time_on_batt:U');
	});
});

afterEach(function () : void {
	$this->restoreGlobals();
});
