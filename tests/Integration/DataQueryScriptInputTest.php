<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\DataQuery;

require_once dirname(__DIR__) . '/Helpers/DataQueryHarness.php';

beforeEach(function () {
	if (!getenv('CACTI_DQ_DB_PORT')) {
		$this->markTestSkipped('Set CACTI_DQ_DB_PORT for an isolated cacti_dq_test MariaDB database');
	}

	reset_fixture();
});

test('a script query output delimiter that is a slash splits index and value', function ($key) {
	unset($GLOBALS['xml']['output_delimiter']);
	$GLOBALS['xml'][$key]                 = '/';
	$GLOBALS['script']['index']           = array('1', '2');
	$GLOBALS['script']['query ifName']    = array('1/port1', '2/port2');
	$GLOBALS['script']['query ifDescr']   = array('1/first/port', '2/second');

	expect(query_script_host(1, 1))->toBeTrue();

	$rows = sql("SELECT field_name, snmp_index, field_value FROM host_snmp_cache ORDER BY field_name, snmp_index")->fetchAll(\PDO::FETCH_ASSOC);

	expect($rows)->toBe(array(
		array('field_name' => 'ifDescr', 'snmp_index' => '1', 'field_value' => 'first/port'),
		array('field_name' => 'ifDescr', 'snmp_index' => '2', 'field_value' => 'second'),
		array('field_name' => 'ifName', 'snmp_index' => '1', 'field_value' => 'port1'),
		array('field_name' => 'ifName', 'snmp_index' => '2', 'field_value' => 'port2'),
	));
})->with(array('output_delimiter', 'output_delimeter'));

test('an unreadable data query XML file reads as an empty query', function () {
	if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
		$this->markTestSkipped('root reads a file whatever its mode');
	}

	Xml\use_xml_file($GLOBALS['xml']);
	chmod($GLOBALS['config']['base_path'] . '/resource/script_queries/fixture.xml', 0000);

	/* PHP warns that the file cannot be opened; Cacti's handler logs it */
	set_error_handler(static fn () => true, E_WARNING);

	try {
		expect(Xml\get_data_query_array(1))->toBe(array());
	} finally {
		restore_error_handler();
	}
});
