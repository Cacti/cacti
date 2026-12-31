<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$called_by_script_server = true;
require_once dirname(__DIR__, 4) . '/scripts/ss_cisco_sensor.php';

function cisco_sensor_fixture(string $raw = '-125', string $scale = '9', string $precision = '1', string $status = '1', string $type = '8'): callable {
	$values = ['1' => $type, '2' => $scale, '3' => $precision, '4' => $raw, '5' => $status];

	return static fn (string $oid): array => ['7' => $values[substr($oid, -1)] ?? 'sensor'];
}

test('Cisco sensor values preserve negative temperatures, zero draw and documented precision', function () {
	expect(ss_cisco_sensor(0, 'get', 'value_celsius', '7', cisco_sensor_fixture()))->toBe('-12.5');
	expect(ss_cisco_sensor(0, 'get', 'value_watts', '7', cisco_sensor_fixture('0', '9', '0', '1', '6')))->toBe('0');
	expect(ss_cisco_sensor(0, 'get', 'value_rpm', '7', cisco_sensor_fixture('12000', '9', '-2', '1', '10')))->toBe('12000');
});

test('Cisco exa and peta enumerations do not use the standard MIB ordering', function () {
	expect((float) ss_cisco_sensor(0, 'get', 'value', '7', cisco_sensor_fixture('1', '14', '0')))->toBe(1e18);
	expect((float) ss_cisco_sensor(0, 'get', 'value', '7', cisco_sensor_fixture('1', '15', '0')))->toBe(1e15);
});

test('Cisco unavailable, overflow and malformed readings stay unknown', function () {
	foreach (['0', '2', '3', ''] as $status) {
		expect(ss_cisco_sensor(0, 'get', 'value', '7', cisco_sensor_fixture('0', '9', '0', $status)))->toBe('U');
	}

	foreach (['1000000000', '-1000000000', 'NaN', '1.5', ''] as $raw) {
		expect(ss_cisco_sensor(0, 'get', 'value', '7', cisco_sensor_fixture($raw)))->toBe('U');
	}
	expect(ss_cisco_sensor(0, 'get', 'value_watts', '7', cisco_sensor_fixture()))->toBe('U');
	expect(ss_cisco_sensor(0, 'get', 'value', '7', cisco_sensor_fixture('1', '9', '0', '1', '13')))->toBe('U');
	expect(ss_cisco_sensor(0, 'get', 'value', '7', cisco_sensor_fixture('-125', '9', '1', '1', '1')))->toBe('-12.5');
	expect(ss_cisco_sensor(0, 'get', 'value', '7', cisco_sensor_fixture('-125', '9', '1', '1', '2')))->toBe('-12.5');
});

test('Cisco sensor discovery count applies the same index validation as enumeration', function () {
	$reader = static fn (): array => ['7' => '8', '1024' => '6', '01' => '8', '-1' => '8', '0' => '8', '1.2' => '8', '2147483648' => '8'];
	ob_start();
	ss_cisco_sensor(0, 'index', '', '', $reader);
	expect(ob_get_clean())->toBe("7\n1024\n");
	expect(ss_cisco_sensor(0, 'num_indexes', '', '', $reader))->toBe(2);
});

test('Cisco malformed polling indices and fields perform no SNMP requests', function () {
	$calls  = 0;
	$reader = static function () use (&$calls): array {
		$calls++;

		return [];
	};

	foreach (['', '0', '01', '-1', '7.1', '2147483648'] as $index) {
		expect(ss_cisco_sensor(0, 'get', 'value', $index, $reader))->toBe('U');
	}
	expect(ss_cisco_sensor(0, 'get', 'bad', '7', $reader))->toBe('U');
	expect($calls)->toBe(0);
});

test('Cisco sensor polling batches one component and never walks', function () {
	$session = new class {
		public array $info     = ['hostname' => 'fixture'];
		public array $requests = [];
		public function get(array $oids): array {
			$this->requests[] = $oids;

			return array_combine($oids, ['8', '9', '1', '-125', '1']);
		}
	};
	$reader = ss_cisco_sensor_reader([], '7', $session);
	expect(ss_cisco_sensor(0, 'get', 'value_celsius', '7', $reader))->toBe('-12.5');
	expect(count($session->requests))->toBe(1);
	expect(count($session->requests[0]))->toBe(5);

	foreach ($session->requests[0] as $oid) {
		expect(str_starts_with($oid, '.1.3.6.1.4.1.9.9.91.1.1.1.1.'))->toBeTrue();
		expect(str_ends_with($oid, '.7'))->toBeTrue();
	}
});

test('Cisco polling failure never reuses the previous successful zero sample', function () {
	$session = new class {
		public array $info = ['hostname' => 'fixture'];
		public int $calls  = 0;
		public function get(array $oids): array {
			$this->calls++;

			return $this->calls === 1 ? array_combine($oids, ['6', '9', '0', '0', '1']) : [];
		}
	};
	expect(ss_cisco_sensor(0, 'get', 'value_watts', '7', ss_cisco_sensor_reader([], '7', $session)))->toBe('0');
	expect(ss_cisco_sensor(0, 'get', 'value_watts', '7', ss_cisco_sensor_reader([], '7', $session)))->toBe('U');
	expect($session->calls)->toBe(2);
});

test('Cisco type 14 optical power is dBm, may be negative, and is eligible when healthy', function () {
	expect(ss_cisco_sensor(0, 'get', 'value_dbm', '7', cisco_sensor_fixture('-523', '9', '2', '1', '14')))->toBe('-5.23');
	expect(ss_cisco_sensor(0, 'get', 'value_dbm', '7', cisco_sensor_fixture('0', '9', '0', '1', '14')))->toBe('0');
	expect(ss_cisco_sensor(0, 'get', 'value', '7', cisco_sensor_fixture('-523', '9', '2', '1', '14')))->toBe('-5.23');
	expect(ss_cisco_sensor(0, 'get', 'eligible', '7', cisco_sensor_fixture('-523', '9', '2', '1', '14')))->toBe('1');
	expect(ss_cisco_sensor(0, 'get', 'base_units', '7', cisco_sensor_fixture('-523', '9', '2', '1', '14')))->toBe('dBm');
	// an unhealthy or malformed dBm sensor stays unknown and ineligible
	expect(ss_cisco_sensor(0, 'get', 'value_dbm', '7', cisco_sensor_fixture('-523', '9', '2', '2', '14')))->toBe('U');
	expect(ss_cisco_sensor(0, 'get', 'eligible', '7', cisco_sensor_fixture('-523', '9', '2', '2', '14')))->toBe('0');
	// the dBm field never reports another sensor type, and other fields never report dBm
	expect(ss_cisco_sensor(0, 'get', 'value_dbm', '7', cisco_sensor_fixture('-125', '9', '1', '1', '8')))->toBe('U');
	expect(ss_cisco_sensor(0, 'get', 'value_celsius', '7', cisco_sensor_fixture('-523', '9', '2', '1', '14')))->toBe('U');
	// specialEnum stays unknown
	expect(ss_cisco_sensor(0, 'get', 'value_dbm', '7', cisco_sensor_fixture('1', '9', '0', '1', '13')))->toBe('U');
});

test('a Cisco sensor name cannot add or split rows', function () {
	ob_start();
	ss_cisco_sensor(0, 'query', 'name', '', static fn (): array => ['7' => "Inlet\n8!forged"]);
	expect(ob_get_clean())->toBe("7!Inlet 8 forged\n");
});
