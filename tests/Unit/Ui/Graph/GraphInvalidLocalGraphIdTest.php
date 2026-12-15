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
 * Tests for the invalid-local_graph_id short-circuit in graph.php.
 *
 * When graph.php is loaded without a valid local_graph_id, the
 * db_fetch_row_prepared call returns false. Before the fix, line 114
 * dereferenced $graph['graph_template_id'] on a non-array, producing
 * PHP 8.x "Undefined array key" warnings. The fix adds a
 * cacti_sizeof($graph) guard that redirects with raise_message().
 *
 * These tests verify the guard exists and that the code does not
 * dereference $graph before validating it.
 */

namespace GraphInvalidLocalGraphIdTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

class PageLeft extends \Exception {
}

function __($text) {
	return $text;
}

function raise_message($message_id, ...$arguments) {
	$GLOBALS['graph_invalid_redirects'][] = $message_id;
}

function cacti_header($location) {
	$GLOBALS['graph_invalid_redirects'][] = $location;

	throw new PageLeft();
}

$graphPath = __DIR__ . '/../../../../graph.php';

test('graph.php checks cacti_sizeof($graph) before dereferencing', function () use ($graphPath) {
	$contents = file_get_contents($graphPath);

	expect($contents)->toContain("cacti_sizeof(\$graph)");
});

test('graph.php calls raise_message when graph row is empty', function () use ($graphPath) {
	$contents = file_get_contents($graphPath);

	expect($contents)->toContain("raise_message('graph_not_found'");
});

test('graph.php leaves for the graph list on an invalid graph', function ($row, $redirects) use ($graphPath) {
	$GLOBALS['graph_invalid_redirects'] = array();

	try {
		$result = \cacti_fixture_source_block($graphPath, __NAMESPACE__, '/(if \(!cacti_sizeof\(\$graph\)\) \{\n\t\traise_message\(.*?\n\t\}\n\n\t\$graph_template_id = [^\n]*)/s', array('graph' => $row));
	} catch (PageLeft $left) {
		$result = array('graph_template_id' => null);
	}

	expect($GLOBALS['graph_invalid_redirects'])->toBe($redirects)
		->and($result['graph_template_id'])->toBe($row['graph_template_id'] ?? null);
})->with(array(
	'no such graph' => array(array(), array('graph_not_found', 'graph_view.php')),
	'false'         => array(false, array('graph_not_found', 'graph_view.php')),
	'a graph'       => array(array('graph_template_id' => 3), array()),
));

test('cacti_header checks the address it redirects to', function () {
	expect(file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php'))->toMatch('/^function cacti_header\([^\n]*\n(?:(?!^\}).)*validate_redirect_url\(/ms');
});

test('graph.php does not dereference $graph before the size check', function () use ($graphPath) {
	$contents = file_get_contents($graphPath);

	// Find the db_fetch_row_prepared that populates $graph
	$fetchPos = strpos($contents, "db_fetch_row_prepared('SELECT gtg.local_graph_id, width, height, title_cache");
	expect($fetchPos)->not->toBeFalse();

	// Find the cacti_sizeof guard
	$guardPos = strpos($contents, 'cacti_sizeof($graph)', $fetchPos);
	expect($guardPos)->not->toBeFalse();

	// Find the first $graph['...'] dereference after the fetch
	$derefPos = false;
	if (preg_match('/\$graph\[\s*[\'"]/', $contents, $m, PREG_OFFSET_CAPTURE, $fetchPos)) {
		$derefPos = $m[0][1];
	}
	expect($derefPos)->not->toBeFalse();

	// The guard must come BEFORE the first dereference
	expect($guardPos)->toBeLessThan($derefPos);
});

test('graph.php exits after raise_message redirect', function () use ($graphPath) {
	$contents = file_get_contents($graphPath);

	// After the redirect header there must be an exit before any $graph usage
	expect($contents)->toMatch("/raise_message\('graph_not_found'.*?exit;/s");
});

test('the zoom view leaves for the graph list when the graph is removed meanwhile', function () use ($graphPath) {
	$GLOBALS['graph_invalid_redirects'] = array();

	try {
		\cacti_fixture_source_block($graphPath, __NAMESPACE__, '/\n\t\tarray\(get_request_var\(\'local_graph_id\'\)\)\);\n\n\t(if \(!cacti_sizeof\(\$graph\)\) \{(?:(?!\n\t\}).)*\n\t\}\n\n\t\$graph_height[^\n]*)/s', array('graph' => array()));
		$left = false;
	} catch (PageLeft $exception) {
		$left = true;
	}

	expect($left)->toBeTrue()
		->and($GLOBALS['graph_invalid_redirects'])->toBe(array('graph_not_found', 'graph_view.php'));
});