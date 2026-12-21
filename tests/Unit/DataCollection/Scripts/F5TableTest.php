<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);
$called_by_script_server = true;
require_once dirname(__DIR__, 4) . '/scripts/ss_f5_table.php';

test('F5 count reindexing counts exactly the storable indices discovered', function () {
	$long   = str_repeat('100.', 64) . '1';
	$reader = static fn (string $oid): array => ['1.2.3' => '/Common/pool', $long => 'too long', '01.2' => 'invalid'];
	ob_start();
	ss_f5_table(0, 'f5_member', 'index', '', '', $reader);
	expect(ob_get_clean())->toBe("1.2.3\n");
	expect(ss_f5_table(0, 'f5_member', 'num_indexes', '', '', $reader))->toBe(1);
});

test('F5 table getters preserve counter64 strings and legitimate zero and reject unavailable values', function () {
	foreach (['18446744073709551614', '0'] as $value) {
		expect(ss_f5_table(0, 'f5_member', 'get', 'bytesIn', '1.2.3', static fn (): array => ['1.2.3' => $value]))->toBe($value);
	}

	foreach (['', 'U', '-1', 'NaN', '18446744073709551616'] as $value) {
		expect(ss_f5_table(0, 'f5_member', 'get', 'bytesIn', '1.2.3', static fn (): array => ['1.2.3' => $value]))->toBe('U');
	}
});

test('F5 table malformed requests never access SNMP', function () {
	$calls  = 0;
	$reader = static function () use (&$calls): array {
		$calls++;

		return [];
	};

	foreach (['', '01.2', '-1', '1;bad', str_repeat('100.',64) . '1'] as $index) {
		expect(ss_f5_table(0, 'f5_member', 'get', 'bytesIn', $index, $reader))->toBe('U');
	}
	expect(ss_f5_table(0, 'unknown', 'get', 'bytesIn', '1', $reader))->toBe('U');
	expect(ss_f5_table(0, 'f5_member', 'get', 'unknown', '1', $reader))->toBe('U');
	expect($calls)->toBe(0);
});

test('F5 table indexed polling requests only one OID and never walks', function () {
	$session = new class {
		public array $info     = ['hostname' => 'fixture'];
		public array $requests = [];
		public function get(array $oids): array {
			$this->requests[] = $oids;

			return [$oids[0] => '18446744073709551614'];
		}
	};
	$reader = ss_f5_table_reader([], '1.2.3', $session);
	expect(ss_f5_table(0, 'f5_member', 'get', 'bytesIn', '1.2.3', $reader))->toBe('18446744073709551614');
	expect($session->requests)->toBe([['.1.3.6.1.4.1.3375.2.2.5.4.3.1.6.1.2.3']]);
});
