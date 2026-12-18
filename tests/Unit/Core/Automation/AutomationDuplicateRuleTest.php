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

namespace CactiAutomationDuplicateRuleFixture;

/*
 * Duplicating a graph or tree rule must not save anything for a rule that no
 * longer exists, and must not attach copied items to rule id 0 when saving
 * the new rule fails.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
foreach (['duplicate_automation_graph_rules', 'duplicate_automation_tree_rules'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_automation.php', $function, __NAMESPACE__);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(mixed $message, bool $output = false, string $environ = '', mixed $level = '') : void {
	$GLOBALS['duplicate_rule_log'][] = $message;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['duplicate_rule_row'];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	if (str_contains($sql, 'automation_match_rule_items')) {
		return [['id' => 11, 'rule_id' => 5, 'rule_type' => 1, 'sequence' => 1, 'operation' => 0,
			'field' => 'h.description', 'operator' => 1, 'pattern' => 'x']];
	}

	return [['id' => 21, 'rule_id' => 5, 'sequence' => 1, 'field' => 'h.description',
		'search_pattern' => '.*', 'replace_pattern' => '']];
}

function form_input_validate(mixed $value, string $field, string $regex, bool $allow_nulls, int $custom_message = 3) : mixed {
	return $value;
}

function sql_save(array $save, string $table) : int|false {
	$GLOBALS['duplicate_rule_saves'][] = [$table, $save['rule_id'] ?? null];

	if (in_array($table, ['automation_graph_rules', 'automation_tree_rules'], true)) {
		return $GLOBALS['duplicate_rule_new_id'];
	}

	return $GLOBALS['duplicate_rule_item_id'];
}

beforeEach(function () {
	$GLOBALS['fields_automation_graph_rules_edit1'] = ['name' => ['method' => 'textbox'], 'id' => ['method' => 'hidden_zero']];
	$GLOBALS['fields_automation_graph_rules_edit2'] = ['snmp_query_id' => ['method' => 'drop_sql']];
	$GLOBALS['fields_automation_graph_rules_edit3'] = ['graph_type_id' => ['method' => 'drop_sql']];
	$GLOBALS['fields_automation_tree_rules_edit1']  = ['name' => ['method' => 'textbox'], 'id' => ['method' => 'hidden_zero']];
	$GLOBALS['fields_automation_tree_rules_edit2']  = ['tree_id' => ['method' => 'drop_sql']];
	$GLOBALS['fields_automation_tree_rules_edit3']  = ['leaf_type' => ['method' => 'drop_array']];

	$GLOBALS['duplicate_rule_row'] = ['id' => 5, 'name' => 'Rule', 'snmp_query_id' => 1, 'graph_type_id' => 2,
		'tree_id' => 1, 'leaf_type' => 2, 'enabled' => 'on'];
	$GLOBALS['duplicate_rule_new_id'] = 42;
	$GLOBALS['duplicate_rule_saves']   = [];
	$GLOBALS['duplicate_rule_item_id'] = 99;
	$GLOBALS['duplicate_rule_log']     = [];
});

test('a rule that is copied gets its items under the new rule id', function (string $function, string $rule_table, string $item_table) {
	(__NAMESPACE__ . '\\' . $function)(5, '<rule_name> (1)');

	expect($GLOBALS['duplicate_rule_saves'])->toBe([
		[$rule_table, null],
		['automation_match_rule_items', 42],
		[$item_table, 42],
	]);
})->with([
	'graph rule' => ['duplicate_automation_graph_rules', 'automation_graph_rules', 'automation_graph_rule_items'],
	'tree rule'  => ['duplicate_automation_tree_rules', 'automation_tree_rules', 'automation_tree_rule_items'],
]);

test('a missing rule is not copied', function (string $function) {
	$GLOBALS['duplicate_rule_row'] = [];

	(__NAMESPACE__ . '\\' . $function)(5, '<rule_name> (1)');

	expect($GLOBALS['duplicate_rule_saves'])->toBe([]);
})->with(['duplicate_automation_graph_rules', 'duplicate_automation_tree_rules']);

test('items are not copied when saving the new rule fails', function (string $function, string $rule_table) {
	$GLOBALS['duplicate_rule_new_id'] = false;

	(__NAMESPACE__ . '\\' . $function)(5, '<rule_name> (1)');

	expect($GLOBALS['duplicate_rule_saves'])->toBe([[$rule_table, null]]);
})->with([
	'graph rule' => ['duplicate_automation_graph_rules', 'automation_graph_rules'],
	'tree rule'  => ['duplicate_automation_tree_rules', 'automation_tree_rules'],
]);

test('an item that cannot be copied is logged', function (string $function, string $item_table) {
	$GLOBALS['duplicate_rule_item_id'] = false;

	(__NAMESPACE__ . '\\' . $function)(5, '<rule_name> (1)');

	expect($GLOBALS['duplicate_rule_log'])->toBe([
		'WARNING: Rule[42] could not copy automation_match_rule_items item 11',
		'WARNING: Rule[42] could not copy ' . $item_table . ' item 21',
	]);
})->with([
	'graph rule' => ['duplicate_automation_graph_rules', 'automation_graph_rule_items'],
	'tree rule'  => ['duplicate_automation_tree_rules', 'automation_tree_rule_items'],
]);
