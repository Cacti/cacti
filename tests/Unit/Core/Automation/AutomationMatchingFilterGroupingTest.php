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

namespace CactiAutomationMatchingFilterGroupingFixture;

/*
 * A rule whose matching items contain OR must stay grouped, otherwise the OR
 * escapes the graph join, the single-graph restriction and the page filters.
 * The unchanged production SQL runs against SQLite.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
cacti_fixture_source_function($root . '/lib/api_automation.php', 'get_matching_graphs', __NAMESPACE__);

function automation_function_with_pid(string $function) : string {
	return $function;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(mixed $message, bool $output = false, string $environ = '', mixed $level = '') : void {
}

function db_fetch_assoc(string $sql, bool $log = true) : array {
	return $GLOBALS['matching_filter_pdo']->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_qstr(string $value) : string {
	return $GLOBALS['matching_filter_pdo']->quote($value);
}

function get_request_var(string $name) : mixed {
	return $GLOBALS['matching_filter_request'][$name] ?? '';
}

function isempty_request_var(string $name) : bool {
	return empty($GLOBALS['matching_filter_request'][$name]);
}

/* the items below form a valid condition */
function automation_rule_valid(mixed $rule_id, mixed $rule_type) : bool {
	return true;
}

/* The rule items "h.id = 1 OR h.id = 2" as build_rule_item_filter() emits them */
function build_matching_objects_filter(mixed $rule_id, mixed $rule_type) : string {
	return '  h.id = 1 OR h.id = 2';
}

const GRAPH_FROM = 'FROM graph_local AS gl
	INNER JOIN graph_templates_graph AS gtg
	ON gl.id=gtg.local_graph_id
	LEFT JOIN graph_templates AS gt
	ON gl.graph_template_id=gt.id
	LEFT JOIN host AS h
	ON gl.host_id=h.id
	LEFT JOIN host_template AS ht
	ON h.host_template_id=ht.id ';

beforeEach(function () {
	$pdo = new \PDO('sqlite::memory:');
	$pdo->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, description TEXT, disabled TEXT, status INTEGER, host_template_id INTEGER)');
	$pdo->exec('CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)');
	$pdo->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)');
	$pdo->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER)');
	$pdo->exec('CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_id INTEGER, graph_template_id INTEGER,
		height INTEGER, width INTEGER, title_cache TEXT)');

	$host  = $pdo->prepare("INSERT INTO host VALUES (?, ?, ?, '', 3, 0)");
	$local = $pdo->prepare('INSERT INTO graph_local VALUES (?, ?, 0)');
	$graph = $pdo->prepare('INSERT INTO graph_templates_graph VALUES (?, ?, 0, 100, 100, ?)');

	foreach ([1, 2, 3] as $id) {
		$host->execute([$id, "h$id", "device $id"]);
		$local->execute([$id, $id]);
		$graph->execute([$id, $id, "graph $id"]);
	}

	$GLOBALS['matching_filter_pdo']     = $pdo;
	$GLOBALS['matching_filter_request'] = [];
});

test('get_matching_graphs keeps an OR rule inside the graph and caller restrictions', function () {
	$graphs = get_matching_graphs(['id' => 1], AUTOMATION_RULE_TYPE_TREE_MATCH, 'gl.id=2');

	expect(array_column($graphs, 'local_graph_id'))->toBe([2]);
});

test('get_matching_graphs returns each matching graph once without a caller restriction', function () {
	$graphs = get_matching_graphs(['id' => 1], AUTOMATION_RULE_TYPE_TREE_MATCH);

	$ids = array_column($graphs, 'local_graph_id');
	sort($ids);

	expect($ids)->toBe([1, 2]);
});

test('display_matching_graphs keeps an OR rule inside the device filter', function () {
	$root = dirname(__DIR__, 4);

	$GLOBALS['matching_filter_request'] = ['filter' => '', 'host_id' => '1', 'template_id' => '-1'];

	$vars = cacti_fixture_source_block(
		$root . '/lib/api_automation.php',
		__NAMESPACE__,
		"/(\/\* form the 'where' clause for our main sql query \*\/\n\tif \(get_request_var\('filter'\) != ''\) \{\n\t\t\\\$sql_where = 'WHERE \(\n\t\t\tgtg\.title_cache.*?build_matching_objects_filter\([^\n]*\n)/s",
		['rule' => ['id' => 1], 'rule_type' => AUTOMATION_RULE_TYPE_GRAPH_MATCH]
	);

	$rows = db_fetch_assoc('SELECT gl.id ' . GRAPH_FROM . $vars['sql_where'] . ' ORDER BY gl.id');

	expect(array_map('intval', array_column($rows, 'id')))->toBe([1]);
});
