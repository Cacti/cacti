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
