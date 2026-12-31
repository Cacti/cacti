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
 * Behaviour of the apcupsd script server script. It reads the apcupsd plugin
 * tables, so a fixture runs it against stub tables in its own process: host 1
 * is a Back-UPS on line power without an environmental probe, host 2 a UPS on
 * battery with a probe, host 3 a UPS that reported nothing and host 99 a
 * device without a UPS.
 */

function ss_upsd_fixture() {
	static $results = null;

	if ($results === null) {
		$fixture = dirname(__DIR__, 2) . '/fixtures/Core/SsUpsd.php';
		exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);
		expect($status)->toBe(0);

		$results = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
	}

	return $results;
}

test('the new functions return the stored values for a UPS on line power', function () {
	expect(array_slice(ss_upsd_fixture()['host1'], 0, 7))->toBe(array(
		'upsd_watts'           => 'load_watts:180 nominal_power:900',
		'upsd_environment'     => 'ambient_temp:U humidity:U',
		'upsd_power_status'    => 'on_battery:0 time_on_batt:0',
		'upsd_bcharge_thold'   => 'batt_charge:100 min_batt_charge:5',
		'upsd_timeleft_thold'  => 'timeleft:33.7 min_timeleft:3',
		'upsd_battvolts_thold' => 'batt_volts:27.3 nominal_batt_volts:24',
		'upsd_bvoltages_thold' => 'high_transfer:139 line_volts:122 low_transfer:88 nominal_volts:120',
	));
});

test('the original functions keep their output', function () {
	expect(array_slice(ss_upsd_fixture()['host1'], 7))->toBe(array(
		'upsd_voltages'  => 'high_transfer:139 line_volts:122 low_transfer:88 max_line_volts:124 min_line_volts:118 output_volts:121',
		'upsd_bvoltages' => 'high_transfer:139 line_volts:122 low_transfer:88',
		'upsd_timeleft'  => 'timeleft:33.7',
		'upsd_load'      => 'loadpct:20',
		'upsd_frequency' => 'frequency:60',
		'upsd_temp'      => 'internal_temp:31',
		'upsd_battvolts' => 'batt_volts:27.3',
		'upsd_batttimes' => 'cumonbatt:9 numxfers:1',
		'upsd_bcharge'   => 'batt_charge:100',
		'upsd_nothing'   => 'U',
	));
});

test('a UPS on battery is flagged and reports its probe', function () {
	$host = ss_upsd_fixture()['host2'];

	expect($host['upsd_power_status'])->toBe('on_battery:1 time_on_batt:95')
		->and($host['upsd_environment'])->toBe('ambient_temp:24.5 humidity:41')
		->and($host['upsd_watts'])->toBe('load_watts:750 nominal_power:1500');
});

test('a UPS that reported nothing and a device without a UPS return unknown values', function ($host) {
	expect(array_slice(ss_upsd_fixture()[$host], 0, 7))->toBe(array(
		'upsd_watts'           => 'load_watts:U nominal_power:U',
		'upsd_environment'     => 'ambient_temp:U humidity:U',
		'upsd_power_status'    => 'on_battery:U time_on_batt:U',
		'upsd_bcharge_thold'   => 'batt_charge:U min_batt_charge:U',
		'upsd_timeleft_thold'  => 'timeleft:U min_timeleft:U',
		'upsd_battvolts_thold' => 'batt_volts:U nominal_batt_volts:U',
		'upsd_bvoltages_thold' => 'high_transfer:U line_volts:U low_transfer:U nominal_volts:U',
	));
})->with(array('no readings' => array('host3'), 'no UPS' => array('host99')));

test('load watts needs a positive rating and a non-negative load', function () {
	expect(ss_upsd_fixture()['load_watts'])->toBe(array(129.75, 'U', 'U', 'U'));
});

test('only an ONBATT status flag counts as on battery', function () {
	expect(ss_upsd_fixture()['on_battery'])->toBe(array(0, 1, 0, 0, 'U', 'U'));
});

test('a NUT UPS without time on battery reports 0 on line power and U on battery', function () {
	expect(ss_upsd_fixture()['nut_power_status'])->toBe(array(
		'on_battery:0 time_on_batt:0',
		'on_battery:1 time_on_batt:U',
	));
});

test('the script server returns only current readings from one UPS', function (string $case, string $value) {
	expect(ss_upsd_fixture()['load'][$case])->toBe('loadpct:' . $value);
})->with(array(
	'one missed poll'            => array('limit', '20'),
	'past two intervals'         => array('expired', 'U'),
	'future sample'              => array('future', 'U'),
	'no sample time'             => array('unknown', 'U'),
	'failed poll'                => array('failed', 'U'),
	'awaiting first poll'        => array('pending', 'U'),
	'no stats row'               => array('missing', 'U'),
	'zero load on battery'       => array('battery', '0'),
	'second owner without stats' => array('conflict', 'U'),
	'fresh value after recovery' => array('recovered', '87'),
));

test('a reading is judged by what the installed UPS Monitor version stores', function (string $case, string $old, string $new) {
	/* a table of an unknown version gets the rules of the newer one */
	expect(ss_upsd_fixture()['plugin'][$case])->toBe(array('1.x' => 'loadpct:' . $old, '2.x' => 'loadpct:' . $new, 'unknown' => 'loadpct:' . $new));
})->with(array(
	'SNMP UPS that answers, update time never written'    => array('snmp healthy', '20', 'U'),
	'SNMP UPS that answers, with an error from before'    => array('snmp old error', '20', 'U'),
	'SNMP UPS that did not answer'                        => array('snmp failed', 'U', 'U'),
	'SNMP UPS that is no longer polled'                   => array('snmp stopped', 'U', 'U'),
	'SNMP UPS that timed out, taken for an answer'        => array('snmp timeout', 'U', 'U'),
	'SNMP UPS that timed out, last listed name cut'       => array('snmp cut list', 'U', 'U'),
	'SNMP UPS that lacks some values'                     => array('snmp some skipped', '20', '20'),
	'SNMP UPS that did not give the load once'            => array('snmp first miss', 'U', 'U'),
	'network UPS that answers, with an error from before' => array('network recovered', '20', '20'),
	'network UPS on battery, with an error from before'   => array('network battery', '20', 'U'),
	'network UPS that failed after a reading on mains'    => array('network failed', 'U', 'U'),
	'network UPS that failed after a reading as slave'    => array('network slave', 'U', 'U'),
	'network UPS lost on battery for two intervals'       => array('network lost', 'U', 'U'),
	'network UPS that was an SNMP UPS before'             => array('network old list', '20', '20'),
));

test('an SNMP value that the UPS did not give is unknown and the others stay', function () {
	$unknown = array();

	foreach (ss_upsd_fixture()['skipped'] as $name => $results) {
		preg_match_all('/(\w+):U/', implode(' ', $results), $found);

		$fields = array_values(array_unique($found[1]));
		sort($fields);
		$unknown[$name] = implode(',', array_diff($fields, array('humidity')));
	}

	expect(array_filter($unknown))->toBe(array(
		'AMBTEMP'  => 'ambient_temp',
		'BATTV'    => 'batt_volts',
		'BCHARGE'  => 'batt_charge',
		'HITRANS'  => 'high_transfer',
		'ITEMP'    => 'internal_temp',
		'LINEFREQ' => 'frequency',
		'LINEV'    => 'line_volts',
		'LOADPCT'  => 'load_watts,loadpct',
		'LOTRANS'  => 'low_transfer',
		'MAXLINEV' => 'max_line_volts',
		'MINLINEV' => 'min_line_volts',
		'NOMBATTV' => 'nominal_batt_volts',
		'NOMINV'   => 'nominal_volts',
		'NOMPOWER' => 'load_watts,nominal_power',
		'OUTPUTV'  => 'output_volts',
		'STATUS'   => 'on_battery',
		'TIMELEFT' => 'timeleft',
		'TONBATT'  => 'time_on_batt',
	));
});
