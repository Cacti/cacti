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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * The tree view's "node" value names a tree or a tree branch. The content pane,
 * the page title and the navigation path read it with parse_tree_node(), and
 * name only what the tree navigation lists for the user.
 */

function tree_node_access_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeNodeAccessProbe.php', [json_encode($scenario, JSON_THROW_ON_ERROR)]);
}

test('a node value names a tree or a branch by a whole number', function () : void {
	$nodes = [
		'tree_anchor-7'                       => [7, 0],
		'tree_anchor-7_anchor'                => [7, 0],
		'tbranch-20'                          => [0, 20],
		'tbranch-20_anchor'                   => [0, 20],
		'tbranch-0020'                        => [0, 20],
		'tbranch-20-host-3-uid-5'             => [0, 20],
		'tbranch-20-site-1-ht-2-host-3-gt-4'  => [0, 20],
		'tbranch-20-site-1-gts-gt-4'          => [0, 20],
		'tbranch-20-dq-3-Gi0%2F1-uid-5'       => [0, 20],
	];
	$result = tree_node_access_probe(['mode' => 'parse', 'nodes' => array_keys($nodes)])['result'];

	foreach (array_keys($nodes) as $index => $node) {
		expect($result[$index])->toBe([...$nodes[$node], $node]);
	}
});

test('any other node value selects nothing', function () : void {
	$nodes  = ['tbranch', 'tbranch-abc', 'tbranch-20x', 'tbranch-0', 'tbranch-20.5', 'tree_anchor-7x', '12', null];
	$result = tree_node_access_probe(['mode' => 'parse', 'nodes' => $nodes])['result'];

	expect($result)->toBe(array_fill(0, count($nodes), [0, 0, '']));
});

test('the page filter keeps only a node value that selects a tree or a branch', function () : void {
	$nodes = ['tree_anchor-7', 'tbranch-20-host-3-uid-5', 'tbranch-abc', 'tbranch-20x', 'tree_anchor-7x', '12'];

	expect(tree_node_access_probe(['mode' => 'filter', 'nodes' => $nodes])['result'])
		->toBe(['tree_anchor-7', 'tbranch-20-host-3-uid-5', '', '', '', '']);
});

test('the page filter refuses a list where it expects one value', function (string $field) : void {
	expect(tree_node_access_probe(['mode' => 'filter', 'field' => $field, 'nodes' => [['tbranch-20']]])['result'])->toBe([false]);
})->with(['node', 'hgd']);

test('the tree path opens the tree and the branches above the node', function (?string $node, array $path) : void {
	expect(tree_node_access_probe(['mode' => 'path', 'node' => $node])['result'])->toBe($path);
})->with([
	'tree'       => ['tree_anchor-4', ['tree_anchor-4_anchor']],
	'tree link'  => ['tree_anchor-4_anchor', ['tree_anchor-4_anchor']],
	'device'     => ['tbranch-22', ['tree_anchor-4_anchor', 'tbranch-21', 'tbranch-22']],
	'unreadable' => ['tbranch-22x', []],
	'none'       => [null, []],
]);

test('a tree item is visible by the rules of the tree navigation', function () : void {
	expect(tree_node_access_probe(['mode' => 'item', 'ids' => [3, 5, 20, 21, 22, 23, 30, 31, 32, 99]])['result'])
		->toBe([false, false, false, true, true, false, true, false, true, false]);
});

test('a tree is read once per request and user to check its items', function () : void {
	$result = tree_node_access_probe(['mode' => 'item', 'ids' => [21, 21, 20, 20], 'users' => [5, 6]]);

	// user 6 may not view the tree, so only user 5 needs its branches
	expect($result['result'])->toBe([true, true, false, false, false, false, false, false])
		->and($result['reads'])->toBe(1);
});

test('a tree item is checked again after the visibility cache is reset', function () : void {
	expect(tree_node_access_probe(['mode' => 'item_after_change'])['result'])->toBe([false, true]);
});

test('the branches above a device are named once, also in a stored parent loop', function (int $id, array $names, array $path) : void {
	expect(tree_node_access_probe(['mode' => 'heading', 'id' => $id])['result'])->toBe($names)
		->and(tree_node_access_probe(['mode' => 'path', 'node' => 'tbranch-' . $id])['result'])->toBe($path);
})->with([
	'branch' => [22, ['Branch'], ['tree_anchor-4_anchor', 'tbranch-21', 'tbranch-22']],
	'loop'   => [52, ['First', 'Second'], ['tree_anchor-4_anchor', 'tbranch-51', 'tbranch-50', 'tbranch-52']],
]);

test('a branch in a stored parent loop holds nothing to view', function () : void {
	expect(tree_node_access_probe(['mode' => 'item', 'ids' => [40, 41]])['result'])->toBe([false, false]);
});

test('the page title names only a tree, branch or device the user may see', function (string $node, string $title) : void {
	expect(tree_node_access_probe(['mode' => 'title', 'node' => $node])['result'])->toBe($title);
})->with([
	'tree'              => ['tree_anchor-4', 'Tree Mode Tree'],
	'branch'            => ['tbranch-21', 'Tree Mode Tree (Branch)'],
	'device'            => ['tbranch-22', 'Tree Mode Tree (Device)'],
	'other tree'        => ['tree_anchor-1', 'Tree Mode '],
	'other tree device' => ['tbranch-3', 'Tree Mode  (Leaf)'],
	'draft tree'        => ['tree_anchor-5', 'Tree Mode '],
	'draft tree device' => ['tbranch-5', 'Tree Mode  (Leaf)'],
	'empty branch'      => ['tbranch-20', 'Tree Mode  (Leaf)'],
	'other device'      => ['tbranch-23', 'Tree Mode  (Leaf)'],
	'unreadable'        => ['tbranch-22x', 'Tree Mode '],
]);

test('the content pane names a requested device or site only if the user may view it', function (int $id, array $names) : void {
	expect(tree_node_access_probe(['mode' => 'pane_names', 'request' => ['host_id' => $id, 'site_id' => $id]])['result'])->toBe($names);
})->with([
	'allowed' => [2, ['Device', 'Site']],
	'other'   => [1, ['', '']],
]);

test('the content pane shows only a published tree and a branch the tree navigation lists', function (string $node, bool $denied, array $rendered) : void {
	expect(tree_node_access_probe(['mode' => 'content', 'node' => $node]))->toMatchArray(['denied' => $denied, 'rendered' => $rendered]);
})->with([
	'tree'              => ['tree_anchor-4', false, [[4, 0]]],
	'tree link'         => ['tree_anchor-4_anchor', false, [[4, 0]]],
	'branch'            => ['tbranch-21', false, [[4, 21]]],
	'site on a branch'  => ['tbranch-30-site-1-host-2', false, [[4, 30]]],
	'device'            => ['tbranch-22', false, [[4, 22]]],
	'other tree'        => ['tree_anchor-1', true, []],
	'draft tree'        => ['tree_anchor-5', true, []],
	'draft tree device' => ['tbranch-5', true, []],
	'empty branch'      => ['tbranch-20', true, []],
	'other device'      => ['tbranch-23', true, []],
	'unknown branch'    => ['tbranch-99', false, []],
	'word after id'     => ['tbranch-21x', false, []],
	'tree word'         => ['tree_anchor-4x', false, []],
]);

test('the content pane opens the last node again, but not a refused one', function (string $node, array $rendered) : void {
	$session = tree_node_access_probe(['mode' => 'content', 'node' => $node, 'request' => ['hgd' => 'gt:1']])['session'];

	expect(tree_node_access_probe(['mode' => 'content', 'session' => $session]))->toMatchArray(['denied' => false, 'rendered' => $rendered]);
})->with([
	'branch'       => ['tbranch-21', [[4, 21]]],
	'empty branch' => ['tbranch-20', []],
	'other tree'   => ['tree_anchor-1', []],
]);
