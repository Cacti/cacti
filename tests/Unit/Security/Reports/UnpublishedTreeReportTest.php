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
 * A report shows a tree only when the tree is published and the report owner
 * may view it. is_tree_allowed() answers the second question alone, because
 * tree management also asks it about trees that are not published.
 */

namespace UnpublishedTreeReportTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['reports_generate_html', 'expand_branch'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/reports.php', $function, __NAMESPACE__);
}

function tree_report_rows(string $sql, array $params) : array {
	$statement = $GLOBALS['tree_report_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return tree_report_rows($sql, $params)[0] ?? [];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return tree_report_rows($sql, $params);
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return array_values(tree_report_rows($sql, $params)[0] ?? [])[0] ?? false;
}

function is_tree_allowed(int $tree_id, int $user_id = 0) : bool {
	return $user_id === 7 && $tree_id !== 3;
}

function reports_tree_has_graphs(int $tree_id, int $branch_id, int $effective_user, string $search_key) : int {
	return 1;
}

function reports_expand_tree(array &$report, array $item, int $parent, int $output, bool $format_ok, string $theme = 'modern', bool $nested = false) : string {
	return '[tree ' . $item['tree_id'] . ' branch ' . $parent . ']';
}

function reports_log(mixed ...$arguments) : void {
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
	$GLOBALS['tree_report_log'][] = [$environ, $message];
}

function read_user_setting(string $name) : int {
	return 0;
}

function isrv(string $name) : bool {
	return false;
}

function grv(string $name, mixed $default = '') : mixed {
	return $default;
}

function htmle(string $text) : string {
	return $text;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

/**
 * Render a report of user 7 and return the tree parts of it.
 *
 * Tree 1 is published, tree 2 is not, and tree 3 is published but not
 * permitted. Each tree has one branch, which carries ten times the tree's id.
 *
 * @param string $cascade The "cascade to branches" option of the report items.
 * @param int    $output  Where the report goes: the preview or an email.
 *
 * @return string[] The trees and branches the report shows.
 */
function tree_report_parts(string $cascade, int $output) : array {
	$db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
	$db->exec('CREATE TABLE reports (id INTEGER, user_id INTEGER, name TEXT, cformat TEXT, font_size INTEGER, alignment INTEGER)');
	$db->exec("INSERT INTO reports VALUES (1, 7, 'Trees', '', 16, 0)");
	$db->exec('CREATE TABLE reports_items (id INTEGER, report_id INTEGER, sequence INTEGER, item_type INTEGER, local_graph_id INTEGER, tree_id INTEGER, branch_id INTEGER, tree_cascade TEXT, graph_name_regexp TEXT)');
	$db->exec('CREATE TABLE graph_tree (id INTEGER, enabled TEXT)');
	$db->exec("INSERT INTO graph_tree VALUES (1, 'on'), (2, ''), (3, 'on')");
	$db->exec('CREATE TABLE graph_tree_items (id INTEGER, graph_tree_id INTEGER, parent INTEGER, position INTEGER, host_id INTEGER, local_graph_id INTEGER)');

	foreach ([1, 2, 3, 4] as $tree) {
		$db->exec("INSERT INTO reports_items VALUES ($tree, 1, $tree, " . REPORTS_ITEM_TREE . ", 0, $tree, 0, '$cascade', '')");
		$db->exec("INSERT INTO graph_tree_items VALUES ({$tree}0, $tree, 0, 1, 0, 0)");
	}

	$GLOBALS['tree_report_db'] = $db;

	preg_match_all('/\[tree [^]]*\]/', reports_generate_html(1, $output), $parts);

	return $parts[0];
}

beforeEach(function () : void {
	$this->alignment            = $GLOBALS['alignment'] ?? null;
	$GLOBALS['alignment']       = [0 => 'left'];
	$GLOBALS['tree_report_log'] = [];
});

afterEach(function () : void {
	$GLOBALS['alignment'] = $this->alignment;
	unset($_SESSION['custom']);
});

test('a report shows the published trees its owner may view', function (int $output) : void {
	expect(tree_report_parts('', $output))->toBe(['[tree 1 branch 0]'])
		->and(tree_report_parts('on', $output))->toBe(['[tree 1 branch 0]', '[tree 1 branch 10]']);
})->with(['preview' => [REPORTS_OUTPUT_STDOUT], 'email' => [REPORTS_OUTPUT_EMAIL]]);

test('a tree left out because it is not published is logged', function () : void {
	tree_report_parts('', REPORTS_OUTPUT_EMAIL);

	// tree 2 is not published; tree 3 is withheld by permission, which is not logged
	expect($GLOBALS['tree_report_log'])->toHaveCount(1)
		->and($GLOBALS['tree_report_log'][0][0])->toBe('REPORTS')
		->and($GLOBALS['tree_report_log'][0][1])->toContain('Report 1 ')
		->and($GLOBALS['tree_report_log'][0][1])->toContain('Tree 2');
});
