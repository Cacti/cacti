<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 |                                                                         |
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/lib/SnmpRawApi.php';
require_once dirname(__DIR__, 3) . '/lib/DataQueryValidationApi.php';

test('SnmpRawApi::get validates inputs and normalizes missing/non-numeric responses to U', function () {
	$host = ['hostname' => '192.0.2.10', 'snmp_version' => 2, 'snmp_community' => 'public'];

	expect(SnmpRawApi::get([], '.1.3.6.1.2.1.1.3.0'))->toBe('U');
	expect(SnmpRawApi::get($host, 'bad oid'))->toBe('U');
	expect(SnmpRawApi::get($host, '.1.3.6.1.2.1.1.3.0'))->toBe('U');

	expect(SnmpRawApi::get($host, '.1.3.6.1.2.1.1.3.0', [], static fn () : bool => false))->toBe('U');
	expect(SnmpRawApi::get($host, '.1.3.6.1.2.1.1.3.0', [], static fn () : string => '  '))->toBe('U');
	expect(SnmpRawApi::get($host, '.1.3.6.1.2.1.1.3.0', ['expect_numeric' => true], static fn () : string => 'not-a-num'))->toBe('U');
	expect(SnmpRawApi::get($host, '.1.3.6.1.2.1.1.3.0', ['expect_numeric' => true], static fn () : string => '42.5'))->toBe('42.5');
	expect(SnmpRawApi::get($host, '.1.3.6.1.2.1.1.3.0', [], static function () : never {
		throw new RuntimeException('timeout');
	}))->toBe('U');
});

test('DataQueryValidationApi::validateXml validates query XML and |query_*| graph template tokens', function () {
	$queryXml = <<<'XML'
<hsrp>
	<name>Get Cisco HSRP State</name>
	<oid_index>.1.3.6.1.4.1.9.9.106.1.2.1.1.15</oid_index>
	<oid_index_parse>OID/REGEXP:.*[.]([0-9]+[.][0-9]+)$</oid_index_parse>
	<index_order>hsrpIndex</index_order>
	<fields>
		<hsrpIndex>
			<direction>input</direction>
			<source>OID/REGEXP:.*[.]([0-9]+[.][0-9]+)$</source>
		</hsrpIndex>
		<hsrpState>
			<direction>input-output</direction>
			<source>value</source>
		</hsrpState>
	</fields>
</hsrp>
XML;

	$tplOk  = '<cacti><hash_000104abc><graph><title>|host_description| - |query_hsrpIndex|</title></graph></hash_000104abc></cacti>';
	$tplBad = '<cacti><hash_000104abc><graph><title>|query_missingField|</title></graph></hash_000104abc></cacti>';

	$ok = DataQueryValidationApi::validateXml($queryXml, $tplOk);
	expect($ok['valid'])->toBeTrue()
		->and($ok['query_tokens'])->toBe(['hsrpIndex']);

	$badToken = DataQueryValidationApi::validateXml($queryXml, $tplBad);
	expect($badToken['valid'])->toBeFalse();

	expect(DataQueryValidationApi::validateXml('')['valid'])->toBeFalse();
	expect(DataQueryValidationApi::validateXml('<hsrp/>')['valid'])->toBeFalse();
	expect(DataQueryValidationApi::validateXml('<hsrp><name>X</name><oid_index_parse>OID/REGEXP:[unclosed</oid_index_parse><index_order>missing</index_order><fields><f><direction>bad</direction><source>OID/REGEXP:[unclosed</source></f></fields></hsrp>', '<broken')['valid'])->toBeFalse();
	expect(DataQueryValidationApi::validateXml('<hsrp><name>X</name><fields/></hsrp>')['valid'])->toBeFalse();
});

test('DataQueryValidationApi::validateXml accepts every data query Cacti ships', function () {
	$files = glob(dirname(__DIR__, 3) . '/resource/{snmp_queries,script_queries,script_server}/*.xml', GLOB_BRACE);

	expect($files)->not->toBeEmpty();

	foreach ($files as $file) {
		expect(DataQueryValidationApi::validateXml((string) file_get_contents($file))['errors'])->toBe([], $file);
	}
});

test('DataQueryValidationApi::validateXml requires a query name for each field of a script query', function () {
	$xml = '<q><name>X</name><script_path>|path_cacti|/scripts/x.php</script_path><fields><a><direction>input</direction></a></fields></q>';

	expect(DataQueryValidationApi::validateXml($xml)['errors'])->toBe(["Field 'a' is missing <query_name>."]);
});

test('DataQueryValidationApi::validateXml compiles OID/REGEXP as the data query does', function (string $pattern, bool $valid) {
	$xml = "<q><name>X</name><fields><a><direction>input</direction><source>OID/REGEXP:$pattern</source></a></fields></q>";

	expect(DataQueryValidationApi::validateXml($xml)['valid'])->toBe($valid);
})->with([
	'escaped slash' => ['^.*\/([0-9]+)$', true],
	'bare slash'    => ['a/b(.*)', false],
]);
