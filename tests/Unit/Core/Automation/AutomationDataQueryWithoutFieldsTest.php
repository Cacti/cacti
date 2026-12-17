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

namespace CactiAutomationDataQueryWithoutFieldsFixture;

/*
 * A Data Query whose XML has no <fields> element must still render a graph
 * rule's matching objects and its rule item editor, without a PHP warning
 * or a TypeError. A Data Query with fields keeps its input columns.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
cacti_fixture_source_function($root . '/lib/api_automation.php', 'display_new_graphs', __NAMESPACE__);
cacti_fixture_source_function($root . '/lib/api_automation.php', 'display_invalid_rule_items', __NAMESPACE__);

class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return '';
	}
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function __(string $text, mixed ...$args) : string {
	return $args ? vsprintf($text, $args) : $text;
}

function __esc(string $text, mixed ...$args) : string {
	return __($text, ...$args);
}

function get_request_var(string $name, mixed $default = '') : mixed {
	return ['rows' => '-1', 'page' => '1', 'filter' => ''][$name] ?? $default;
}

function get_filter_request_var(string $name, mixed ...$args) : mixed {
	return get_request_var($name);
}

function isset_request_var(string $name) : bool {
	return false;
}

function set_request_var(string $name, mixed $value) : void {
}

function unset_request_var(string $name) : void {
}

function validate_store_request_vars(mixed ...$args) : void {
}

function html_escape_request_var(string $name) : string {
	return '';
}

function html_escape(mixed $value) : string {
	return htmlspecialchars((string) $value);
}

function read_config_option(string $name) : mixed {
	return 30;
}

function array_rekey(mixed $array, string $key, mixed $value) : array {
	$result = [];

	foreach ((array) $array as $row) {
		$result[$row[$key]] = is_array($value) ? $row : $row[$value];
	}

	return $result;
}

function get_created_graphs(array $rule) : array {
	$GLOBALS['dq_without_fields_queries']++;

	return [];
}

/* the rule types whose items do not form a valid condition */
function automation_rule_valid(mixed $rule_id, int $rule_type) : bool {
	return !in_array($rule_type, $GLOBALS['dq_invalid_rule_types'], true);
}

function get_data_query_array(mixed $snmp_query_id) : array {
	return $GLOBALS['dq_without_fields_xml'];
}

function get_field_names(mixed $snmp_query_id) : array {
	return array_map(fn ($name) => ['field_name' => $name], array_keys($GLOBALS['dq_without_fields_xml']['fields'] ?? []));
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['id' => 1, 'name' => 'No Fields', 'xml_path' => ''];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return 0;
}

function db_fetch_cell(string $sql, mixed ...$args) : mixed {
	$GLOBALS['dq_without_fields_queries']++;

	return 0;
}

function db_fetch_assoc(string $sql, mixed ...$args) : array {
	$GLOBALS['dq_without_fields_queries']++;

	return [];
}

function build_data_query_sql(array $rule) : string {
	return 'SELECT 1';
}

function build_sort_order(mixed ...$args) : string {
	return '';
}

function build_rule_item_filter(mixed ...$args) : string {
	return '';
}

function build_graph_object_sql_having(mixed ...$args) : string {
	return '';
}

function display_tooltip(string $text) : string {
	return '';
}

function html_nav_bar(mixed ...$args) : string {
	return '';
}

function html_start_box(mixed ...$args) : void {
}

function html_end_box(mixed ...$args) : void {
}

function html_header(array $display_text, mixed ...$args) : void {
	$GLOBALS['dq_without_fields_header'] = $display_text;
}

function form_alternate_row(mixed ...$args) : void {
}

function form_selectable_cell(mixed ...$args) : void {
}

function filter_value(mixed $value, mixed ...$args) : string {
	return (string) $value;
}

function get_colored_device_status(mixed ...$args) : string {
	return '';
}

function dq_with_fields() : array {
	return ['name' => 'With Fields', 'index_order_type' => 'numeric', 'fields' => [
		'ifIndex'    => ['name' => 'Index', 'direction' => 'input'],
		'ifName'     => ['name' => 'Name', 'direction' => 'input-output'],
		'ifInOctets' => ['name' => 'In', 'direction' => 'output'],
	]];
}

function dq_render() : string {
	$GLOBALS['item_rows'] = [];
	$GLOBALS['config']    = [];

	set_error_handler(static function (int $errno, string $errstr) : bool {
		throw new \ErrorException($errstr, 0, $errno);
	});

	ob_start();

	try {
		display_new_graphs(['id' => 1, 'snmp_query_id' => 9, 'graph_type_id' => 1], 'automation_graph_rules.php?action=edit&id=1');
	} finally {
		$html = ob_get_clean();
		restore_error_handler();
	}

	return $html;
}

function dq_item_editor(array $initial) : array {
	set_error_handler(static function (int $errno, string $errstr) : bool {
		throw new \ErrorException($errstr, 0, $errno);
	});

	try {
		return cacti_fixture_source_block(
			dirname(__DIR__, 4) . '/lib/api_automation.php',
			__NAMESPACE__,
			"/(\t\t\t\\\$xml_array = get_data_query_array\(\\\$automation_rule\['snmp_query_id'\]\);\n.*?\t\t\t\t\\\$_fields_rule_item_edit\['field'\]\['array'\] = \\\$fields;\n\t\t\t\}\n)/s",
			['automation_rule' => ['snmp_query_id' => 9], '_fields_rule_item_edit' => ['field' => ['array' => $initial]]]
		);
	} finally {
		restore_error_handler();
	}
}

beforeEach(function () {
	$GLOBALS['dq_without_fields_xml']    = ['name' => 'No Fields', 'index_order_type' => 'numeric'];
	$GLOBALS['dq_without_fields_header'] = null;
	$GLOBALS['dq_without_fields_queries'] = 0;
	$GLOBALS['dq_invalid_rule_types']     = [];
});

test('a Data Query with fields shows its input columns after the device columns', function () {
	$GLOBALS['dq_without_fields_xml'] = dq_with_fields();

	expect(dq_render())->toContain('There are no Objects that match this rule.')
		->and($GLOBALS['dq_without_fields_header'])->toBe(['Hostname', ['display' => 'Device Status', 'align' => 'center'], 'Index', 'Name']);
});

test('the graph rule item editor lists the input fields of a Data Query', function () {
	$GLOBALS['dq_without_fields_xml'] = dq_with_fields();

	expect(dq_item_editor(['untouched'])['_fields_rule_item_edit']['field']['array'])
		->toBe(['ifIndex' => 'ifIndex - Index', 'ifName' => 'ifName - Name']);
});

test('a Data Query without fields renders no matching objects', function () {
	expect(dq_render())->toContain('There are no Objects that match this rule.')
		->and($GLOBALS['dq_without_fields_header'])->toBe(['Hostname', ['display' => 'Device Status', 'align' => 'center']]);
});

test('the graph rule item editor lists no fields for a Data Query without fields', function () {
	$vars = dq_item_editor([]);

	expect($vars['fields'])->toBe([])
		->and($vars['_fields_rule_item_edit']['field']['array'])->toBe([]);
});

test('a rule whose device or Data Query items do not form a valid condition shows an error and runs no query', function (int $rule_type) {
	$GLOBALS['dq_without_fields_xml'] = dq_with_fields();
	$GLOBALS['dq_invalid_rule_types'] = [$rule_type];

	expect(dq_render())->toContain('This rule\'s items do not form a valid condition, so the rule matches nothing.')
		->not->toContain('There are no Objects that match this rule.')
		->and($GLOBALS['dq_without_fields_queries'])->toBe(0);
})->with([
	'device match' => [AUTOMATION_RULE_TYPE_GRAPH_MATCH],
	'Data Query filter' => [AUTOMATION_RULE_TYPE_GRAPH_ACTION],
]);
