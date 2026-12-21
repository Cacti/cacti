<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$called_by_script_server = true;
require_once dirname(__DIR__, 4) . '/scripts/ss_f5_fan.php';

function f5_fan_fixture(array $status, array $speed): callable {
	return static fn (string $oid): array => str_ends_with($oid, '.2') ? $status : $speed;
}

test('F5 fan RPM distinguishes an unavailable reading from a stopped failed fan', function () {
	$reader = f5_fan_fixture(['0' => '1', '4' => '0', '7' => '2', '9' => '1'], ['0' => '0', '4' => '0', '7' => '12000', '9' => '12500']);
	expect(ss_f5_fan(0, 'get', 'speed', '0', $reader))->toBe('U');
	expect(ss_f5_fan(0, 'get', 'speed', '4', $reader))->toBe('0');
	expect(ss_f5_fan(0, 'get', 'speed', '7', $reader))->toBe('U');
	expect(ss_f5_fan(0, 'get', 'speed', '9', $reader))->toBe('12500');
	expect(ss_f5_fan(0, 'get', 'status', '4', $reader))->toBe('0');
});

test('F5 fan discovery retains sparse indices and exposes only eligible RPM samples', function () {
	$reader = f5_fan_fixture(['0' => '1', '4' => '0'], ['0' => '0', '4' => '0']);
	ob_start();
	ss_f5_fan(0, 'index', '', '', $reader);
	expect(ob_get_clean())->toBe("0\n4\n");
	expect(ss_f5_fan(0, 'num_indexes', '', '', $reader))->toBe(2);
	ob_start();
	ss_f5_fan(0, 'query', 'speed', '', $reader);
	expect(ob_get_clean())->toBe("0!U\n4!0\n");
});

test('F5 fan missing and malformed samples remain unknown', function () {
	foreach (['', 'U', '-1', '1.5', '1e3', '4294967296'] as $speed) {
		expect(ss_f5_fan(0, 'get', 'speed', '4', f5_fan_fixture(['4' => '1'], ['4' => $speed])))->toBe('U');
	}

	foreach (['', 'U', '3', '-1'] as $state) {
		expect(ss_f5_fan(0, 'get', 'status', '4', f5_fan_fixture(['4' => $state], [])))->toBe('U');
		expect(ss_f5_fan(0, 'get', 'speed', '4', f5_fan_fixture(['4' => $state], ['4' => '12000'])))->toBe('U');
	}
	expect(ss_f5_fan(0, 'get', 'speed', '99', f5_fan_fixture([], [])))->toBe('U');
});

test('F5 fan rejects malformed indices without SNMP access', function () {
	$calls  = 0;
	$reader = static function () use (&$calls): array {
		$calls++;

		return [];
	};

	foreach (['', '-1', '4.1', '04', '32768', '4;bad'] as $index) {
		expect(ss_f5_fan(0, 'get', 'speed', $index, $reader))->toBe('U');
	}
	expect($calls)->toBe(0);
});

test('F5 fan missing devices and unknown commands do not return zero', function () {
	expect(ss_f5_fan(0, 'get', 'speed', '0'))->toBe('U');
	expect(ss_f5_fan(0, 'index'))->toBe('');
	expect(ss_f5_fan(0, 'query', 'bad', '', f5_fan_fixture([], [])))->toBe('');
	expect(ss_f5_fan(0, 'get', 'bad', '0', f5_fan_fixture([], [])))->toBe('U');
});

test('F5 indexed fan polling batches only that component and never walks', function () {
	$session = new class {
		public array $info     = ['hostname' => 'fixture'];
		public array $requests = [];
		public function get(array $oids): array {
			$this->requests[] = $oids;

			return [$oids[0] => '1', $oids[1] => '12000'];
		}
	};
	$reader = ss_f5_fan_reader([], '4', $session);
	expect(ss_f5_fan(0, 'get', 'speed', '4', $reader))->toBe('12000');
	expect($session->requests)->toBe([['.1.3.6.1.4.1.3375.2.1.3.2.1.2.1.2.4', '.1.3.6.1.4.1.3375.2.1.3.2.1.2.1.3.4']]);
});
