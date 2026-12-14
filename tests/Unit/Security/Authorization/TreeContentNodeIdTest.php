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
 * The tree content pane reads the tree and branch ids of its node request
 * value as positive integers before the permission check, so the check and
 * the content pane look at the same item.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/**
 * Runs the tree content probe for one node request value.
 *
 * @param string $node The node request value.
 *
 * @return array The probe verdict.
 */
function tree_content_node_id_probe(string $node) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeContentNodeIdProbe.php', [$node]);
}

/**
 * Returns the regexp html_validate_tree_vars() validates a request variable with.
 *
 * @param string $name The request variable.
 *
 * @return string The regexp.
 */
function tree_content_node_id_regexp(string $name) : string {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/lib/html_tree.php');
	$start  = strpos($source, 'function html_validate_tree_vars()');

	preg_match("/'" . $name . "' => array\(.*?'regexp' => '([^']+)'/s", substr($source, $start), $match);

	return $match[1];
}

test('the tree content pane renders a tree or a branch the user may see', function () : void {
	expect(tree_content_node_id_probe('tree_anchor-7'))->toBe(['denied' => false, 'checked' => [], 'rendered' => [[7, 0]]])
		->and(tree_content_node_id_probe('tbranch-20'))->toBe(['denied' => false, 'checked' => [20], 'rendered' => [[7, 20]]]);
});

test('the tree content pane refuses a branch the tree navigation hides', function () : void {
	expect(tree_content_node_id_probe('tbranch-21'))->toBe(['denied' => true, 'checked' => [21], 'rendered' => []]);
});

test('the tree content pane refuses a node id that is not a positive integer', function (string $node) : void {
	expect(tree_content_node_id_probe($node))->toBe(['denied' => true, 'checked' => [], 'rendered' => []]);
})->with([
	'trailing text'              => ['tbranch-21x'],
	'leading space'              => ['tbranch- 21x'],
	'character replaced by space' => ['tbranch-#21x'],
	'zero'                       => ['tbranch-0'],
	'negative'                   => ['tbranch--21'],
	'missing'                    => ['tbranch'],
	'tree with trailing text'    => ['tree_anchor- 7x'],
]);

test('the tree content pane ignores a node naming neither a tree nor a branch', function () : void {
	expect(tree_content_node_id_probe('other-21'))->toBe(['denied' => false, 'checked' => [], 'rendered' => []]);
});

test('the tree view validates the whole node and thumbnails values', function () : void {
	$node       = tree_content_node_id_regexp('node');
	$thumbnails = tree_content_node_id_regexp('thumbnails');

	foreach (['tbranch-20', 'tree_anchor-7', 'tree_anchor-7_anchor', '#'] as $value) {
		expect(preg_match($node, $value))->toBe(1);
	}

	foreach (['tbranch- 21x', 'tbranch-21<x>', "tbranch-21\n"] as $value) {
		expect(preg_match($node, $value))->toBe(0);
	}

	expect(preg_match($thumbnails, 'true'))->toBe(1)
		->and(preg_match($thumbnails, 'false'))->toBe(1)
		->and(preg_match($thumbnails, 'untrue'))->toBe(0);
});
