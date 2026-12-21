<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

global $config;
require_once dirname(__DIR__, 4) . '/lib/snmp_table.php';

final class IndexedSnmpTableSession {
	public array $info     = ['hostname' => 'fixture'];
	public array $requests = [];
	public array $values   = [];
	public function get(array $oids): array {
		$this->requests[] = $oids;

		return array_intersect_key($this->values, array_flip($oids));
	}
}

test('indexed vendor polling keeps composite indices and performs one targeted request', function () {
	$oid                                = '.1.3.6.1.4.1.2636.3.1.13.1.8';
	$session                            = new IndexedSnmpTableSession();
	$session->values[$oid . '.9.1.0.0'] = '0';
	$reader                             = cacti_snmp_table_reader_from_host([], '9.1.0.0', $session);
	expect($reader($oid))->toBe(['9.1.0.0' => '0']);
	expect($session->requests)->toBe([[$oid . '.9.1.0.0']]);
});

test('indexed polling preserves large gauge values and signed measurements as strings', function () {
	$oid = '.1.3.6.1.4.1.9.9.221.1.1.1.1.18';

	foreach (['18446744073709551614', '-125', '0'] as $value) {
		$session                        = new IndexedSnmpTableSession();
		$session->values[$oid . '.1.2'] = $value;
		$reader                         = cacti_snmp_table_reader_from_host([], '1.2', $session);
		expect($reader($oid))->toBe(['1.2' => $value]);
	}
});

test('invalid component indices cannot initiate a request', function () {
	$session = new IndexedSnmpTableSession();

	foreach (['1..2', '-1', '1.2;exit', '.1.2'] as $index) {
		$reader = cacti_snmp_table_reader_from_host([], $index, $session);
		expect($reader('.1.3.6.1.2.1.1'))->toBe([]);
	}
	expect($session->requests)->toBe([]);
});
