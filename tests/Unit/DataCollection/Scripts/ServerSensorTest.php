<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$called_by_script_server = true;
require_once dirname(__DIR__, 4) . '/scripts/ss_server_sensor.php';

test('server temperature guards location identity against raw index reuse and survives sensor index moves', function () {
	$base     = '.1.3.6.1.4.1.232.6.2.6.8.1.';
	$identity = hash('sha256', "hpe_temperature\0" . "12\0" . "3\0CPU inlet");
	$index    = '12.34-' . $identity;
	$rows     = [$base . '2' => ['12.34' => '34'], $base . '3' => ['12.34' => '3'], $base . '8' => ['12.34' => 'CPU inlet'], $base . '4' => ['12.34' => '43']];
	expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', $index, server_sensor_fixture($rows)))->toBe('43');
	$rows[$base . '8']['12.34'] = 'GPU inlet';
	expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', $index, server_sensor_fixture($rows)))->toBe('U');
	$rows = [$base . '2' => ['12.35' => '35'], $base . '3' => ['12.35' => '3'], $base . '8' => ['12.35' => 'CPU inlet']];
	ob_start();
	ss_server_sensor(0, 'hpe_temperature', 'query', 'identity', '', server_sensor_fixture($rows));
	expect(ob_get_clean())->toBe('12.35-' . $identity . '!' . $identity . "\n");
});

test('server discovery rejects empty duplicate and incomplete location identities', function () {
	foreach (['hpe_temperature' => '.1.3.6.1.4.1.232.6.2.6.8.1.', 'dell_temperature' => '.1.3.6.1.4.1.674.10892.5.4.700.20.1.'] as $profile => $base) {
		$rows = [$base . '2' => ['12.34' => '34', '12.35' => '35', '12.36' => '36'], $base . '3' => ['12.34' => '3', '12.35' => '3', '12.36' => '3'], $base . '8' => ['12.34' => 'inlet', '12.35' => 'inlet', '12.36' => ' ']];
		// a blank HPE location is still a sensor, named by its index; Dell keeps rejecting it
		$blank = $profile === 'hpe_temperature' ? 1 : 0;
		expect(ss_server_sensor(0, $profile, 'num_indexes', '', '', server_sensor_fixture($rows)))->toBe($blank);
		$rows[$base . '8']['12.35'] = 'outlet';
		expect(ss_server_sensor(0, $profile, 'num_indexes', '', '', server_sensor_fixture($rows)))->toBe(2 + $blank);
		$index                                                               = server_sensor_test_index('12.34', $profile, 'inlet');
		$rows[$base . '8']['12.34']                                          = 'replacement';
		$rows[$base . ($profile === 'hpe_temperature' ? '4' : '6')]['12.34'] = '10';
		expect(ss_server_sensor(0, $profile, 'get', 'status', $index, server_sensor_fixture($rows)))->toBe('U');
	}
	$rows = ['.1.3.6.1.4.1.232.6.2.6.8.1.2' => ['0.1' => '1'], '.1.3.6.1.4.1.232.6.2.6.8.1.8' => ['0.1' => 'inlet']];
	expect(ss_server_sensor(0, 'hpe_temperature', 'num_indexes', '', '', static fn (string $oid): array => $rows[$oid] ?? []))->toBe(0);
});

function server_sensor_test_index(string $raw, string $profile = 'hpe_temperature', ?string $name = null): string {
	return $raw . '-' . hash('sha256', $profile . "\0" . explode('.', $raw)[0] . "\0" . ($profile === 'hpe_temperature' ? '3' : '') . "\0" . ($name ?? 'Sensor ' . $raw));
}

function server_sensor_fixture(array $rows): callable {
	foreach (['.1.3.6.1.4.1.232.6.2.6.8.1.', '.1.3.6.1.4.1.674.10892.5.4.700.20.1.'] as $base) {
		$indices = [];

		foreach ($rows as $oid => $values) {
			if (str_starts_with($oid, $base)) {
				$indices += array_fill_keys(array_keys($values), '1');
			}
		}

		foreach ($indices as $raw => $unused) {
			$rows[$base . '2'][$raw] ??= '1';
			$rows[$base . '8'][$raw] ??= 'Sensor ' . $raw;
			$rows[$base . '3'][$raw] ??= '3';
		}
	}

	return static fn (string $oid): array => $rows[$oid] ?? [];
}

test('server temperature discovery preserves complete chassis and sensor indices', function () {
	$base   = '.1.3.6.1.4.1.232.6.2.6.8.1.';
	$reader = server_sensor_fixture([$base . '2' => ['0.1' => '1', '12.34' => '34', '0.01' => '1', '1' => '1']]);
	ob_start();
	ss_server_sensor(0, 'hpe_temperature', 'index', '', '', $reader);
	expect(ob_get_clean())->toBe(server_sensor_test_index('0.1') . "\n" . server_sensor_test_index('12.34') . "\n");
	expect(ss_server_sensor(0, 'hpe_temperature', 'num_indexes', '', '', $reader))->toBe(2);
});

test('HPE undetermined temperatures (-1 and -99) become unknown while zero and other negative Celsius remain valid', function () {
	$base = '.1.3.6.1.4.1.232.6.2.6.8.1.';

	foreach (['-99' => 'U', '-1' => 'U', '0' => '0', '-5' => '-5', '43' => '43', '' => 'U', 'noSuchInstance' => 'U', '1e2' => 'U', '2147483648' => 'U'] as $raw => $expected) {
		$reader = server_sensor_fixture([$base . '4' => ['12.34' => (string)$raw]]);
		expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', server_sensor_test_index('12.34', 'hpe_temperature'), $reader))->toBe($expected);
	}
});

test('Dell temperature uses tenths Celsius only for a non-discrete typed probe', function () {
	$base = '.1.3.6.1.4.1.674.10892.5.4.700.20.1.';

	foreach (['275' => '27.5', '-15' => '-1.5', '0' => '0'] as $raw => $expected) {
		$reader = server_sensor_fixture([$base . '6' => ['12.34' => (string)$raw], $base . '7' => ['12.34' => '3']]);
		expect(ss_server_sensor(0, 'dell_temperature', 'get', 'temperature', server_sensor_test_index('12.34', 'dell_temperature'), $reader))->toBe($expected);
	}

	foreach (['16', '', '999'] as $type) {
		$reader = server_sensor_fixture([$base . '6' => ['1.2' => '275'], $base . '7' => ['1.2' => $type]]);
		expect(ss_server_sensor(0, 'dell_temperature', 'get', 'temperature', server_sensor_test_index('1.2', 'dell_temperature'), $reader))->toBe('U');
	}
});

test('server metadata cannot inject script server delimiters or additional rows', function () {
	$reader = server_sensor_fixture(['.1.3.6.1.4.1.674.10892.5.4.700.20.1.8' => ['12.34' => "GPU!Inlet\n99!injected\r"]]);
	ob_start();
	ss_server_sensor(0, 'dell_temperature', 'query', 'name', '', $reader);
	expect(ob_get_clean())->toBe(server_sensor_test_index('12.34', 'dell_temperature', "GPU!Inlet\n99!injected\r") . "!GPU Inlet 99 injected\n");
});

test('server invalid profiles fields and indices perform no SNMP reads', function () {
	$calls  = 0;
	$reader = static function (string $oid) use (&$calls): array {
		$calls++;

		return [];
	};

	foreach (['', '-1.2', '01.2', '1.2.3', '4294967296.1', '1;whoami'] as $index) {
		expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', $index, $reader))->toBe('U');
	}
	expect(ss_server_sensor(0, 'unknown', 'get', 'temperature', '1.2', $reader))->toBe('U');
	expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'unknown', server_sensor_test_index('1.2', 'hpe_temperature'), $reader))->toBe('U');
	expect($calls)->toBe(0);
});

test('server sensor polling reads only the selected sensor without an enterprise walk', function () {
	$session = new class {
		public array $info     = ['hostname' => 'fixture'];
		public array $requests = [];
		public function get(array $oids): array {
			$this->requests[] = $oids;

			return [$oids[0] => 'Sensor 12.34', $oids[1] => '3', $oids[2] => '43'];
		}
	};
	$reader = ss_server_sensor_reader([], 'hpe_temperature', '12.34', 4, $session);
	expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', server_sensor_test_index('12.34', 'hpe_temperature'), $reader))->toBe('43');
	expect($session->requests)->toBe([['.1.3.6.1.4.1.232.6.2.6.8.1.8.12.34', '.1.3.6.1.4.1.232.6.2.6.8.1.3.12.34', '.1.3.6.1.4.1.232.6.2.6.8.1.4.12.34']]);
});

test('server sensor outages and removed rows return unknown without retaining samples', function () {
	$reader = server_sensor_fixture([]);

	foreach (['hpe_temperature', 'dell_temperature'] as $profile) {
		expect(ss_server_sensor(0, $profile, 'get', 'temperature', server_sensor_test_index('12.34', $profile), $reader))->toBe('U');
		expect(ss_server_sensor(0, $profile, 'num_indexes', '', '', $reader))->toBe(0);
	}
	expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', server_sensor_test_index('12.34', 'hpe_temperature')))->toBe('U');
});

test('server sensor statuses retain vendor enumeration and reject fabricated states', function () {
	foreach ([['hpe_temperature', '.1.3.6.1.4.1.232.6.2.6.8.1.6', ['1', '2', '3', '4']], ['dell_temperature', '.1.3.6.1.4.1.674.10892.5.4.700.20.1.5', ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10']]] as [$profile, $oid, $states]) {
		foreach ($states as $state) {
			expect(ss_server_sensor(0, $profile, 'get', 'status', server_sensor_test_index('12.34', $profile), server_sensor_fixture([$oid => ['12.34' => $state]])))->toBe($state);
		}

		foreach (['0', '-1', '11', 'NaN', ''] as $state) {
			expect(ss_server_sensor(0, $profile, 'get', 'status', server_sensor_test_index('12.34', $profile), server_sensor_fixture([$oid => ['12.34' => $state]])))->toBe('U');
		}
	}
});

test('Dell ObjectRange indices accept 128 and reject zero or values above 128', function () {
	$oid    = '.1.3.6.1.4.1.674.10892.5.4.700.20.1.2';
	$reader = server_sensor_fixture([$oid=>['1.1'=>'1', '128.128'=>'128', '0.1'=>'1', '1.129'=>'129']]);
	ob_start();
	ss_server_sensor(0,'dell_temperature','index','','',$reader);
	expect(ob_get_clean())->toBe(server_sensor_test_index('1.1', 'dell_temperature') . "\n" . server_sensor_test_index('128.128', 'dell_temperature') . "\n");
	expect(ss_server_sensor(0,'dell_temperature','num_indexes','','',$reader))->toBe(2);
});

test('an HPE sensor with an empty location name is discovered by its index with a stable key', function () {
	$base   = '.1.3.6.1.4.1.232.6.2.6.8.1.';
	$rows   = [$base . '2' => ['3.7' => '7', '3.8' => '8'], $base . '3' => ['3.7' => '3', '3.8' => '3'], $base . '8' => ['3.7' => '', '3.8' => '   '], $base . '4' => ['3.7' => '41', '3.8' => '42']];
	$reader = server_sensor_fixture($rows);
	$key    = server_sensor_test_index('3.7');

	ob_start();
	ss_server_sensor(0, 'hpe_temperature', 'query', 'name', '', $reader);
	expect(ob_get_clean())->toBe($key . '!Sensor 3.7' . "\n" . server_sensor_test_index('3.8') . '!Sensor 3.8' . "\n");
	expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', $key, $reader))->toBe('41');

	// the key does not move when another sensor appears or disappears
	foreach (array_keys($rows) as $oid) {
		unset($rows[$oid]['3.8']);
	}
	expect(ss_server_sensor(0, 'hpe_temperature', 'num_indexes', '', '', server_sensor_fixture($rows)))->toBe(1);
	expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', $key, server_sensor_fixture($rows)))->toBe('41');

	// iLO 4 does not report the location name column at all
	$rows[$base . '8'] = [];
	$hidden            = static fn (string $oid): array => $oid === $base . '8' ? [] : server_sensor_fixture($rows)($oid);
	expect(ss_server_sensor(0, 'hpe_temperature', 'num_indexes', '', '', $hidden))->toBe(1);
	expect(ss_server_sensor(0, 'hpe_temperature', 'get', 'temperature', $key, $hidden))->toBe('41');
});
