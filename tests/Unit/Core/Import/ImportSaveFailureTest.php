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

require_once dirname(__DIR__, 3) . '/Helpers/ImportExportProbe.php';

function import_save_hash(string $code, string $digit): string {
	return 'hash_' . $code . '0103' . str_repeat($digit, 32);
}

function import_save_cases(): array {
	return array(
		'graph template' => array(
			'call'      => 'xml_to_graph_template',
			'schema'    => array(
				"CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '', multiple TEXT DEFAULT '', test_source TEXT DEFAULT '')",
				'CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, graph_template_id INTEGER DEFAULT 0, local_graph_id INTEGER DEFAULT 0)',
				"CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', graph_template_id INTEGER DEFAULT 0, local_graph_id INTEGER DEFAULT 0, graph_type_id INTEGER DEFAULT 0, text_format TEXT DEFAULT '')",
				"CREATE TABLE graph_template_input (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', graph_template_id INTEGER DEFAULT 0, name TEXT DEFAULT '')",
			),
			'globals'   => array('struct_graph' => array(), 'struct_graph_item' => array('graph_type_id' => array(), 'text_format' => array()), 'fields_graph_template_input_edit' => array(), 'graph_item_types' => array(4 => 'LINE1')),
			'returns'   => array('graph_template_input_column_is_allowed' => true),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'graph' => array(), 'items' => array(import_save_hash('10', 'b') => array('graph_type_id' => '4', 'text_format' => 'in')), 'inputs' => ''), array(), '1.2.32'),
			'parent'    => 'graph_templates',
			'children'  => array('graph_templates_graph', 'graph_templates_item'),
		),
		'data template' => array(
			'call'      => 'xml_to_data_template',
			'schema'    => array(
				"CREATE TABLE data_template (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
				'CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_template_id INTEGER DEFAULT 0, local_data_id INTEGER DEFAULT 0, data_source_profile_id INTEGER DEFAULT 0, data_input_id INTEGER DEFAULT 0, rrd_step INTEGER DEFAULT 0)',
				"CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', data_template_id INTEGER DEFAULT 0, local_data_id INTEGER DEFAULT 0, data_source_name TEXT DEFAULT '', data_source_type_id INTEGER DEFAULT 0, rrd_maximum TEXT DEFAULT '', rrd_minimum TEXT DEFAULT '', rrd_heartbeat INTEGER DEFAULT 0)",
				'CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, step INTEGER DEFAULT 300, heartbeat INTEGER DEFAULT 600, `default` TEXT DEFAULT \'\')',
				'CREATE TABLE data_input_data (data_template_data_id INTEGER, data_input_field_id INTEGER, t_value TEXT, value TEXT)',
				'CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, type_code TEXT)',
			),
			'db'        => array('data_source_profiles' => array(array('id' => 1))),
			'globals'   => array('struct_data_source' => array(), 'struct_data_source_item' => array('data_source_name' => array(), 'data_source_type_id' => array(), 'rrd_maximum' => array(), 'rrd_minimum' => array()), 'ignorable_hashes' => array(), 'legacy_template' => true, 'import_template_profiles' => array()),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'ds' => array(), 'items' => array(import_save_hash('08', 'b') => array('data_source_name' => 'in', 'data_source_type_id' => '1', 'rrd_maximum' => '0', 'rrd_minimum' => '0')), 'data' => ''), array(), false, 1),
			'parent'    => 'data_template',
			'children'  => array('data_template_data', 'data_template_rrd'),
			/* a successful import ends in a MySQL-only statement */
			'control'   => false,
		),
		'data query' => array(
			'call'      => 'xml_to_data_query',
			'schema'    => array(
				"CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
				"CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', snmp_query_id INTEGER DEFAULT 0, name TEXT DEFAULT '')",
			),
			'globals'   => array('fields_data_query_edit' => array('name' => array()), 'fields_data_query_item_edit' => array('name' => array())),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'graphs' => array(import_save_hash('11', 'b') => array('name' => 'Traffic', 'rrd' => '', 'sv_graph' => '', 'sv_data_source' => ''))), array(), array(), false),
			'parent'    => 'snmp_query',
			'children'  => array('snmp_query_graph'),
		),
		'GPRINT preset' => array(
			'call'      => 'xml_to_gprint_preset',
			'schema'    => array("CREATE TABLE graph_templates_gprint (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')"),
			'globals'   => array('fields_grprint_presets_edit' => array('name' => array())),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo'), array()),
			'parent'    => 'graph_templates_gprint',
			'children'  => array(),
		),
		'data source profile' => array(
			'call'      => 'xml_to_data_source_profile',
			'schema'    => array(
				"CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
				'CREATE TABLE data_source_profiles_cf (data_source_profile_id INTEGER, consolidation_function_id INTEGER, PRIMARY KEY (data_source_profile_id, consolidation_function_id))',
				"CREATE TABLE data_source_profiles_rra (id INTEGER PRIMARY KEY, data_source_profile_id INTEGER DEFAULT 0, name TEXT DEFAULT '')",
			),
			'globals'   => array('fields_profile_edit' => array('name' => array()), 'fields_profile_rra_edit' => array('name' => array()), 'import_template_profiles' => array()),
			'returns'   => array('get_hash_data_source_profile' => str_repeat('f', 32)),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'cf_items' => '1', 'items' => array('Daily' => array('name' => 'Daily'))), array(), true, 1),
			'parent'    => 'data_source_profiles',
			'children'  => array('data_source_profiles_cf', 'data_source_profiles_rra'),
		),
		'device template' => array(
			'call'      => 'xml_to_host_template',
			'schema'    => array(
				"CREATE TABLE host_template (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
				'CREATE TABLE host_template_graph (host_template_id INTEGER, graph_template_id INTEGER, PRIMARY KEY (host_template_id, graph_template_id))',
			),
			'globals'   => array('fields_host_template_edit' => array('name' => array()), 'device_classes' => null),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'graph_templates' => import_save_hash('00', 'b'), 'data_queries' => ''), array('graph_template' => array(str_repeat('b', 32) => 7)), array(), ''),
			'parent'    => 'host_template',
			'children'  => array('host_template_graph'),
		),
		'CDEF' => array(
			'call'      => 'xml_to_cdef',
			'schema'    => array(
				"CREATE TABLE cdef (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
				"CREATE TABLE cdef_items (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', cdef_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, type INTEGER DEFAULT 0, value TEXT DEFAULT '')",
			),
			'globals'   => array('fields_cdef_edit' => array('name' => array())),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'items' => array(import_save_hash('14', 'b') => array('sequence' => '1', 'type' => '4', 'value' => 'CURRENT_DATA_SOURCE'))), array()),
			'parent'    => 'cdef',
			'children'  => array('cdef_items'),
		),
		'VDEF' => array(
			'call'      => 'xml_to_vdef',
			'schema'    => array(
				"CREATE TABLE vdef (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
				"CREATE TABLE vdef_items (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', vdef_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, type INTEGER DEFAULT 0, value TEXT DEFAULT '')",
			),
			'globals'   => array(),
			'returns'   => array('preset_vdef_form_list' => array('name' => array()), 'preset_vdef_item_form_list' => array('sequence' => array(), 'type' => array(), 'value' => array())),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'items' => array(import_save_hash('19', 'b') => array('sequence' => '1', 'type' => '1', 'value' => '1'))), array()),
			'parent'    => 'vdef',
			'children'  => array('vdef_items'),
		),
		'data input method' => array(
			'call'      => 'xml_to_data_input_method',
			'slice'     => array(array('lib/import.php', 'import_is_base64_encoded')),
			'schema'    => array(
				"CREATE TABLE data_input (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
				"CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', data_input_id INTEGER DEFAULT 0, data_name TEXT DEFAULT '')",
			),
			'globals'   => array('fields_data_input_edit' => array('name' => array()), 'fields_data_input_field_edit' => array('data_name' => array()), 'fields_data_input_field_edit_1' => array(), 'ignorable_hashes' => array()),
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'fields' => array(import_save_hash('07', 'b') => array('data_name' => 'a'))), array()),
			'parent'    => 'data_input',
			'children'  => array('data_input_fields'),
		),
	);
}

function import_save_run(array $case, array $fails): array {
	$tables = array_merge(array($case['parent']), $case['children']);

	return cacti_import_export_probe(array(
		'slice'     => array_merge(array(
			array('lib/import.php', $case['call']),
			array('lib/import.php', 'parse_xml_hash'),
			array('lib/import.php', 'check_hash_type'),
			array('lib/import.php', 'check_hash_version'),
			array('lib/import.php', 'get_version_index'),
			array('lib/import.php', 'xml_character_decode'),
		), $case['slice'] ?? array()),
		'schema'     => $case['schema'],
		'db'         => $case['db'] ?? array(),
		'globals'    => array('preview_only' => false) + $case['globals'],
		'returns'    => ($case['returns'] ?? array()) + array('cacti_input_string_is_safe' => true),
		'save_fails' => $fails,
		'call'       => $case['call'],
		'arguments'  => $case['arguments'],
		'dump'       => $tables,
	));
}

function import_save_dataset(): Generator {
	foreach (import_save_cases() as $name => $case) {
		yield $name => array($case);
	}
}

test('an object whose own row is not saved fails the import and writes nothing under it', function (array $case) {
	$verdict = import_save_run($case, array($case['parent']));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeFalse();

	foreach ($case['children'] as $child) {
		expect($verdict['tables'][$child])->toBe(array(), $child . ' was written without its parent');
	}
})->with(import_save_dataset());

test('an object whose item is not saved fails the import', function (array $case) {
	$verdict = import_save_run($case, array(end($case['children'])));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeFalse();
})->with(function () {
	foreach (import_save_cases() as $name => $case) {
		/* the item rows of these tables are saved without an id, so sql_save() returns no id for them */
		if (count($case['children']) && !in_array(end($case['children']), array('host_template_graph', 'data_source_profiles_cf'), true)) {
			yield $name => array($case);
		}
	}
});

test('an object whose rows are all saved is imported', function (array $case) {
	$verdict = import_save_run($case, array());

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBeArray()
		->and($verdict['tables'][$case['parent']])->toHaveCount(1);
})->with(function () {
	foreach (import_save_cases() as $name => $case) {
		if ($case['control'] ?? true) {
			yield $name => array($case);
		}
	}
});
