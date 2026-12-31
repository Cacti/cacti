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

$reporting               = error_reporting();
$called_by_script_server = true;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/scripts/ss_upsd.php';
error_reporting($reporting);
unset($called_by_script_server, $reporting);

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
	global $database_sessions, $database_hostname, $database_port, $database_default, $config;

	$session                                = "$database_hostname:$database_port:$database_default";
	$present                                = array_key_exists($session, $database_sessions ?? []);
	$prior                                  = $database_sessions[$session] ?? null;
	$conn                                   = new FakeMySQLPDO();

	$conn->exec('CREATE TABLE apcupsd_ups (id INTEGER PRIMARY KEY, host_id INTEGER, type_id INTEGER DEFAULT 1,
		enabled TEXT DEFAULT "on", status INTEGER DEFAULT 3, error_message TEXT DEFAULT "", snmp_skipped TEXT DEFAULT "",
		last_updated DATETIME DEFAULT CURRENT_TIMESTAMP)');
	$conn->exec('CREATE TABLE apcupsd_ups_stats (ups_id INTEGER, ups_status TEXT, ups_load_percent REAL,
		ups_nominal_power REAL, ups_ambtemp REAL, ups_humidity REAL, ups_tonbatt INTEGER, ups_battery_charge REAL,
		ups_mbattchg REAL, ups_timeleft REAL, ups_mintimel REAL, ups_battery_voltage REAL, ups_nominal_batt_voltage REAL,
		ups_hitrans REAL, ups_line_voltage REAL, ups_lowtrans REAL, ups_nominal_voltage REAL, ups_max_line_voltage REAL,
		ups_min_line_voltage REAL, ups_output_voltage REAL, ups_line_frequency REAL, ups_internal_temp REAL, ups_cumonbatt INTEGER,
		ups_numxfers INTEGER, ups_dipsw TEXT DEFAULT "", ups_end_rec DATETIME)');

	$conn->exec('INSERT INTO apcupsd_ups (id, host_id) VALUES (11, 1), (12, 2), (13, 3), (14, 4), (15, 5)');
	$conn->exec("INSERT INTO apcupsd_ups_stats (ups_id, ups_status, ups_load_percent, ups_nominal_power, ups_ambtemp, ups_humidity,
		ups_tonbatt, ups_battery_charge, ups_mbattchg, ups_timeleft, ups_mintimel, ups_battery_voltage, ups_nominal_batt_voltage,
		ups_hitrans, ups_line_voltage, ups_lowtrans, ups_nominal_voltage, ups_max_line_voltage, ups_min_line_voltage,
		ups_output_voltage, ups_line_frequency, ups_internal_temp, ups_cumonbatt, ups_numxfers) VALUES
		(11, 'ONLINE', 20, 900, NULL, NULL, 0, 100, 5, 33.7, 3, 27.3, 24, 139, 122, 88, 120, 124, 118, 121, 60, 31, 9, 1),
		(12, 'ONBATT LOWBATT', 50, 1500, 24.5, 41, 95, 40, 5, 4.2, 3, 23.1, 24, 136, 0, 96, 230, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
		(13, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
		(14, 'ONLINE', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
		(15, 'ONBATT', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL)");

	$database_sessions[$session]            = $conn;
	$hadOptions                             = array_key_exists(OPTIONS_CLI, $config);
	$options                                = $config[OPTIONS_CLI] ?? null;
	$config[OPTIONS_CLI]['poller_interval'] = 300;

	try {
		$body($conn);
	} finally {
		if ($hadOptions) {
			$config[OPTIONS_CLI] = $options;
		} else {
			unset($config[OPTIONS_CLI]);
		}

		if (!$present) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $prior;
		}
	}
}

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

it('reports unavailable and ambiguous samples as unknown', function (string $change) {
	upsd_script_database(function (PDO $db) use ($change) {
		$db->exec($change);

		expect(ss_upsd('upsd_load', 1))->toBe('loadpct:U')
			->and(ss_upsd('upsd_power_status', 1))->toBe('on_battery:U time_on_batt:U');
	});
})->with([
	'disabled'             => "UPDATE apcupsd_ups SET enabled = '' WHERE id = 11",
	'failed attempt'       => "UPDATE apcupsd_ups SET error_message = 'timeout', status = 1 WHERE id = 11",
	'no sample after edit' => 'UPDATE apcupsd_ups SET status = 0 WHERE id = 11',
	'expired success'      => "UPDATE apcupsd_ups SET last_updated = '2000-01-01' WHERE id = 11",
	'future clock'         => "UPDATE apcupsd_ups SET last_updated = '2099-01-01' WHERE id = 11",
	'two enabled links'    => 'UPDATE apcupsd_ups SET host_id = 1 WHERE id = 12',
	'removed link'         => 'UPDATE apcupsd_ups SET host_id = 0 WHERE id = 11',
]);

it('follows only the enabled link across relinks and preserves battery power and numeric zero', function () {
	upsd_script_database(function (PDO $db) {
		$db->exec("UPDATE apcupsd_ups SET enabled = '' WHERE id = 11");
		$db->exec('UPDATE apcupsd_ups SET host_id = 1, status = 1 WHERE id = 12');
		$db->exec('UPDATE apcupsd_ups_stats SET ups_load_percent = 0 WHERE ups_id = 12');

		expect(ss_upsd('upsd_load', 1))->toBe('loadpct:0')
			->and(ss_upsd('upsd_power_status', 1))->toBe('on_battery:1 time_on_batt:95')
			->and(ss_upsd('upsd_load', 2))->toBe('loadpct:U');
	});
});

it('limits freshness to two configured polling intervals', function () {
	upsd_script_database(function (PDO $db) {
		$db->exec("UPDATE apcupsd_ups SET last_updated = datetime('now', '-180 seconds') WHERE id = 11");
		expect(ss_upsd('upsd_load', 1))->toBe('loadpct:20');

		$GLOBALS['config'][OPTIONS_CLI]['poller_interval'] = 60;
		expect(ss_upsd('upsd_load', 1))->toBe('loadpct:U');
	});
});

it('judges a reading by what the installed UPS Monitor version stores', function (string $change, int $age, string $status, string $old, string $new) {
	upsd_script_database(function (PDO $db) use ($change, $age, $status, $old, $new) {
		$db->exec("UPDATE apcupsd_ups SET $change WHERE id = 11");
		$db->prepare('UPDATE apcupsd_ups_stats SET ups_status = ?, ups_end_rec = ? WHERE ups_id = 11')->execute([$status, date('Y-m-d H:i:s', time() - $age)]);

		expect(ss_upsd('upsd_load', 1))->toBe('loadpct:' . $new);

		// UPS Monitor 1.x misspells this column
		$db->exec('ALTER TABLE apcupsd_ups_stats RENAME COLUMN ups_dipsw TO ups_dispsw');

		expect(ss_upsd('upsd_load', 1))->toBe('loadpct:' . $old);

		// a table of an unknown version gets the rules of the newer one
		$db->exec('ALTER TABLE apcupsd_ups_stats RENAME COLUMN ups_dispsw TO ups_other');

		expect(ss_upsd('upsd_load', 1))->toBe('loadpct:' . $new);
	});
})->with(function () {
	$all = 'AMBTEMP,APCMODEL,BATTDATE,BATTSTAT,BATTV,BCHARGE,DLOWBATT,FIRMWARE,HITRANS,ITEMP,LINEFREQ,LINEV,LOADPCT,LOTRANS,MANDATE,MAXLINEV,MINLINEV,MODEL,NOMBATTV,NOMINV,NOMOUTV,NOMPOWER,OUTPUTV,SELFTEST,SENSE,SERIALNO,STATUS,LASTSTEST,STESTI,TIMELEFT,TONBATT,UPSNA';

	return [
		'SNMP UPS that answers, update time never written'     => ["type_id = 2, last_updated = '2000-01-01'", 60, 'ONLINE', '20', 'U'],
		'SNMP UPS that answers, with an error from before'     => ["type_id = 2, last_updated = '2000-01-01', error_message = 'timeout'", 60, 'ONLINE', '20', 'U'],
		'SNMP UPS that did not answer'                         => ["type_id = 2, last_updated = '2000-01-01', status = 1", 60, 'ONLINE', 'U', 'U'],
		'SNMP UPS that is no longer polled'                    => ["type_id = 2, last_updated = '2000-01-01'", 700, 'ONLINE', 'U', 'U'],
		'SNMP UPS that timed out, taken for an answer'         => ["type_id = 2, snmp_skipped = '$all'", 60, 'ONLINE', 'U', 'U'],
		'SNMP UPS that timed out, last listed name cut'        => ["type_id = 2, snmp_skipped = '" . substr(str_replace('LOADPCT,', '', $all) . ',LOADPCT', 0, 255) . "'", 60, 'ONLINE', 'U', 'U'],
		'SNMP UPS that lacks some values'                      => ["type_id = 2, snmp_skipped = 'AMBTEMP,NOMOUTV,NOMPOWER,SELFTEST,STATUS'", 60, 'ONLINE', '20', '20'],
		'SNMP UPS that did not give the load once'             => ["type_id = 2, snmp_skipped = '?LINEV,?LOADPCT'", 60, 'ONLINE', 'U', 'U'],
		'network UPS that answers, with an error from before'  => ["error_message = 'timeout'", 700, 'ONLINE', '20', '20'],
		'network UPS on battery, with an error from before'    => ["error_message = 'timeout', status = 1", 700, 'ONBATT', '20', 'U'],
		'network UPS that failed after a reading on mains'     => ["error_message = 'timeout', status = 1", 60, 'ONLINE', 'U', 'U'],
		'network UPS that failed after a reading as slave'     => ["error_message = 'timeout', status = 1", 60, 'ONLINE SLAVE', 'U', 'U'],
		'network UPS lost on battery for two intervals'        => ["error_message = 'timeout', status = 1, last_updated = '2000-01-01'", 60, 'ONBATT', 'U', 'U'],
		'network UPS that was an SNMP UPS before'              => ["snmp_skipped = '$all'", 60, 'ONLINE', '20', '20'],
	];
});

it('returns unknown for an SNMP value that the UPS did not give and keeps the others', function (string $name, string $fields) {
	upsd_script_database(function (PDO $db) use ($name, $fields) {
		$db->exec("UPDATE apcupsd_ups_stats SET ups_ambtemp = 21, ups_humidity = 40, ups_tonbatt = 7, ups_status = 'ONBATT' WHERE ups_id = 11");
		$db->exec("UPDATE apcupsd_ups SET type_id = 2, snmp_skipped = '$name' WHERE id = 11");

		$output = '';

		foreach (['watts', 'environment', 'power_status', 'bcharge_thold', 'timeleft_thold', 'battvolts_thold', 'bvoltages_thold', 'voltages', 'load', 'frequency', 'temp', 'batttimes'] as $function) {
			$output .= ' ' . ss_upsd('upsd_' . $function, 1);
		}

		preg_match_all('/(\w+):U/', $output, $found);

		expect(implode(',', array_unique($found[1])))->toBe($fields);
	});
})->with([
	['AMBTEMP', 'ambient_temp'],
	['BATTV', 'batt_volts'],
	['BCHARGE', 'batt_charge'],
	['HITRANS', 'high_transfer'],
	['ITEMP', 'internal_temp'],
	['LINEFREQ', 'frequency'],
	['LINEV', 'line_volts'],
	['LOADPCT', 'load_watts,loadpct'],
	['LOTRANS', 'low_transfer'],
	['MAXLINEV', 'max_line_volts'],
	['MINLINEV', 'min_line_volts'],
	['NOMBATTV', 'nominal_batt_volts'],
	['NOMINV', 'nominal_volts'],
	['NOMPOWER', 'load_watts,nominal_power'],
	['OUTPUTV', 'output_volts'],
	['STATUS', 'on_battery'],
	['TIMELEFT', 'timeleft'],
	['TONBATT', 'time_on_batt'],
	['MODEL', ''],
]);
