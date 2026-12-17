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
 * api_tree_create_node(), api_tree_delete_node() and api_tree_rename_node()
 * validated only that tree_id was a positive number, so any authenticated user
 * could create, delete, or rename nodes in another user's tree (IDOR). Each now
 * rejects an out-of-range tree_id and then checks is_tree_allowed($tree_id),
 * bailing out before any write when the caller may not touch the tree.
 */

$src = file_get_contents(dirname(__DIR__, 4) . '/lib/api_tree.php');
expect($src)->toBeString();

function _tree_fn_body(string $src, string $fn) : string {
	$start = strpos($src, "function $fn(");
	expect($start)->not->toBeFalse();
	$end = strpos($src, "\nfunction ", $start + 1);

	return substr($src, $start, ($end === false ? strlen($src) : $end) - $start);
}

// the first statement that writes tree data in each function
dataset('tree writers', [
	'api_tree_create_node' => ['api_tree_create_node', 'return false;', 'sql_save('],
	'api_tree_delete_node' => ['api_tree_delete_node', 'return;',       'db_execute'],
	'api_tree_rename_node' => ['api_tree_rename_node', 'return;',       'db_execute'],
]);

test('the tree writer refuses trees the user may not access', function (string $fn, string $bail, string $sink) use ($src) {
	$body = _tree_fn_body($src, $fn);

	// the permission guard exists and bails immediately inside its own block,
	// so an unrelated early return elsewhere can't be mistaken for the guard
	$guard = strpos($body, 'if (!is_tree_allowed($tree_id)) {');
	expect($guard)->not->toBeFalse();

	$block = substr($body, $guard, strpos($body, '}', $guard) - $guard);
	expect($block)->toContain($bail);

	// the guard runs before the first write to the tree
	$write = strpos($body, $sink);

	if ($write !== false) {
		expect($guard)->toBeLessThan($write);
	}
})->with('tree writers');

test('the tree writer rejects an out-of-range tree_id before the permission lookup', function (string $fn) use ($src) {
	$body = _tree_fn_body($src, $fn);

	// is_tree_allowed() caches into $_SESSION and hits the database, so a
	// 0/negative id must fail as bad input first
	$idcheck = strpos($body, 'if ($tree_id <= 0) {');
	$guard   = strpos($body, 'if (!is_tree_allowed($tree_id)) {');

	expect($idcheck)->not->toBeFalse()
		->and($guard)->not->toBeFalse()
		->and($idcheck)->toBeLessThan($guard);
})->with('tree writers');
