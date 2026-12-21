<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$called_by_script_server = true;
require_once dirname(__DIR__, 4) . '/scripts/ss_cisco_memory.php';

test('Cisco pool readings require a valid pool and preserve zero and 64-bit gauges', function () {
	$oids = ss_cisco_memory_oids();

	foreach (['0', '18446744073709551614'] as $value) {
		$reader = static fn (string $oid): array => ['100.2' => $oid === $oids['valid'] ? '1' : $value];
		expect(ss_cisco_memory(1, 'get', 'used', '100.2', $reader))->toBe($value);
	}

	foreach (['2', 'U', ''] as $valid) {
		$reader = static fn (string $oid): array => ['100.2' => $oid === $oids['valid'] ? $valid : '0'];
		expect(ss_cisco_memory(1, 'get', 'used', '100.2', $reader))->toBe('U');
	}
});

test('Cisco pool readings reject missing and malformed values', function () {
	$oids = ss_cisco_memory_oids();

	foreach (['U', '', '-1', '1e5', 'NaN', 'No Such Instance'] as $value) {
		$reader = static fn (string $oid): array => ['100.2' => $oid === $oids['valid'] ? '1' : $value];
		expect(ss_cisco_memory(1, 'get', 'free', '100.2', $reader))->toBe('U');
	}
	expect(ss_cisco_memory(1, 'get', 'free', '100.2', static fn (): array => []))->toBe('U');
});

test('Cisco pool discovery keeps composite indices and excludes invalid pools from samples', function () {
	$oids   = ss_cisco_memory_oids();
	$reader = static fn (string $oid): array => $oid === $oids['name']
		? ['100.2' => 'Processor', '200.2' => 'I/O']
		: ($oid === $oids['valid'] ? ['100.2' => '1', '200.2' => '2'] : ['100.2' => '0', '200.2' => '42']);
	ob_start();
	ss_cisco_memory(1, 'query', 'used', '', $reader);
	expect(ob_get_clean())->toBe("100.2!0\n200.2!U\n");
	ob_start();
	ss_cisco_memory(1, 'index', '', '', $reader);
	expect(ob_get_clean())->toBe("100.2\n200.2\n");
});

test('indexed Cisco pools batch usage and validity without walking', function () {
	$session = new class {
		public array $info      = ['hostname' => 'fixture'];
		public array $requested = [];
		public function get(array $oids): array {
			$this->requested[] = $oids;
			$base              = '.1.3.6.1.4.1.9.9.221.1.1.1.1.';

			return [$base . '6.100.2' => '1', $base . '18.100.2' => '0', $base . '20.100.2' => '18446744073709551614'];
		}
	};
	$reader = ss_cisco_memory_reader([], '100.2', $session);
	expect(ss_cisco_memory(1, 'get', 'used', '100.2', $reader))->toBe('0');
	expect(ss_cisco_memory(1, 'get', 'free', '100.2', $reader))->toBe('18446744073709551614');
	expect(count($session->requested))->toBe(1);
	expect(count($session->requested[0]))->toBe(3);
});

test('a Cisco pool name cannot add or split rows', function () {
	ob_start();
	ss_cisco_memory(1, 'query', 'name', '', static fn (): array => ['1.1' => "Processor\n1.99!forged", '1.2' => 'I/O']);
	expect(ob_get_clean())->toBe("1.1!Processor 1.99 forged\n1.2!I/O\n");
});
