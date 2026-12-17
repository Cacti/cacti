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

namespace CactiAutomationTreeHeaderNodeFixture;

/*
 * A tree rule builds a chain of header nodes and then hooks the device or
 * graph below the last one. When a header cannot be saved the chain must
 * stop, otherwise the remaining headers and the leaf land at the tree root.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
foreach (['create_all_header_nodes', 'create_multi_header_node', 'create_header_node',
	'automation_execute_device_create_tree', 'automation_execute_graph_create_tree',
	'automation_string_replace'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_automation.php', $function, __NAMESPACE__);
}

function automation_function_with_pid(string $function) : string {
	return $function;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(mixed $message, bool $output = false, string $environ = '', mixed $level = '') : void {
}

function db_fetch_assoc(string $sql) : array {
	return [['id' => 1, 'name' => 'rule', 'tree_id' => 3, 'tree_item_id' => 0, 'leaf_type' => TREE_ITEM_TYPE_HOST, 'host_grouping_type' => 1]];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['header_tree_items'];
}

function db_fetch_cell_prepared(string $sql, array $params = [], string $column = '', bool $log = true) : mixed {
	return $GLOBALS['header_target'];
}

function build_matching_objects_filter(mixed $rule_id, mixed $rule_type) : string {
	return "1 = 1";
}

function get_matching_hosts(array $rule, int $rule_type, string $sql_where = '') : array {
	return [['host_id' => 7]];
}

function get_matching_graphs(array $rule, int $rule_type, string $sql_where = '') : array {
	return [['local_graph_id' => 9]];
}

function api_tree_branch_exists(mixed $tree_id, mixed $parent, string $title) : int|false {
	return $GLOBALS['header_existing'][$parent . '/' . $title] ?? false;
}

function api_tree_get_branch_id(mixed $tree_id, mixed $parent, string $title) : mixed {
	return $GLOBALS['header_existing'][$parent . '/' . $title];
}

function api_tree_item_save(mixed $id, mixed $tree_id, mixed $type, mixed $parent, string $title, mixed ...$rest) : int|false {
	$GLOBALS['header_saves'][] = [(int) $parent, $title];

	if (in_array($title, $GLOBALS['header_failing'], true)) {
		return false;
	}

	return 100 + count($GLOBALS['header_saves']);
}

function create_device_node(mixed $host_id, mixed $parent, array $rule) : int {
	$GLOBALS['header_leaves'][] = ['device', $parent];

	return 1;
}

function create_graph_node(mixed $graph_id, mixed $parent, array $rule) : int {
	$GLOBALS['header_leaves'][] = ['graph', $parent];

	return 1;
}

function header_string_item(string $title) : array {
	return ['field' => AUTOMATION_TREE_ITEM_TYPE_STRING, 'search_pattern' => $title, 'replace_pattern' => '',
		'propagate_changes' => '', 'sort_type' => 1];
}

beforeEach(function () {
	$GLOBALS['automation_tree_header_types'] = [AUTOMATION_TREE_ITEM_TYPE_STRING => 'Fixed String'];
	$GLOBALS['header_tree_items'] = [header_string_item('Region'), header_string_item('Site')];
	$GLOBALS['header_target']     = '';
	$GLOBALS['header_existing']   = [];
	$GLOBALS['header_failing']    = [];
	$GLOBALS['header_saves']      = [];
	$GLOBALS['header_leaves']     = [];
});

test('headers are chained below each other and the leaf below the last header', function () {
	automation_execute_device_create_tree(7);
	automation_execute_graph_create_tree(9);

	expect($GLOBALS['header_saves'])->toBe([[0, 'Region'], [101, 'Site'], [0, 'Region'], [103, 'Site']])
		->and($GLOBALS['header_leaves'])->toBe([['device', 102], ['graph', 104]]);
});

test('a header that cannot be saved stops the chain instead of falling back to the tree root', function () {
	$GLOBALS['header_failing'] = ['Region'];

	expect(create_all_header_nodes(7, ['id' => 1, 'tree_id' => 3, 'tree_item_id' => 0,
		'leaf_type' => TREE_ITEM_TYPE_HOST, 'host_grouping_type' => 1]))->toBeFalse()
		->and($GLOBALS['header_saves'])->toBe([[0, 'Region']]);
});

test('no device or graph is added to the tree when its headers cannot be saved', function () {
	$GLOBALS['header_failing'] = ['Region'];

	automation_execute_device_create_tree(7);
	automation_execute_graph_create_tree(9);

	expect($GLOBALS['header_leaves'])->toBe([]);
});

test('a rule without header items still hooks the leaf at the configured tree item', function () {
	$GLOBALS['header_tree_items'] = [];

	automation_execute_device_create_tree(7);

	expect($GLOBALS['header_leaves'])->toBe([['device', 0]]);
});

test('a missing replacement source yields no headers without a PHP notice', function () {
	set_error_handler(static function (int $errno, string $errstr) : bool {
		throw new \ErrorException($errstr, 0, $errno);
	});

	try {
		expect(automation_string_replace('^(.*)$', '\\1', null))->toBe([])
			->and(automation_string_replace('^r(.*)$', 'R\\1', 'router'))->toBe(['Router']);
	} finally {
		restore_error_handler();
	}
});

/*
 * Pins the current, non-atomic check-then-insert: two runs that both look
 * before either one writes each add the same header. Serialising this needs
 * a locking decision, see the report for this branch.
 */
test('two interleaved runs both add the header because the existence check is not atomic', function () {
	$rule = ['id' => 1, 'tree_id' => 3, 'host_grouping_type' => 1];

	create_header_node('Region', $rule, header_string_item('Region'), 0);
	create_header_node('Region', $rule, header_string_item('Region'), 0);

	expect($GLOBALS['header_saves'])->toBe([[0, 'Region'], [0, 'Region']]);
});
