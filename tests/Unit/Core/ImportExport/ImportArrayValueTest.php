<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Issue #9223: an XML element with child elements parses to an array, and the
 * xml_to_*() importers handed it to preg_match() and other string-only calls.
 */

namespace CactiImportArrayValueFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_sizeof(mixed $array) : int {
	return is_array($array) ? count($array) : 0;
}

function cacti_count(mixed $array) : int {
	return cacti_sizeof($array);
}

function cacti_log(mixed ...$args) : bool {
	return true;
}

function db_fetch_cell(mixed ...$args) : string {
	return '';
}

function db_fetch_cell_prepared(mixed ...$args) : string {
	return '';
}

function db_fetch_row_prepared(mixed ...$args) : array {
	return [];
}

function db_fetch_assoc_prepared(mixed ...$args) : array {
	return [];
}

function db_execute(mixed ...$args) : bool {
	return true;
}

function db_execute_prepared(mixed ...$args) : bool {
	return true;
}

function sql_save(array $save, string $table, mixed ...$args) : int {
	$GLOBALS['import_saved'][$table] = $save;

	return 7;
}

function compare_data(mixed ...$args) : int {
	return 0;
}

function parse_xml_hash(string $hash) : array {
	return ['type' => 'x', 'version' => '1.3.0', 'hash' => substr($hash, -32)];
}

function resolve_hash_to_id(mixed ...$args) : int {
	return 5;
}

function update_replication_crc(mixed ...$args) : void {
}

function get_hash_data_source_profile(int $id) : string {
	return 'profile';
}

function cacti_input_string_is_safe(string $input) : bool {
	return true;
}

function generate_data_input_field_sequences(string $input, int $id) : void {
}

function graph_template_input_column_is_allowed(mixed $column) : bool {
	return $column === 'color_id';
}

foreach ([
	'xml_to_graph_template', 'xml_to_data_template', 'xml_to_data_query', 'xml_to_gprint_preset',
	'xml_to_data_source_profile', 'xml_to_host_template', 'xml_to_cdef', 'xml_to_vdef',
	'xml_to_data_input_method', 'xml_character_decode', 'import_is_base64_encoded',
	'import_validate_data_source_item'
] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/import.php', $function, __NAMESPACE__);
}

// What xml2array() returns for <field><child>1</child></field>.
const NESTED = ['child' => '1'];

const ITEM = 'hash_000000aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function nested(string ...$fields) : array {
	return array_fill_keys($fields, NESTED);
}

/**
 * Run one importer as a real (non preview) import and return the saved rows.
 */
function import_saved(string $function, array $xml, mixed ...$extra) : array {
	$fields = array_fill_keys(['name', 'description', 'xml_path', 'value', 'step', 'input_string', 'column_name'], []);

	foreach ([
		'struct_graph', 'struct_graph_item', 'struct_data_source', 'struct_data_source_item',
		'fields_graph_template_input_edit', 'fields_data_query_edit', 'fields_data_query_item_edit',
		'fields_grprint_presets_edit', 'fields_profile_edit', 'fields_profile_rra_edit',
		'fields_host_template_edit', 'fields_cdef_edit', 'fields_data_input_edit',
		'fields_data_input_field_edit'
	] as $global) {
		$GLOBALS[$global] = $fields;
	}

	$GLOBALS['fields_data_input_field_edit_1'] = [];
	$GLOBALS['ignorable_hashes']               = [];
	$GLOBALS['import_debug_info']              = [];
	$GLOBALS['import_saved']                   = [];
	$GLOBALS['preview_only']                   = false;
	$GLOBALS['legacy_template']                = false;

	$cache = [];
	$xml += ['name' => 'Template'];

	expect(__NAMESPACE__ . '\\' . $function)->toBeCallable();
	expect((__NAMESPACE__ . '\\' . $function)(str_repeat('b', 32), $xml, $cache, ...$extra))->toBeArray();

	return $GLOBALS['import_saved'];
}

/**
 * No nested value may reach a saved row.
 */
function expect_scalar_rows(array $saved) : void {
	expect($saved)->not->toBeEmpty();

	foreach ($saved as $row) {
		expect(array_filter($row, 'is_array'))->toBe([]);
	}
}

test('a data query import reads a nested element as absent or empty (#9223)', function () {
	$files = [];
	$sv    = ['sequence' => '1', 'field_name' => 'title', 'text' => NESTED, 'data_template_id' => ITEM];

	$saved = import_saved('xml_to_data_query', nested('description', 'xml_path') + ['graphs' => [ITEM => nested('name') + [
		'rrd'            => [],
		'sv_graph'       => [ITEM => $sv],
		'sv_data_source' => [ITEM => $sv]
	]]], $files);

	expect_scalar_rows($saved);
	expect($saved['snmp_query'])->not->toHaveKeys(['description', 'xml_path']);
	expect($saved['snmp_query_graph'])->not->toHaveKey('name');
	expect($saved['snmp_query_graph_sv']['text'])->toBe('');
	expect($saved['snmp_query_graph_rrd_sv']['text'])->toBe('');
	expect($files)->toBe([]);
});

test('a graph template import skips nested elements (#9223)', function () {
	expect_scalar_rows(import_saved('xml_to_graph_template', [
		'graph'  => nested('description'),
		'items'  => [ITEM => nested('value')],
		'inputs' => [ITEM => nested('description') + ['column_name' => 'color_id', 'items' => '']]
	], '1.3.0'));
});

test('a graph template input with a nested column name is refused, not fatal (#9223)', function () {
	$xml   = ['inputs' => [ITEM => nested('column_name') + ['items' => '']]];
	$cache = [];

	expect(xml_to_graph_template(str_repeat('b', 32), $xml, $cache, '1.3.0'))->toBeFalse();
});

test('a data template import skips nested elements (#9223)', function () {
	$saved = import_saved('xml_to_data_template', [
		'ds'    => nested('description'),
		'items' => [ITEM => nested('value')],
		'data'  => [['data_input_field_id' => ITEM, 't_value' => '', 'value' => NESTED]]
	], true, 1);

	expect_scalar_rows($saved);
	expect($saved['data_input_data']['value'])->toBe('');
});

test('a data template import saves an empty t_value for a nested one (#9223)', function () {
	$saved = import_saved('xml_to_data_template', [
		'ds'    => nested('t_description'),
		'items' => [ITEM => nested('t_value')],
		'data'  => [['data_input_field_id' => ITEM, 't_value' => NESTED, 'value' => 'x']]
	], true, 1);

	expect_scalar_rows($saved);
	expect($saved['data_input_data']['t_value'])->toBe('');
	expect($saved['data_input_data']['value'])->toBe('x');
});

test('a data input method import skips nested elements (#9223)', function () {
	expect_scalar_rows(import_saved('xml_to_data_input_method', nested('description', 'input_string') + [
		'fields' => [ITEM => nested('description')]
	]));
});

test('the preset, profile and device template imports skip nested elements (#9223)', function (string $function, array $xml, array $extra) {
	expect_scalar_rows(import_saved($function, nested('description') + $xml, ...$extra));
})->with([
	'gprint preset'       => ['xml_to_gprint_preset', [], []],
	'data source profile' => ['xml_to_data_source_profile', ['cf_items' => '', 'items' => ['rra' => nested('step')]], [true, 1]],
	'device template'     => ['xml_to_host_template', ['graph_templates' => '', 'data_queries' => ''], [[]]],
	'cdef'                => ['xml_to_cdef', ['items' => [ITEM => nested('value') + ['type' => '4']]], []],
	'vdef'                => ['xml_to_vdef', ['items' => [ITEM => nested('value')]], []],
]);
