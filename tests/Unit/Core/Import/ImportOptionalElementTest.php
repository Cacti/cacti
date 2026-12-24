<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A template file can leave out an element, or export it empty, when the
 * object has nothing in it. The probe runs the unchanged functions of
 * lib/import.php against SQLite and stops at the first warning.
 */

require_once dirname(__DIR__, 3) . '/Helpers/ImportObjectCases.php';

function import_optional_run(string $function, array $arguments, array $scenario = array()): array {
	return cacti_import_export_probe(array(
		'slice'     => array(
			array('lib/import.php', $function),
			array('lib/import.php', 'parse_xml_hash'),
			array('lib/import.php', 'check_hash_type'),
			array('lib/import.php', 'check_hash_version'),
			array('lib/import.php', 'xml_character_decode'),
		),
		'strict'    => true,
		'call'      => $function,
		'arguments' => $arguments,
	) + $scenario);
}

test('a system Data Input Method without fields has no ignorable hashes', function (array $method) {
	/* Get SNMP Data */
	$verdict = import_optional_run('xml_detect_ignorable_hash_cache', array('3eb92bb845b9660a7445cf9740726522', $method));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeFalse();
})->with(array(
	'empty'   => array(array('name' => 'Get SNMP Data', 'fields' => '')),
	'missing' => array(array('name' => 'Get SNMP Data')),
));

test('a bad SNMP port field of a system Data Input Method is still found', function () {
	$port = 'hash_070103' . str_repeat('9', 32);

	$verdict = import_optional_run('xml_detect_ignorable_hash_cache', array('3eb92bb845b9660a7445cf9740726522', array('fields' => array($port => array('type_code' => 'snmp_port')))), array('read_globals' => array('ignorable_hashes')));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeTrue()
		->and($verdict['globals']['ignorable_hashes'])->toBe(array($port => str_repeat('9', 32)));
});

test('an object exported without its optional elements is imported', function (array $case) {
	/* only the name is kept */
	$case['arguments'][1] = array('name' => $case['arguments'][1]['name']);

	$verdict = import_object_run($case, array('strict' => true));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeArray()
		->and($verdict['tables'][$case['parent']])->toHaveCount(1);
})->with(function () {
	foreach (import_object_cases() as $name => $case) {
		yield $name => array($case);
	}
});
