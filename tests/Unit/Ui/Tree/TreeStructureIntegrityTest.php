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

namespace CactiTreeStructureIntegrityFixture;

use TreeSqliteFixture;

/*
 * graph_tree_items is an adjacency list. api_tree_move_node() must only
 * accept a new parent in the same tree that is neither the node nor one of
 * its descendants, and the functions that walk parent links must terminate
 * on a parent cycle that is already stored. The unchanged lib functions run
 * against SQLite; the fixture's query budget turns a walk that never ends
 * into a failure.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/Helpers/TreeSqliteFixture.php';
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

TreeSqliteFixture::install(__NAMESPACE__);

$root = dirname(__DIR__, 4);

foreach (['api_tree_move_node', 'api_tree_move_allowed', 'api_tree_parse_node_data', 'api_tree_renumber_siblings', 'api_tree_sort_moved_subtree', 'api_tree_sort_branch', 'api_tree_sort_rows', 'api_tree_sort_inheriting_children', 'api_tree_get_branch_ordering', 'api_tree_delete_node', 'api_tree_delete_node_content', 'api_tree_rename_node'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_tree.php', $function, __NAMESPACE__);
}

foreach (['get_tree_path', 'grow_dropdown_tree'] as $function) {
	cacti_fixture_source_function($root . '/lib/html_tree.php', $function, __NAMESPACE__);
}

cacti_fixture_source_function($root . '/lib/auth.php', 'is_tree_branch_empty', __NAMESPACE__);

$GLOBALS['tree_integrity_request'] = [];

function input_validate_input_number(mixed $value, string $name = '') : void {
	// mirrors lib/html_validate.php, which lets an empty value through
	if (!is_numeric($value) && $value != '') {
		throw new \RuntimeException("invalid $name");
	}
}

function cacti_log(mixed $message, bool $output = false, string $environ = 'CMDPHP', mixed $level = '') : bool {
	return true;
}

function set_config_option(string $name, mixed $value, bool $remote = false) : void {
}

function isset_request_var(string $name) : bool {
	return isset($GLOBALS['tree_integrity_request'][$name]);
}

function get_request_var(string $name, mixed $default = '') : mixed {
	return $GLOBALS['tree_integrity_request'][$name] ?? $default;
}

function get_simple_graph_perms(int $user_id) : bool {
	return false;
}

function get_allowed_graphs(string $sql_where = '', mixed $sql_order = '', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $graph_id = 0) : array {
	return [];
}

function get_allowed_devices(string $sql_where = '', string $sql_order = '', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $device_id = 0) : array {
	return [];
}

beforeEach(function () {
	$_SESSION = ['sess_user_id' => 1];

	TreeSqliteFixture::reset(5000);
	TreeSqliteFixture::$pdo->exec("INSERT INTO graph_tree (id, name, sort_type) VALUES (1, 'one', 1), (2, 'two', 1)");

	// tree 1: A(1) > B(2) > C(3), D(4) at the root; tree 2: E(10)
	TreeSqliteFixture::items([
		['id' => 1, 'parent' => 0, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'A'],
		['id' => 2, 'parent' => 1, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'B'],
		['id' => 3, 'parent' => 2, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'C'],
		['id' => 4, 'parent' => 0, 'position' => 2, 'graph_tree_id' => 1, 'title' => 'D'],
		['id' => 10, 'parent' => 0, 'position' => 1, 'graph_tree_id' => 2, 'title' => 'E'],
	]);
});

afterEach(function () {
	$_SESSION = [];
});

function cycle() : void {
	// X(20) <-> Y(21), Z(22) hangs off Y; none of them reaches the root
	TreeSqliteFixture::items([
		['id' => 20, 'parent' => 21, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'X'],
		['id' => 21, 'parent' => 20, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'Y'],
		['id' => 22, 'parent' => 21, 'position' => 2, 'graph_tree_id' => 1, 'title' => 'Z'],
	]);
}

test('a new item is only added under the root or a branch of the same tree', function (string $action, string $parent, array $added) {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeParentProbe.php', [json_encode([$action, $parent])]);

	expect($result['added'])->toBe($added)
		->and($result['status'])->toBe(count($added) ? 0 : 404);
})->with([
	'create at the root'              => ['create', '#', [0]],
	'create under a branch'           => ['create', 'tbranch:4', [4]],
	'create under another tree'       => ['create', 'tbranch:10', []],
	'create under a deleted branch'   => ['create', 'tbranch:99', []],
	'create under a fractional root'  => ['create', 'tbranch:0.9', []],
	'copy under a branch'             => ['copy', 'tbranch:4', [4]],
	'copy under another tree'         => ['copy', 'tbranch:10', []],
]);

test('a copied node must be a device, graph or site that exists, whether or not the user may view it', function (string $node, array $added, int $status) {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeParentProbe.php', [json_encode(['copy', 'tbranch:1', false, 1, $node])]);

	expect($result['added'])->toBe($added)
		->and($result['status'])->toBe($status);
})->with([
	'an existing device the user may not view' => ['thost:5', [1], 0],
	'a missing device'                         => ['thost:99', [], 404],
	'an existing graph the user may not view'  => ['tgraph:7', [1], 0],
	'a missing graph'                          => ['tgraph:99', [], 404],
	'an existing site the user may not view'   => ['tsite:2', [1], 0],
	'a missing site'                           => ['tsite:99', [], 404],
	'a device with a missing graph'            => ['thost:5_tgraph:99', [], 404],
	'a device with a missing site'             => ['thost:5_tsite:99', [], 404],
	'a graph with a missing site'              => ['tgraph:7_tsite:99', [], 404],
	'an existing device and graph'             => ['thost:5_tgraph:7', [1], 0],
]);
test('Place on a Tree only adds an item to an existing tree, at its root or below one of its items', function (int $tree, int $parent, array $added) {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeParentProbe.php', [json_encode(['item_save', $parent, false, $tree])]);

	expect($result['added'])->toBe($added);
})->with([
	'the root of a tree'           => [1, 0, [0]],
	'a branch of the tree'         => [1, 4, [4]],
	'a branch of another tree'     => [1, 10, []],
	'a deleted branch'             => [1, 99, []],
	'the root of a deleted tree'   => [3, 0, []],
	'a leftover branch of a deleted tree' => [3, 20, []],
	'a device leaf of the tree'    => [1, 30, []],
	'a graph leaf of the tree'     => [1, 31, []],
	'a site leaf of the tree'      => [1, 32, []],
	'a negative branch'            => [1, -1, []],
]);

test('a failed item save is reported instead of sorting and answering with an empty id', function (string $action) {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeParentProbe.php', [json_encode([$action, 'tbranch:4', true])]);

	expect($result['added'])->toBe([])
		->and($result['status'])->toBe(500)
		->and($result['output'])->toBe('');
})->with(['create', 'copy']);

test('an invalid move is refused before any write', function (string $node, string $parent) {
	$before = TreeSqliteFixture::parents();

	api_tree_move_node(1, $node, $parent, 0);

	expect(TreeSqliteFixture::parents())->toBe($before);
})->with([
	'under its own descendant'      => ['tbranch:1', 'tbranch:3'],
	'under itself'                  => ['tbranch:2', 'tbranch:2'],
	'under an item of another tree' => ['tbranch:2', 'tbranch:10'],
	'an item of another tree'       => ['tbranch:10', 'tbranch:4'],
]);

test('a move within the same branch lands at the index jstree reports', function (int $id, int $position, array $expected) {
	// a manually ordered root of D1, B2, A3 and C4, with a gap before C4
	TreeSqliteFixture::$pdo->exec('DELETE FROM graph_tree_items WHERE graph_tree_id = 1');
	TreeSqliteFixture::items([
		['id' => 11, 'parent' => 0, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'D1'],
		['id' => 12, 'parent' => 0, 'position' => 2, 'graph_tree_id' => 1, 'title' => 'B2'],
		['id' => 13, 'parent' => 0, 'position' => 3, 'graph_tree_id' => 1, 'title' => 'A3'],
		['id' => 14, 'parent' => 0, 'position' => 5, 'graph_tree_id' => 1, 'title' => 'C4'],
	]);

	api_tree_move_node(1, 'tbranch:' . $id, '#', $position);

	expect(TreeSqliteFixture::childTitles(0))->toBe($expected)
		->and(TreeSqliteFixture::childTitles(0, 2))->toBe(['E']);
})->with([
	'down by one'      => [11, 1, ['B2', 'D1', 'A3', 'C4']],
	'down by two'      => [11, 2, ['B2', 'A3', 'D1', 'C4']],
	'to the end'       => [11, 3, ['B2', 'A3', 'C4', 'D1']],
	'up past a gap'    => [14, 1, ['D1', 'C4', 'B2', 'A3']],
	'to the top'       => [13, 0, ['A3', 'D1', 'B2', 'C4']],
]);

test('renaming a branch re-sorts a sorted level and keeps a manual one', function (int $sort_type, array $expected) {
	TreeSqliteFixture::$pdo->exec('UPDATE graph_tree SET sort_type = ' . $sort_type . ' WHERE id = 1');

	ob_start();
	api_tree_rename_node(1, 'tbranch:1', 'Z');
	$reply = json_decode(ob_get_clean(), true);

	expect($reply['result'])->toBe('true')
		->and(TreeSqliteFixture::childTitles(0))->toBe($expected);
})->with([
	'alphabetic' => [TREE_ORDERING_ALPHABETIC, ['D', 'Z']],
	'manual'     => [TREE_ORDERING_NONE, ['Z', 'D']],
]);

test('renaming a branch keeps a manually ordered mix of devices and branches in place', function (int $parent) {
	// a manual tree root, or a manual branch D(4) under it
	TreeSqliteFixture::$pdo->exec('UPDATE graph_tree_items SET sort_children_type = ' . TREE_ORDERING_NONE . ' WHERE id = 4');
	TreeSqliteFixture::$pdo->exec("INSERT INTO host (id, description) VALUES (5, 'a device'), (6, 'b device')");
	TreeSqliteFixture::items([
		['id' => 40, 'parent' => $parent, 'position' => 11, 'graph_tree_id' => 1, 'host_id' => 5],
		['id' => 41, 'parent' => $parent, 'position' => 12, 'graph_tree_id' => 1, 'title' => 'b1'],
		['id' => 42, 'parent' => $parent, 'position' => 13, 'graph_tree_id' => 1, 'host_id' => 6],
		['id' => 43, 'parent' => $parent, 'position' => 14, 'graph_tree_id' => 1, 'title' => 'b2'],
	]);

	$order = fn () => TreeSqliteFixture::$pdo->query("SELECT id FROM graph_tree_items WHERE parent = $parent AND graph_tree_id = 1 ORDER BY position, id")->fetchAll(\PDO::FETCH_COLUMN);
	$before = $order();

	ob_start();
	api_tree_rename_node(1, 'tbranch:41', 'b9');
	ob_end_clean();

	expect($order())->toBe($before);
})->with([
	'manual tree root'   => [0],
	'manual branch'      => [4],
]);

test('a valid move still reparents the branch', function () {
	api_tree_move_node(1, 'tbranch:2', 'tbranch:4', 0);

	expect(TreeSqliteFixture::parents()[2])->toBe(4);

	api_tree_move_node(1, 'tbranch:2', '#', 0);

	expect(TreeSqliteFixture::parents()[2])->toBe(0);
});

test('a move to an empty parent id is treated as the root instead of raising a TypeError', function () {
	// input_validate_input_number() accepts '', so 'tbranch:' parses to an empty leaf id
	api_tree_move_node(1, 'tbranch:2', 'tbranch:', 0);

	expect(TreeSqliteFixture::childTitles(0))->toContain('B');
});

test('moving an inheriting branch under a new parent re-sorts its children by the new ordering', function () {
	// PA(30) sorts alphabetically, PN(31) keeps manual order; M(32) inherits and holds c, b, a
	TreeSqliteFixture::items([
		['id' => 30, 'parent' => 0, 'position' => 3, 'graph_tree_id' => 1, 'title' => 'PA', 'sort_children_type' => TREE_ORDERING_ALPHABETIC],
		['id' => 31, 'parent' => 0, 'position' => 4, 'graph_tree_id' => 1, 'title' => 'PN', 'sort_children_type' => TREE_ORDERING_NONE],
		['id' => 32, 'parent' => 31, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'M', 'sort_children_type' => TREE_ORDERING_INHERIT],
		['id' => 33, 'parent' => 32, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'c'],
		['id' => 34, 'parent' => 32, 'position' => 2, 'graph_tree_id' => 1, 'title' => 'b'],
		['id' => 35, 'parent' => 32, 'position' => 3, 'graph_tree_id' => 1, 'title' => 'a'],
	]);

	api_tree_move_node(1, 'tbranch:32', 'tbranch:30', 0);

	expect(TreeSqliteFixture::parents()[32])->toBe(30)
		->and(TreeSqliteFixture::childTitles(32))->toBe(['a', 'b', 'c']);
});

test('branch ordering lookup stops on a parent cycle', function () {
	cycle();

	expect(api_tree_get_branch_ordering(22))->toBe(1);
});

test('sorting a branch stops on a parent cycle', function () {
	cycle();

	api_tree_sort_branch(22, 1);

	expect(TreeSqliteFixture::$queries)->toBeLessThan(5000);
});

test('deleting branch content stops on a parent cycle', function () {
	cycle();

	api_tree_delete_node_content(1, 20);

	expect(TreeSqliteFixture::parents())->not->toHaveKeys([21, 22]);
});

test('deleting a node decides branch or leaf from the stored row', function (string $node, array $gone, array $kept) {
	// device 5 hangs off D(4)
	TreeSqliteFixture::items([
		['id' => 30, 'parent' => 4, 'position' => 1, 'graph_tree_id' => 1, 'host_id' => 5, 'title' => ''],
	]);

	api_tree_delete_node(1, $node);

	expect(TreeSqliteFixture::parents())->not->toHaveKeys($gone)
		->and(TreeSqliteFixture::parents())->toHaveKeys($kept);
})->with([
	'a branch removes its content'                 => ['tbranch:1', [1, 2, 3], [4, 10]],
	'a branch tagged as a device removes content'  => ['tbranch:1_thost:5', [1, 2, 3], [4, 10]],
	'a branch tagged as a graph removes content'   => ['tbranch:2_tgraph:7', [2, 3], [1, 4, 10]],
	'a device leaf leaves its branch alone'        => ['tbranch:30_thost:5', [30], [1, 2, 3, 4, 10]],
	'a device leaf tagged as a branch stays a leaf' => ['tbranch:30', [30], [1, 2, 3, 4, 10]],
	'a branch of another tree is left alone'       => ['tbranch:10', [], [1, 2, 3, 4, 10]],
]);

test('the empty branch check stops on a parent cycle', function () {
	cycle();

	expect(is_tree_branch_empty(1, 20))->toBeTrue();
});

test('the tree path stops on a parent cycle', function () {
	cycle();

	$GLOBALS['tree_integrity_request'] = ['node' => 'tbranch-22'];

	expect(get_tree_path())->toContain('tbranch-21');
});

test('the branch dropdown stops on a parent cycle', function () {
	cycle();

	ob_start();
	grow_dropdown_tree(1, 20, 'parent');
	$html = ob_get_clean();

	expect($html)->toContain('Y');
});
