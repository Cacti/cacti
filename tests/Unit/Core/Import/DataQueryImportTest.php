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
 * The probe runs the unchanged xml_to_data_query() and hash_to_friendly_name()
 * against SQLite.
 */

require_once dirname(__DIR__, 3) . '/Helpers/ImportExportProbe.php';

function data_query_import_slices(): array {
	return array(
		array('lib/import.php', 'xml_to_data_query'),
		array('lib/import.php', 'resolve_hash_to_id'),
		array('lib/import.php', 'hash_to_friendly_name'),
		array('lib/import.php', 'parse_xml_hash'),
		array('lib/import.php', 'check_hash_type'),
		array('lib/import.php', 'check_hash_version'),
		array('lib/import.php', 'xml_character_decode'),
	);
}

function data_query_import(array $graph): array {
	return cacti_import_export_probe(array(
		'slice'     => data_query_import_slices(),
		'schema'    => array(
			"CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
			"CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', snmp_query_id INTEGER DEFAULT 0, name TEXT DEFAULT '')",
			"CREATE TABLE snmp_query_graph_rrd (snmp_query_graph_id INTEGER, data_template_id INTEGER, data_template_rrd_id INTEGER, snmp_field_name TEXT, PRIMARY KEY (snmp_query_graph_id, data_template_id, data_template_rrd_id))",
			"CREATE TABLE snmp_query_graph_sv (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', snmp_query_graph_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, field_name TEXT DEFAULT '', text TEXT DEFAULT '')",
			"CREATE TABLE snmp_query_graph_rrd_sv (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', snmp_query_graph_id INTEGER DEFAULT 0, data_template_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, field_name TEXT DEFAULT '', text TEXT DEFAULT '')",
		),
		'globals'   => array('preview_only' => false, 'fields_data_query_edit' => array('name' => array()), 'fields_data_query_item_edit' => array('name' => array())),
		'call'      => 'xml_to_data_query',
		'arguments' => array(
			str_repeat('f', 32),
			array('name' => 'Interfaces', 'graphs' => array('hash_110103' . str_repeat('1', 32) => $graph + array('name' => 'Traffic', 'rrd' => array()))),
			array('data_template' => array(str_repeat('7', 32) => 4)),
			array(),
			false,
		),
		'dump'      => array('snmp_query_graph_rrd_sv'),
	));
}

function data_query_sv_data_source(string $hash, string $data_template): array {
	return array('hash_130103' . $hash => array('data_template_id' => 'hash_010103' . $data_template, 'sequence' => '1', 'field_name' => 'name', 'text' => '|query_ifName|'));
}

test('a Data Source suggested value that is skipped adds no id to the hash cache', function () {
	$verdict = data_query_import(array(
		'sv_graph'       => array(),
		'sv_data_source' => data_query_sv_data_source(str_repeat('2', 32), str_repeat('7', 32)) + data_query_sv_data_source(str_repeat('3', 32), str_repeat('8', 32)),
	));

	expect($verdict['error'])->toBeNull()
		->and(array_column($verdict['tables']['snmp_query_graph_rrd_sv'], 'hash'))->toBe(array(str_repeat('2', 32)))
		->and($verdict['result']['data_query_sv_data_source'])->toBe(array(str_repeat('2', 32) => '1'));
});

test('an empty Data Source suggested value list is reported when Graph suggested values exist', function () {
	$verdict = data_query_import(array(
		'sv_graph'       => array('hash_120103' . str_repeat('4', 32) => array('sequence' => '1', 'field_name' => 'title', 'text' => '|host_description|')),
		'sv_data_source' => array(),
	));

	expect($verdict['error'])->toBeNull()
		->and($verdict['log'])->toContain('WARNING: Suggested Values Array for Data Template Empty');
});

test('a Data Source Profile hash is shown by its name', function () {
	$verdict = cacti_import_export_probe(array(
		'slice'     => data_query_import_slices(),
		'schema'    => array("CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')"),
		'db'        => array('data_source_profiles' => array(array('id' => 1, 'hash' => str_repeat('5', 32), 'name' => 'High <Collection>'))),
		'call'      => 'hash_to_friendly_name',
		'arguments' => array('hash_200103' . str_repeat('5', 32), false),
	));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBe('High &lt;Collection&gt;');
});

test('the preview reports a new mapping, a changed Graph Template and new or changed Data Source items', function () {
	$slice = array_merge(data_query_import_slices(), array(
		array('lib/import.php', 'compare_data_query_graph'),
		array('lib/import.php', 'import_hash_value'),
		array('lib/import.php', 'import_hash_display_name'),
	));

	$schema = array(
		"CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
		"CREATE TABLE data_template (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
		"CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', data_source_name TEXT DEFAULT '')",
		"CREATE TABLE snmp_query_graph_rrd (snmp_query_graph_id INTEGER, data_template_id INTEGER, data_template_rrd_id INTEGER, snmp_field_name TEXT)",
	);

	$db = array(
		'graph_templates'      => array(array('id' => 1, 'hash' => str_repeat('a', 32), 'name' => 'Old Template'), array('id' => 2, 'hash' => str_repeat('b', 32), 'name' => 'New Template')),
		'data_template'        => array(array('id' => 3, 'hash' => str_repeat('c', 32), 'name' => 'Data')),
		'data_template_rrd'    => array(array('id' => 4, 'hash' => str_repeat('d', 32), 'data_source_name' => 'in'), array('id' => 5, 'hash' => str_repeat('e', 32), 'data_source_name' => 'out')),
		'snmp_query_graph_rrd' => array(array('snmp_query_graph_id' => 9, 'data_template_id' => 3, 'data_template_rrd_id' => 4, 'snmp_field_name' => 'ifOldIn')),
	);

	$mapping = array(
		'name'              => 'Traffic',
		'graph_template_id' => 'hash_000103' . str_repeat('b', 32),
		'rrd'               => array(
			'item_000' => array('snmp_field_name' => 'ifIn', 'data_template_id' => 'hash_010103' . str_repeat('c', 32), 'data_template_rrd_id' => 'hash_080103' . str_repeat('d', 32)),
			'item_001' => array('snmp_field_name' => 'ifOut', 'data_template_id' => 'hash_010103' . str_repeat('c', 32), 'data_template_rrd_id' => 'hash_080103' . str_repeat('e', 32)),
		),
	);

	$changed = cacti_import_export_probe(array(
		'slice'        => $slice,
		'schema'       => $schema,
		'db'           => $db,
		'globals'      => array('preview_only' => true),
		'call'         => 'compare_data_query_graph',
		'arguments'    => array($mapping, array('id' => 9, 'graph_template_id' => 1)),
		'read_globals' => array('import_debug_info'),
	));

	$new = cacti_import_export_probe(array(
		'slice'        => $slice,
		'schema'       => $schema,
		'db'           => $db,
		'globals'      => array('preview_only' => true),
		'call'         => 'compare_data_query_graph',
		'arguments'    => array($mapping, array()),
		'read_globals' => array('import_debug_info'),
	));

	expect($changed['error'])->toBeNull()
		->and($changed['result'])->toBe(3)
		->and($changed['globals']['import_debug_info']['differences'])->toBe(array(
			'Table: snmp_query_graph, Column: graph_template_id, New Value: New Template, Old Value: Old Template',
			'Table: snmp_query_graph_rrd, Column: snmp_field_name, New Value: ifIn, Old Value: ifOldIn',
			'New Graph Template Mapping Data Source: out, Mapping: Traffic, SNMP Field: ifOut',
		))
		->and($new['error'])->toBeNull()
		->and($new['result'])->toBe(1)
		->and($new['globals']['import_debug_info']['differences'])->toBe(array('New Graph Template Mapping: Traffic, Graph Template: New Template'));
});
