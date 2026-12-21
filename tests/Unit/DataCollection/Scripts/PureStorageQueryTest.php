<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

global $config;
require_once dirname(__DIR__,4) . '/lib/snmp.php';

test('Pure query index parses actual scalar zero and native indexed reads use exact instance OIDs', function () {
	$xml = simplexml_load_file(dirname(__DIR__,4) . '/resource/snmp_queries/purestorage_performance.xml');
	expect($xml)->not->toBeFalse();
	$pattern = substr((string)$xml->oid_index_parse,strlen('OID/REGEXP:'));
	expect(preg_match('/' . str_replace('/','\\/',$pattern) . '/', '.1.3.6.1.4.1.40482.4.1.0',$match))->toBe(1);
	expect($match[1])->toBe('0');
	$session = new class {
		public array $info     = ['hostname'=>'fixture'];
		public array $requests = [];
		public function get(array $oids): array {
			$this->requests[] = $oids;

			return [$oids[0]=>'0'];
		}
	};
	$reader = cacti_snmp_table_reader_from_host([],'0',$session);

	foreach (['readBandwidth'=>1, 'writeBandwidth'=>2, 'readIOPS'=>3, 'writeIOPS'=>4, 'readLatency'=>5, 'writeLatency'=>6] as $field=>$column) {
		expect($reader((string)$xml->fields->$field->oid))->toBe([0=>'0']);
		expect($session->requests[count($session->requests) - 1])->toBe(['.1.3.6.1.4.1.40482.4.' . $column . '.0']);
	}
});
