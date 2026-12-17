<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/*
 * The tree editor's node writes run against an SQLite tree in a child process
 * (tests/fixtures/Core/TreeNodeWriteProbe.php). Deleting a node decides from the
 * stored row whether its content goes with it, and a failed item save is
 * answered with an error instead of a sort and an empty node id.
 */

function tree_node_write_probe(string ...$args) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/TreeNodeWriteProbe.php', $args);
}

test('deleting a node decides branch or leaf from the stored row', function (string $node, array $items) {
	expect(tree_node_write_probe('delete', $node)['items'])->toBe($items);
})->with([
	'a branch removes its content'                  => ['tbranch:1', [4, 10, 30]],
	'a branch tagged as a device removes content'   => ['tbranch:1_thost:5', [4, 10, 30]],
	'a branch tagged as a graph removes content'    => ['tbranch:2_tgraph:7', [1, 4, 10, 30]],
	'a device leaf leaves its branch alone'         => ['tbranch:30_thost:5', [1, 2, 3, 4, 10]],
	'a device leaf tagged as a branch stays a leaf' => ['tbranch:30', [1, 2, 3, 4, 10]],
	'a branch of another tree is left alone'        => ['tbranch:10', [1, 2, 3, 4, 10, 30]],
]);

test('a failed item save is reported instead of sorting and answering with an empty id', function (string $scenario, ?bool $returned) {
	$result = tree_node_write_probe($scenario);

	expect($result['items'])->toBe([1, 2, 3, 4, 10, 30])
		->and($result['status'])->toBe(500)
		->and($result['sorted'])->toBe([])
		->and($result['output'])->toBe('')
		->and($result['returned'])->toBe($returned);
})->with([
	'create' => ['create-fails', false],
	'copy'   => ['copy-fails', null],
]);

test('a node is not created or copied under a parent that is not a branch of the tree', function (string $scenario, string $parent) {
	$result = tree_node_write_probe($scenario, $parent);

	expect($result['items'])->toBe([1, 2, 3, 4, 10, 30])
		->and($result['status'])->toBe(404)
		->and($result['sorted'])->toBe([])
		->and($result['output'])->toBe('');
})->with([
	'create under a branch of another tree' => ['create-under', 'tbranch:10'],
	'create under a device leaf'            => ['create-under', 'tbranch:30'],
	'create under a missing item'           => ['create-under', 'tbranch:99'],
	'copy under a branch of another tree'   => ['copy-under', 'tbranch:10'],
	'copy under a device leaf'              => ['copy-under', 'tbranch:30'],
	'copy under a missing item'             => ['copy-under', 'tbranch:99'],
]);

test('a node is still saved under the tree root or a branch of the tree', function (string $scenario, string $parent) {
	// the probe's item save fails, so reaching it answers 500 rather than 404
	expect(tree_node_write_probe($scenario, $parent)['status'])->toBe(500);
})->with([
	'create under the root'   => ['create-under', 'tbranch:0'],
	'create under a branch'   => ['create-under', 'tbranch:3'],
	'copy under the root'     => ['copy-under', 'tbranch:0'],
	'copy under a branch'     => ['copy-under', 'tbranch:3'],
]);
