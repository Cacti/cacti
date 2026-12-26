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

namespace CactiTreeDeleteContentFixture;

use TreeSqliteFixture;

/*
 * api_tree_delete_node_content() removes everything below a branch. The
 * lib/api_tree.php code runs against SQLite: it must remove the same items as
 * before and record the tree change once.
 */

require_once dirname(__DIR__, 3) . '/Helpers/TreeSqliteFixture.php';

/**
 * The tree change is recorded as one write to the settings table.
 */
function config_writes() : int {
	return count(array_filter(TreeSqliteFixture::$config_log, fn ($sql) => preg_match('/^\s*INSERT\s+INTO\s+`?settings`?/i', $sql)));
}

afterEach(function () {
	TreeSqliteFixture::restore();
});

beforeEach(function () {
	TreeSqliteFixture::reset();

	// 1 > 2 > 3 (graph), 1 > 4 (device) > 5 (graph below a device), 6 at the root, 7 in tree 2
	TreeSqliteFixture::items([
		['id' => 1, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'doomed'],
		['id' => 2, 'parent' => 1, 'graph_tree_id' => 1, 'title' => 'child'],
		['id' => 3, 'parent' => 2, 'graph_tree_id' => 1, 'local_graph_id' => 9],
		['id' => 4, 'parent' => 1, 'graph_tree_id' => 1, 'host_id' => 9],
		['id' => 5, 'parent' => 4, 'graph_tree_id' => 1, 'local_graph_id' => 8],
		['id' => 6, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'kept'],
		['id' => 7, 'parent' => 1, 'graph_tree_id' => 2, 'title' => 'other tree'],
	]);
});

test('the branch content goes and everything else stays', function () {
	api_tree_delete_node_content(1, 1);

	// items below a device leaf were never walked, as before
	expect(array_keys(TreeSqliteFixture::parents()))->toBe([1, 5, 6, 7]);
});

test('a large nested branch is removed and the change recorded once', function () {
	$insert = TreeSqliteFixture::$pdo->prepare('INSERT INTO graph_tree_items (parent, graph_tree_id, local_graph_id) VALUES (?, 1, ?)');

	$build = function (int $parent, int $depth) use (&$build, $insert) : void {
		for ($i = 0; $i < 10; $i++) {
			$insert->execute([$parent, $depth < 3 ? 0 : $i + 1]);

			if ($depth < 3) {
				$build((int) TreeSqliteFixture::$pdo->lastInsertId(), $depth + 1);
			}
		}
	};

	$build(6, 1);
	TreeSqliteFixture::resetCounters();

	api_tree_delete_node_content(1, 6);

	// 1,110 items below branch 6
	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(7)
		->and(config_writes())->toBe(1);
});

test('a caller that records the change itself gets no second write', function () {
	api_tree_delete_node_content(1, 1, false);

	expect(array_keys(TreeSqliteFixture::parents()))->toBe([1, 5, 6, 7])
		->and(config_writes())->toBe(0);
});

test('an empty branch records no change', function () {
	api_tree_delete_node_content(1, 6);

	expect(config_writes())->toBe(0);
});

/**
 * Add $levels of ten branches each below $parent, with ten graphs below each of the deepest.
 */
function nested_branches(int $parent, int $levels) : void {
	$insert = TreeSqliteFixture::$pdo->prepare('INSERT INTO graph_tree_items (parent, graph_tree_id, local_graph_id) VALUES (?, 1, ?)');

	$build = function (int $parent, int $depth) use (&$build, $insert, $levels) : void {
		for ($i = 0; $i < 10; $i++) {
			$insert->execute([$parent, $depth <= $levels ? 0 : $i + 1]);

			if ($depth <= $levels) {
				$build((int) TreeSqliteFixture::$pdo->lastInsertId(), $depth + 1);
			}
		}
	};

	TreeSqliteFixture::$pdo->beginTransaction();
	$build($parent, 1);
	TreeSqliteFixture::$pdo->commit();
}

test('the content is read once and removed in batches', function () {
	nested_branches(6, 2);
	TreeSqliteFixture::resetCounters();

	api_tree_delete_node_content(1, 6);

	// 111 branches below branch 6: one read of the tree and one delete per batch of branches
	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(7)
		->and(TreeSqliteFixture::$queries)->toBeLessThanOrEqual(3);
});

test('a failed delete leaves the whole branch in place', function () {
	// 1,111 branches below branch 6 take two batches; the second one fails
	nested_branches(6, 3);
	$before = TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn();
	$first  = (int) TreeSqliteFixture::$pdo->query('SELECT MIN(id) FROM graph_tree_items WHERE parent = 6')->fetchColumn();

	TreeSqliteFixture::$pdo->exec("CREATE TRIGGER refuse BEFORE DELETE ON graph_tree_items WHEN OLD.parent = $first BEGIN SELECT RAISE(ABORT, 'refused'); END");
	TreeSqliteFixture::resetCounters();

	expect(api_tree_delete_node_content(1, 6))->toBeFalse()
		->and(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe($before)
		->and(config_writes())->toBe(0);
});

test('a removed or empty branch reports success', function () {
	expect(api_tree_delete_node_content(1, 1))->toBeTrue()
		->and(api_tree_delete_node_content(1, 6))->toBeTrue();
});

test('a branch whose content could not be removed is kept', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/lib/api_tree.php');

	expect(preg_match('/^function api_tree_delete_node\(.*?^}$/ms', $source, $delete))->toBe(1)
		->and($delete[0])->toMatch('/if \(!api_tree_delete_node_content\(\$tree_id, \$data\[\'leaf_id\'\], false\)\) \{\s*return;/');
});
