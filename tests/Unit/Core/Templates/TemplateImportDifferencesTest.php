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

require_once __DIR__ . '/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 4) . '/lib/import.php';
require_once dirname(__DIR__, 4) . '/lib/xml.php';
require_once dirname(__DIR__, 4) . '/lib/utility.php';

/** The importer records the data collector field mappings with MySQL's NOW(). */
class TemplatePreviewPDO extends TemplateExchangePDO {
	public function prepare(string $query, array $options = []) : PDOStatement|false {
		return parent::prepare(str_replace('NOW()', "datetime('now')", $query), $options);
	}
}

function preview_hash(string $type, string $hash) : string {
	return 'hash_' . get_hash_version($type) . str_repeat($hash, 32);
}

beforeEach(function () {
	global $fields_data_query_edit, $fields_data_query_item_edit, $struct_data_source, $struct_data_source_item;

	$this->conn           = new TemplatePreviewPDO();
	$this->import_globals = template_exchange_wire($this->conn, ['preview_only', 'import_messages', 'import_debug_info', 'ignorable_hashes', 'legacy_template']);

	$GLOBALS['preview_only']      = false;
	$GLOBALS['import_messages']   = [];
	$GLOBALS['import_debug_info'] = [];
	$GLOBALS['ignorable_hashes']  = [];
	$GLOBALS['legacy_template']   = false;

	template_exchange_table($this->conn, 'snmp_query', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_data_query_edit);
	template_exchange_table($this->conn, 'snmp_query_graph', ['id INTEGER PRIMARY KEY', 'hash TEXT', 'snmp_query_id INTEGER'], $fields_data_query_item_edit);
	template_exchange_table($this->conn, 'data_template_data', ['id INTEGER PRIMARY KEY', 'data_template_id INTEGER',
		'local_data_id INTEGER DEFAULT 0', 'data_source_profile_id INTEGER', 'rrd_step INTEGER', 'data_input_id INTEGER'], $struct_data_source);

	foreach ([
		'graph_templates (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)',
		'data_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)',
		'data_template_rrd (id INTEGER PRIMARY KEY, hash TEXT, data_source_name TEXT, data_template_id INTEGER, local_data_id INTEGER, data_input_field_id INTEGER)',
		'data_source_profiles (id INTEGER PRIMARY KEY, step INTEGER, heartbeat INTEGER, `default` TEXT)',
		'snmp_query_graph_sv (id INTEGER PRIMARY KEY, hash TEXT, snmp_query_graph_id INTEGER, sequence INTEGER, field_name TEXT, text TEXT)',
		'snmp_query_graph_rrd_sv (id INTEGER PRIMARY KEY, hash TEXT, snmp_query_graph_id INTEGER, data_template_id INTEGER, sequence INTEGER, field_name TEXT, text TEXT)',
		'snmp_query_graph_rrd (snmp_query_graph_id INTEGER, data_template_id INTEGER, data_template_rrd_id INTEGER, snmp_field_name TEXT)',
		'data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, type_code TEXT, data_name TEXT)',
		'data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT,
			data_template_id INTEGER, local_data_id INTEGER, host_id INTEGER, PRIMARY KEY (data_input_field_id, data_template_data_id))',
		'graph_templates_item (id INTEGER PRIMARY KEY, task_item_id INTEGER, local_graph_id INTEGER)',
		'poller_data_template_field_mappings (data_template_id INTEGER, data_name TEXT, data_source_names TEXT, last_updated TEXT)',
	] as $table) {
		$this->conn->exec("CREATE TABLE $table");
	}
});

afterEach(function () {
	template_exchange_restore($this->import_globals);
});

test('a Data Query preview lists new mappings, sources and suggested values', function () {
	$this->conn->exec("INSERT INTO graph_templates VALUES (1, '" . str_repeat('a', 32) . "', 'Old Template'), (2, '" . str_repeat('b', 32) . "', 'New <Template>');
		INSERT INTO data_template VALUES (3, '" . str_repeat('c', 32) . "', 'Data');
		INSERT INTO data_template_rrd (id, hash, data_source_name) VALUES (4, '" . str_repeat('d', 32) . "', 'in'), (5, '" . str_repeat('e', 32) . "', 'out');
		INSERT INTO snmp_query (id, hash, name) VALUES (6, '" . str_repeat('1', 32) . "', 'Interfaces');
		INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (9, '" . str_repeat('2', 32) . "', 6, 'Traffic', 1);
		INSERT INTO snmp_query_graph_rrd VALUES (9, 3, 4, 'ifOldIn')");

	$item = fn (string $source, string $field) => [
		'data_template_id' => preview_hash('data_template', 'c'), 'data_template_rrd_id' => preview_hash('data_template_item', $source), 'snmp_field_name' => $field,
	];
	$value  = ['sequence' => '1', 'field_name' => 'title', 'text' => '|host_description|'];
	$mapping = fn (string $name, array $extra = []) => array_merge([
		'name' => $name, 'graph_template_id' => preview_hash('graph_template', 'b'), 'rrd' => [], 'sv_graph' => [], 'sv_data_source' => [],
	], $extra);
	$xml = ['name' => 'Interfaces', 'graphs' => [
		preview_hash('data_query_graph', '2') => $mapping('Traffic', [
			'rrd'            => [$item('d', 'ifIn'), $item('e', 'ifOut')],
			'sv_graph'       => [preview_hash('data_query_sv_graph', '3') => $value],
			'sv_data_source' => [preview_hash('data_query_sv_data_source', '4') => $value + ['data_template_id' => preview_hash('data_template', 'c')]],
		]),
		preview_hash('data_query_graph', '5') => $mapping('Errors'),
	]];
	$cache = [];
	$files = [];

	$GLOBALS['preview_only'] = true;

	xml_to_data_query(str_repeat('1', 32), $xml, $cache, $files);

	expect($GLOBALS['import_debug_info']['type'])->toBe('updated')
		->and($GLOBALS['import_debug_info']['differences'])->toBe([
			'Table: snmp_query_graph, Column: graph_template_id, New Value: New &lt;Template&gt;, Old Value: Old Template',
			'Table: snmp_query_graph_rrd, Column: snmp_field_name, New Value: ifIn, Old Value: ifOldIn',
			'New Graph Template Mapping Data Source: out, Mapping: Traffic, SNMP Field: ifOut',
			'New Graph Suggested Value, Mapping: Traffic, Field: title, Text: |host_description|',
			'New Data Source Suggested Value, Mapping: Traffic, Field: title, Text: |host_description|',
			'New Graph Template Mapping: Errors, Graph Template: New &lt;Template&gt;',
		]);
});

test('a Data Query preview escapes a reference that is not a hash', function () {
	$this->conn->exec("INSERT INTO snmp_query (id, hash, name) VALUES (6, '" . str_repeat('1', 32) . "', 'Interfaces')");

	$xml = ['name' => 'Interfaces', 'graphs' => [
		preview_hash('data_query_graph', '5') => ['name' => 'Errors', 'graph_template_id' => '<b>not a hash</b>', 'rrd' => [], 'sv_graph' => [], 'sv_data_source' => []],
	]];
	$cache = [];
	$files = [];

	$GLOBALS['preview_only'] = true;

	xml_to_data_query(str_repeat('1', 32), $xml, $cache, $files);

	expect($GLOBALS['import_debug_info']['differences'])->toBe([
		'New Graph Template Mapping: Errors, Graph Template: &lt;b&gt;not a hash&lt;/b&gt;',
	]);
});

test('a Data Template import keeps only fields of its Data Input Method', function () {
	$this->conn->exec("INSERT INTO data_source_profiles VALUES (1, 300, 600, 'on');
		INSERT INTO data_input_fields VALUES (10, 1, '', 'old'), (20, 2, '', 'current'), (21, 2, '', 'second');
		INSERT INTO data_template VALUES (3, '" . str_repeat('c', 32) . "', 'Data');
		INSERT INTO data_template_data (id, data_template_id, local_data_id, data_input_id, data_source_profile_id, rrd_step) VALUES (30, 3, 0, 2, 1, 300);
		INSERT INTO data_input_data VALUES (10, 30, '', 'stale', 3, 0, 0), (21, 30, '', 'kept', 3, 0, 0)");

	$field = fn (string $hash, string $value) => ['data_input_field_id' => preview_hash('data_input_field', $hash), 't_value' => '', 'value' => $value];
	$xml   = ['name' => 'Data', 'ds' => ['data_input_id' => preview_hash('data_input_method', '8')], 'data' => [$field('6', 'old method'), $field('7', 'imported')]];
	$cache = ['data_input_method' => [str_repeat('8', 32) => 2], 'data_input_field' => [str_repeat('6', 32) => 10, str_repeat('7', 32) => 20]];

	xml_to_data_template(str_repeat('c', 32), $xml, $cache, false, 1);

	expect($this->conn->query('SELECT data_input_field_id, value FROM data_input_data WHERE data_template_data_id = 30 ORDER BY data_input_field_id')->fetchAll(PDO::FETCH_NUM))
		->toEqual([[20, 'imported'], [21, 'kept']]);
});

test('a Data Template import that names an unknown Data Input Method removes no input data', function () {
	$this->conn->exec("INSERT INTO data_source_profiles VALUES (1, 300, 600, 'on');
		INSERT INTO data_input_fields VALUES (20, 2, '', 'current'), (21, 2, '', 'second');
		INSERT INTO data_template VALUES (3, '" . str_repeat('c', 32) . "', 'Data');
		INSERT INTO data_template_data (id, data_template_id, local_data_id, data_input_id, data_source_profile_id, rrd_step) VALUES (30, 3, 0, 2, 1, 300);
		INSERT INTO data_input_data VALUES (20, 30, '', 'old', 3, 0, 0), (21, 30, '', 'kept', 3, 0, 0)");

	$xml   = ['name' => 'Data', 'ds' => ['data_input_id' => preview_hash('data_input_method', '9')],
		'data' => [['data_input_field_id' => preview_hash('data_input_field', '7'), 't_value' => '', 'value' => 'imported']]];
	$cache = ['data_input_field' => [str_repeat('7', 32) => 20]];

	xml_to_data_template(str_repeat('c', 32), $xml, $cache, false, 1);

	expect($this->conn->query('SELECT data_input_field_id, value FROM data_input_data WHERE data_template_data_id = 30 ORDER BY data_input_field_id')->fetchAll(PDO::FETCH_NUM))
		->toEqual([[20, 'imported'], [21, 'kept']]);
});
