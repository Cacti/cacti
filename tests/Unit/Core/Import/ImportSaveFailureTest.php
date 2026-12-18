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
 * When sql_save() can not store a row of an imported object it returns false.
 * The importer then stops and returns false, so that import_xml_data() fails
 * the import instead of writing the rest of the object against a missing id.
 * The probe runs the unchanged importers of lib/import.php against SQLite.
 */

require_once dirname(__DIR__, 3) . '/Helpers/ImportObjectCases.php';

function import_save_dataset(): Generator {
	foreach (import_object_cases() as $name => $case) {
		yield $name => array($case);
	}
}

test('an object whose own row is not saved fails the import and writes nothing under it', function (array $case) {
	$verdict = import_object_run($case, array('save_fails' => array($case['parent'])));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeFalse();

	foreach ($case['children'] as $child) {
		expect($verdict['tables'][$child])->toBe(array(), $child . ' was written without its parent');
	}
})->with(import_save_dataset());

test('an object whose item is not saved fails the import', function (array $case, string $child) {
	$verdict = import_object_run($case, array('save_fails' => array($child)));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeFalse();
})->with(function () {
	foreach (import_object_cases() as $name => $case) {
		foreach ($case['children'] as $child) {
			/* these rows are written by REPLACE, not by sql_save() */
			if (!in_array($child, array('host_template_graph', 'data_source_profiles_cf'), true)) {
				yield $name . ', ' . $child => array($case, $child);
			}
		}
	}
});

test('an object whose rows are all saved is imported', function (array $case) {
	$verdict = import_object_run($case);

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeArray()
		->and($verdict['tables'][$case['parent']])->toHaveCount(1);
})->with(import_save_dataset());

test('a Data Source Profile that is not saved is reported as failed', function () {
	$verdict = import_object_run(import_object_cases()['data source profile'], array('save_fails' => array('data_source_profiles'), 'read_globals' => array('import_debug_info')));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeFalse()
		->and($verdict['globals']['import_debug_info'])->toBe(array('type' => 'new', 'hash' => str_repeat('f', 32), 'title' => 'Demo (imported)', 'result' => 'fail'));
});

test('a Data Source Profile whose RRA is not saved is reported as failed', function () {
	$verdict = import_object_run(import_object_cases()['data source profile'], array('save_fails' => array('data_source_profiles_rra'), 'read_globals' => array('import_debug_info')));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeFalse()
		->and($verdict['globals']['import_debug_info']['result'] ?? null)->toBe('fail');
});

test('a Data Source Profile that is not saved shows as failed in the import report', function () {
	$case  = import_object_cases()['data source profile'];
	$xml   = array('hash_200103' . str_repeat('a', 32) => $case['arguments'][1]);
	$other = array('graph_templates', 'graph_templates_item', 'graph_template_input', 'data_template', 'data_template_rrd', 'host_template', 'data_input', 'data_input_fields', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv', 'graph_templates_gprint', 'cdef', 'cdef_items', 'vdef', 'vdef_items');

	/* import_xml_data() reads the hash of every stored object first */
	$verdict = import_object_run(array(
		'call'      => 'import_xml_data',
		'slice'     => array(array('lib/import.php', 'import_hash_type_order'), array('lib/import.php', 'import_nested_hashes_are_valid'), array('lib/import.php', 'xml_to_data_source_profile')),
		'schema'    => array_merge($case['schema'], array_map(fn ($table) => "CREATE TABLE $table (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')", $other)),
		'returns'   => $case['returns'] + array('xml2array' => $xml),
		'arguments' => array('<xml/>', true, 1),
	) + $case, array('save_fails' => array('data_source_profiles')));

	/* the import goes on with the profile selected for it, and the report shows the failure */
	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeArray()
		->and($verdict['result']['data_source_profile'][0]['result'] ?? null)->toBe('fail');
});
