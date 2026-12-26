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

test('every script that reads a device table loads the table reader itself', function () {
	$root    = dirname(__DIR__, 4);
	$scripts = array_filter(glob($root . '/scripts/*.php') ?: [], static fn (string $file): bool => str_contains((string) file_get_contents($file), 'cacti_snmp_table_reader_from_host('));
	expect($scripts)->not->toBeEmpty();

	foreach ($scripts as $script) {
		// a separate process, because this file has already loaded the library
		$code    = 'define("CACTI_PHP_SNMP", false); $called_by_script_server = true; require $argv[1]; exit(function_exists("cacti_snmp_table_reader_from_host") ? 0 : 3);';
		$process = proc_open([PHP_BINARY, '-r', $code, '--', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$output  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		expect(proc_close($process))->toBe(0, basename($script) . ' ' . $output);
	}
});
