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

namespace CactiAutomationTreeRuleTargetFixture;

/*
 * A tree rule whose tree was deleted must not run, otherwise it writes items
 * into a graph_tree_items tree id that no longer exists. The unchanged rule
 * runners execute their rule query against SQLite.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
foreach (['automation_execute_device_create_tree', 'automation_execute_graph_create_tree'] as $function) {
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
	return $GLOBALS['tree_rule_target_pdo']->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function get_matching_hosts(array $rule, int $rule_type, string $sql_where = '') : array {
	$GLOBALS['tree_rule_target_runs'][] = (int) $rule['id'];

	return [];
}

function get_matching_graphs(array $rule, int $rule_type, string $sql_where = '') : array {
	$GLOBALS['tree_rule_target_runs'][] = (int) $rule['id'];

	return [];
}

beforeEach(function () {
	$pdo = new \PDO('sqlite::memory:');
	$pdo->exec("CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, enabled TEXT NOT NULL DEFAULT 'on')");
	$pdo->exec("CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, name TEXT, tree_id INTEGER, tree_item_id INTEGER,
		leaf_type INTEGER, host_grouping_type INTEGER, enabled TEXT)");
	$pdo->exec('INSERT INTO graph_tree (id) VALUES (1)');
	$insert = $pdo->prepare("INSERT INTO automation_tree_rules VALUES (?, ?, ?, 0, ?, 1, 'on')");

	foreach ([[1, 'kept device', 1, TREE_ITEM_TYPE_HOST], [2, 'gone device', 5, TREE_ITEM_TYPE_HOST],
		[3, 'kept graph', 1, TREE_ITEM_TYPE_GRAPH], [4, 'gone graph', 5, TREE_ITEM_TYPE_GRAPH]] as $rule) {
		$insert->execute($rule);
	}

	$GLOBALS['tree_rule_target_pdo']  = $pdo;
	$GLOBALS['tree_rule_target_runs'] = [];
});

test('device and graph tree rules only run for trees that still exist', function () {
	automation_execute_device_create_tree(7);
	automation_execute_graph_create_tree(9);

	expect($GLOBALS['tree_rule_target_runs'])->toBe([1, 3]);
});
