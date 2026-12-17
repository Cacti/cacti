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
 * Behaviour of the MikroTik script server data collection scripts, which are
 * kept identical to the copies in the mikrotik plugin.  They read the plugin
 * tables, so each test runs against an in-memory copy of them.
 */

global $called_by_script_server;
$called_by_script_server = true;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 2) . '/Helpers/MikrotikScriptDatabase.php';

foreach (['cpu', 'disk', 'health', 'health_sensors', 'interfaces', 'mem', 'procs', 'qcount', 'qtrees', 'queues', 'qusers', 'snmpget', 'storage', 'trees', 'uptime', 'users', 'wapcount', 'wireless_aps', 'wireless_reg', 'wrcount'] as $script) {
	require_once dirname(__DIR__, 3) . '/scripts/ss_mikrotik_' . $script . '.php';
}

function mikrotik_script_output(callable $call): string {
	ob_start();
	$call();

	return (string) ob_get_clean();
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('called_by_script_server');
});

test('device scripts return the collected values', function () {
	mikrotik_script_database(function () {
		expect(ss_mikrotik_cpu(1))->toBe('cpu:20 max:30')
			->and(ss_mikrotik_mem(1))->toBe('used:250 size:1000')
			->and(ss_mikrotik_disk(1))->toBe('used:1000 size:2000')
			->and(ss_mikrotik_procs(1))->toBe('120')
			->and(ss_mikrotik_users(1))->toBe('4')
			->and(ss_mikrotik_uptime(1))->toBe('1')
			->and(ss_mikrotik_trees(1))->toBe('2')
			->and(ss_mikrotik_qcount(1))->toBe('1')
			->and(ss_mikrotik_wapcount(1))->toBe('1')
			->and(ss_mikrotik_wrcount(1))->toBe('2');
	});
});

test('device scripts return U when the device has no data', function () {
	mikrotik_script_database(function () {
		expect(ss_mikrotik_cpu(5))->toBe('cpu:U max:U')
			->and(ss_mikrotik_mem(2))->toBe('used:U size:U')
			->and(ss_mikrotik_disk(5))->toBe('used:U size:U')
			->and(ss_mikrotik_procs(5))->toBe('U')
			->and(ss_mikrotik_users(5))->toBe('U')
			->and(ss_mikrotik_uptime(5))->toBe('U');
	});
});

test('health prefers the RouterOS 7 sensor and falls back to the legacy column', function () {
	mikrotik_script_database(function () {
		expect(ss_mikrotik_health(1, 'HlVoltage'))->toBe('23.9')
			->and(ss_mikrotik_health(1, 'HlCpuTemperature'))->toBe('48')
			->and(ss_mikrotik_health(1, 'HlTemperature'))->toBe('40')
			->and(ss_mikrotik_health(1, 'processorTemperature'))->toBe('48')
			->and(ss_mikrotik_health(1, 'HlProcessorTemperature'))->toBe('U')
			->and(ss_mikrotik_health(1, 'HlTwelveVoltage'))->toBe('U')
			->and(ss_mikrotik_health(5, 'HlVoltage'))->toBe('U')
			->and(ss_mikrotik_health(1, 'host_id'))->toBe('U');
	});
});

test('interfaces are indexed by interface index and prefer the present row', function () {
	mikrotik_script_database(function () {
		expect(mikrotik_script_output(fn () => ss_mikrotik_interfaces(1, 'index')))->toBe('7' . PHP_EOL . '3' . PHP_EOL)
			->and(ss_mikrotik_interfaces(1, 'num_indexes'))->toBe('2')
			->and(mikrotik_script_output(fn () => ss_mikrotik_interfaces(1, 'query', 'intName')))->toBe('7!ether2' . PHP_EOL . '3!wan uplink' . PHP_EOL)
			->and(mikrotik_script_output(fn () => ss_mikrotik_interfaces(1, 'query', 'ifAlias')))->toBe('')
			->and(ss_mikrotik_interfaces(1, 'get', 'RxBytes', '3'))->toBe('1500')
			->and(ss_mikrotik_interfaces(1, 'get', 'TxBytes', 'wan_uplink'))->toBe('900')
			->and(ss_mikrotik_interfaces(1, 'get', 'RxBytes', '9'))->toBe('0')
			->and(ss_mikrotik_interfaces(1, 'get', 'RxBytes', '42'))->toBe('U')
			->and(ss_mikrotik_interfaces(1, 'get', 'x`y', '3'))->toBe('U')
			->and(ss_mikrotik_interfaces(1, 'bogus'))->toBe('');
	});
});

test('simple queues are indexed without spaces', function () {
	mikrotik_script_database(function () {
		expect(mikrotik_script_output(fn () => ss_mikrotik_queues(1, 'index')))->toBe('guest_wifi' . PHP_EOL)
			->and(ss_mikrotik_queues(1, 'num_indexes'))->toBe('1')
			->and(mikrotik_script_output(fn () => ss_mikrotik_queues(1, 'query', 'qsInterface')))->toBe('guest_wifi!bridge' . PHP_EOL)
			->and(mikrotik_script_output(fn () => ss_mikrotik_queues(1, 'query', 'qsBogus')))->toBe('')
			->and(ss_mikrotik_queues(1, 'get', 'qsOutOctets', 'guest_wifi'))->toBe('200')
			->and(ss_mikrotik_queues(1, 'get', 'qsInOctets', 'gone'))->toBe('U')
			->and(ss_mikrotik_queues(1, 'get', 'bogus', 'guest_wifi'))->toBe('U');
	});
});

test('queue trees are indexed without spaces and resolve every stored name form', function () {
	mikrotik_script_database(function () {
		expect(mikrotik_script_output(fn () => ss_mikrotik_qtrees(1, 'index')))->toBe('<down>' . PHP_EOL . 'customer_tree' . PHP_EOL)
			->and(ss_mikrotik_qtrees(1, 'num_indexes'))->toBe('2')
			->and(mikrotik_script_output(fn () => ss_mikrotik_qtrees(1, 'query', 'qtFlow')))->toBe('<down>!down' . PHP_EOL . 'customer_tree!up' . PHP_EOL)
			->and(mikrotik_script_output(fn () => ss_mikrotik_qtrees(1, 'query', 'qtBogus')))->toBe('')
			->and(ss_mikrotik_qtrees(1, 'get', 'qtBytes', 'customer_tree'))->toBe('4096')
			->and(ss_mikrotik_qtrees(1, 'get', 'qtPackets', 'down'))->toBe('4')
			->and(ss_mikrotik_qtrees(1, 'get', 'qtBytes', 'gone'))->toBe('U')
			->and(ss_mikrotik_qtrees(1, 'get', 'bogus', 'down'))->toBe('U');
	});
});

test('queue users are indexed by name', function () {
	mikrotik_script_database(function () {
		expect(mikrotik_script_output(fn () => ss_mikrotik_qusers(1, 'index')))->toBe('alice' . PHP_EOL)
			->and(ss_mikrotik_qusers(1, 'num_indexes'))->toBe('1')
			->and(mikrotik_script_output(fn () => ss_mikrotik_qusers(1, 'query', 'ip')))->toBe('alice!10.0.0.9' . PHP_EOL)
			->and(mikrotik_script_output(fn () => ss_mikrotik_qusers(1, 'query', 'password')))->toBe('')
			->and(ss_mikrotik_qusers(1, 'get', 'bytesOut', 'alice'))->toBe('600')
			->and(ss_mikrotik_qusers(1, 'get', 'curBytesIn', 'bob'))->toBe('U')
			->and(ss_mikrotik_qusers(1, 'get', 'bogus', 'alice'))->toBe('U');
	});
});

test('wireless registrations map the data query fields and graph uptime in seconds', function () {
	mikrotik_script_database(function () {
		expect(mikrotik_script_output(fn () => ss_mikrotik_wireless_reg(1, 'index')))->toBe('11:22:33:44:55:66' . PHP_EOL . 'AA:BB:CC:DD:EE:FF' . PHP_EOL)
			->and(ss_mikrotik_wireless_reg(1, 'num_indexes'))->toBe('2')
			->and(mikrotik_script_output(fn () => ss_mikrotik_wireless_reg(1, 'query', 'macAddress')))->toContain('AA:BB:CC:DD:EE:FF!AA:BB:CC:DD:EE:FF')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'TxBytes', 'AA:BB:CC:DD:EE:FF'))->toBe('5000')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'RxStrengthCh1', 'AA:BB:CC:DD:EE:FF'))->toBe('-61')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'Uptime', 'AA:BB:CC:DD:EE:FF'))->toBe('93784')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'Uptime', '11:22:33:44:55:66'))->toBe('120')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'apTxRate', 'AA:BB:CC:DD:EE:FF'))->toBe('U')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'TxBytes', 'gone'))->toBe('U')
			->and(ss_mikrotik_wireless_reg(2, 'get', 'RxStrengthCh1', 'DE:AD:BE:EF:00:01'))->toBe('U')
			->and(ss_mikrotik_wireless_reg_uptime('02:03:04.50'))->toBe('7384')
			->and(ss_mikrotik_wireless_reg_uptime(false))->toBe('U');
	});
});

test('wireless polling distinguishes malformed readings from measured zeros', function () {
	mikrotik_script_database(function () {
		db_execute_prepared('UPDATE plugin_mikrotik_wireless_registrations
			SET Uptime = ?, TxBytes = ?, RxStrengthChl = ?
			WHERE host_id = ? AND `index` = ?', ['unavailable', null, 0, 1, 'AA:BB:CC:DD:EE:FF']);

		expect(ss_mikrotik_wireless_reg(1, 'get', 'Uptime', 'AA:BB:CC:DD:EE:FF'))->toBe('U')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'RxStrengthCh1', 'AA:BB:CC:DD:EE:FF'))->toBe('0')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'TxBytes', 'AA:BB:CC:DD:EE:FF'))->toBe('U')
			->and(ss_mikrotik_wireless_reg_uptime('0'))->toBe('0');
	});
});

test('snmpget returns U for a bad device or OID', function () {
	mikrotik_script_database(function () {
		expect(ss_mikrotik_snmpget(0, '.1.3.6.1.2.1.1.3.0'))->toBe('U')
			->and(ss_mikrotik_snmpget(1, '.1.3; ls'))->toBe('U')
			->and(ss_mikrotik_snmpget(1, '.1.3.6.1.2.1.1.3.0'))->toBe('U');
	});
});

test('wireless registrations return U for a field a present registration does not report', function () {
	mikrotik_script_database(function () {
		expect(ss_mikrotik_wireless_reg(1, 'get', 'Strength', 'AA:BB:CC:DD:EE:FF'))->toBe('-47')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'SignalToNoise', 'AA:BB:CC:DD:EE:FF'))->toBe('U')
			->and(ss_mikrotik_wireless_reg(1, 'get', 'SignalToNoise', '11:22:33:44:55:66'))->toBe('30')
			->and(ss_mikrotik_wireless_reg(2, 'get', 'Strength', 'DE:AD:BE:EF:00:01'))->toBe('U');
	});
});

test('wireless access points are indexed by interface index', function () {
	mikrotik_script_database(function () {
		expect(mikrotik_script_output(fn () => ss_mikrotik_wireless_aps(1, 'index')))->toBe('1' . PHP_EOL . '2' . PHP_EOL)
			->and(ss_mikrotik_wireless_aps(1, 'num_indexes'))->toBe('2')
			->and(ss_mikrotik_wireless_aps(3, 'num_indexes'))->toBe('0')
			->and(mikrotik_script_output(fn () => ss_mikrotik_wireless_aps(1, 'query', 'apSSID')))->toBe('1!office' . PHP_EOL . '2!guest' . PHP_EOL)
			->and(mikrotik_script_output(fn () => ss_mikrotik_wireless_aps(1, 'query', 'apBand')))->toContain('1!5ghz-ax')
			->and(mikrotik_script_output(fn () => ss_mikrotik_wireless_aps(1, 'query', 'apClientCount')))->toBe('')
			->and(ss_mikrotik_wireless_aps(1, 'get', 'apClientCount', '1'))->toBe('6')
			->and(ss_mikrotik_wireless_aps(1, 'get', 'apAuthClientCount', '1'))->toBe('5')
			->and(ss_mikrotik_wireless_aps(1, 'get', 'apNoiseFloor', '1'))->toBe('-107')
			->and(ss_mikrotik_wireless_aps(1, 'get', 'apOverallTxCCQ', '1'))->toBe('53')
			->and(ss_mikrotik_wireless_aps(1, 'get', 'apClientCount', '2'))->toBe('U')
			->and(ss_mikrotik_wireless_aps(1, 'get', 'apSSID', '1'))->toBe('U')
			->and(ss_mikrotik_wireless_aps(1, 'bogus'))->toBe('');
	});
});

test('storage entries report their size and used space in bytes', function () {
	mikrotik_script_database(function () {
		expect(mikrotik_script_output(fn () => ss_mikrotik_storage(1, 'index')))->toBe('65536' . PHP_EOL . '131072' . PHP_EOL . '196608' . PHP_EOL)
			->and(ss_mikrotik_storage(1, 'num_indexes'))->toBe('3')
			->and(mikrotik_script_output(fn () => ss_mikrotik_storage(1, 'query', 'storageDescription')))->toContain('131072!system disk')
			->and(mikrotik_script_output(fn () => ss_mikrotik_storage(1, 'query', 'storageSize')))->toBe('')
			->and(ss_mikrotik_storage(1, 'get', 'storageSize', '65536'))->toBe('1073741824')
			->and(ss_mikrotik_storage(1, 'get', 'storageUsed', '65536'))->toBe('404180992')
			->and(ss_mikrotik_storage(1, 'get', 'storageUsed', '131072'))->toBe('U')
			->and(ss_mikrotik_storage(1, 'get', 'storageUsed', '196608'))->toBe('U')
			->and(ss_mikrotik_storage(1, 'get', 'description', '65536'))->toBe('U')
			->and(ss_mikrotik_storage(2, 'get', 'storageSize', '65536'))->toBe('U')
			->and(ss_mikrotik_storage(1, 'bogus'))->toBe('');
	});
});

test('health sensors are indexed by name and report their value', function () {
	mikrotik_script_database(function () {
		expect(mikrotik_script_output(fn () => ss_mikrotik_health_sensors(1, 'index')))->toBe('cpu-temperature' . PHP_EOL . 'psu1-voltage' . PHP_EOL . 'temperature' . PHP_EOL)
			->and(ss_mikrotik_health_sensors(1, 'num_indexes'))->toBe('3')
			->and(mikrotik_script_output(fn () => ss_mikrotik_health_sensors(1, 'query', 'sensorUnit')))->toContain('psu1-voltage!V')
			->and(mikrotik_script_output(fn () => ss_mikrotik_health_sensors(1, 'query', 'sensorValue')))->toBe('')
			->and(ss_mikrotik_health_sensors(1, 'get', 'sensorValue', 'cpu-temperature'))->toBe('48')
			->and(ss_mikrotik_health_sensors(1, 'get', 'sensorValue', 'temperature'))->toBe('U')
			->and(ss_mikrotik_health_sensors(1, 'get', 'sensorUnit', 'cpu-temperature'))->toBe('U')
			->and(ss_mikrotik_health_sensors(1, 'bogus'))->toBe('');
	});
});

test('the data query scripts answer without the plugin tables', function () {
	$fixture = dirname(__DIR__, 2) . '/Fixtures/Core/MikrotikScriptsMissingTables.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);

	expect($status)->toBe(0)
		->and(implode("\n", $output))->toBe('{"passed":"mikrotik-scripts-missing-tables"}');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
