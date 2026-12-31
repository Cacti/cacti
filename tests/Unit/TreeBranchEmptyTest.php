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

namespace CactiTreeBranchEmptyFixture;

use TreeSqliteFixture;

/*
 * is_tree_branch_empty() decides whether a tree branch is drawn for the
 * current user. The lib/auth.php code runs against SQLite with the real
 * permission helpers, so these tests pin both the visibility rules and the
 * number of queries.
 */

require_once dirname(__DIR__) . '/Helpers/TreeSqliteFixture.php';

const USER = 3;

/*
 * Graphs and devices are denied by default; each allowed one is an exception.
 * With $simple the user keeps the allow-by-default policies and no exceptions.
 */
function allow(array $graphs = [], array $hosts = [], bool $simple = false) : void {
	$pdo = TreeSqliteFixture::$pdo;
	$pdo->exec('DELETE FROM user_auth_perms');
	$pdo->exec('DELETE FROM user_auth');
	TreeSqliteFixture::user(USER, $simple ? [] : ['policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2]);

	foreach ($graphs as $id) {
		TreeSqliteFixture::insert('user_auth_perms', [['user_id' => USER, 'item_id' => $id, 'type' => 1]]);
	}

	foreach ($hosts as $id) {
		TreeSqliteFixture::insert('user_auth_perms', [['user_id' => USER, 'item_id' => $id, 'type' => 3]]);
	}

	TreeSqliteFixture::touch();
	unset($_SESSION[SESS_TREE_PERMS], $_SESSION[SESS_SIMPLE_PERMS]);
}

beforeEach(function () {
	$GLOBALS['settings_user'] = [];
	$_SESSION                 = [SESS_USER_ID => USER];

	TreeSqliteFixture::reset(20000);
	TreeSqliteFixture::$pdo->exec('INSERT INTO host (id, site_id) VALUES (100, 7), (101, 7), (200, 0), (300, 8), (999, 0)');
	TreeSqliteFixture::insert('graph_tree', [['id' => 1, 'name' => 'Fixture tree']]);
	// the graphs sit on a device outside the tree: a device with an allowed graph is itself viewable
	TreeSqliteFixture::insert('graph_local', [['id' => 50, 'host_id' => 999], ['id' => 60, 'host_id' => 999], ['id' => 70, 'host_id' => 999]]);
	TreeSqliteFixture::insert('graph_templates_graph', [['local_graph_id' => 50, 'title_cache' => 'g50'], ['local_graph_id' => 60, 'title_cache' => 'g60'], ['local_graph_id' => 70, 'title_cache' => 'g70']]);

	// 1 > 2 > 3 (graph 50), 1 > 4 (site 7), 1 > 5 (host 200), 6 (empty branch), 9 (host 300) > 10 (graph 60)
	TreeSqliteFixture::items([
		['id' => 1, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'top'],
		['id' => 2, 'parent' => 1, 'graph_tree_id' => 1, 'title' => 'mid'],
		['id' => 3, 'parent' => 2, 'graph_tree_id' => 1, 'local_graph_id' => 50],
		['id' => 4, 'parent' => 1, 'graph_tree_id' => 1, 'site_id' => 7],
		['id' => 5, 'parent' => 1, 'graph_tree_id' => 1, 'host_id' => 200],
		['id' => 6, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'empty'],
		['id' => 9, 'parent' => 0, 'graph_tree_id' => 1, 'host_id' => 300],
		['id' => 10, 'parent' => 9, 'graph_tree_id' => 1, 'local_graph_id' => 60],
	]);
});

afterEach(function () {
	TreeSqliteFixture::restore();
});

test('nothing visible leaves every branch empty', function () {
	allow();

	expect(is_tree_branch_empty(1, 0))->toBeTrue()
		->and(is_tree_branch_empty(1, 1))->toBeTrue()
		->and(is_tree_branch_empty(1, 2))->toBeTrue();
});

test('an allowed graph shows its branch and every ancestor', function () {
	allow([50]);

	expect(is_tree_branch_empty(1, 2))->toBeFalse()
		->and(is_tree_branch_empty(1, 1))->toBeFalse()
		->and(is_tree_branch_empty(1, 0))->toBeFalse()
		->and(is_tree_branch_empty(1, 6))->toBeTrue();
});

test('simple graph permissions show any graph leaf', function () {
	allow([], [], true);

	expect(is_tree_branch_empty(1, 2))->toBeFalse();
});

test('an allowed direct device shows its branch', function () {
	allow([], [200]);

	expect(is_tree_branch_empty(1, 1))->toBeFalse()
		->and(is_tree_branch_empty(1, 2))->toBeTrue();
});

test('an allowed device of a site shows the branch holding the site', function () {
	allow([], [101]);

	expect(is_tree_branch_empty(1, 1))->toBeFalse();
});

test('a site leaf does not hide an allowed direct device on the same branch', function () {
	allow([], [200]);

	// branch 1 holds site 7 (no allowed device) and device 200 (allowed)
	expect(is_tree_branch_empty(1, 1))->toBeFalse();
});

test('items below a device leaf do not count toward the branch above it', function () {
	allow([60]);

	expect(is_tree_branch_empty(1, 0))->toBeTrue();
});

test('one check of a large tree with nothing visible needs a bounded number of queries', function () {
	TreeSqliteFixture::$pdo->beginTransaction();

	$insert = TreeSqliteFixture::$pdo->prepare('INSERT INTO graph_tree_items (parent, graph_tree_id, local_graph_id, host_id) VALUES (?, 2, ?, ?)');
	$graph  = 1000;
	$host   = 1000;

	$build = function (int $parent, int $depth) use (&$build, $insert, &$graph, &$host) : void {
		for ($i = 0; $i < 10; $i++) {
			$insert->execute([$parent, 0, 0]);
			$id = (int) TreeSqliteFixture::$pdo->lastInsertId();

			if ($depth < 3) {
				$build($id, $depth + 1);
			} else {
				$insert->execute([$id, ++$graph, 0]);
				$insert->execute([$id, 0, ++$host]);
			}
		}
	};

	$build(0, 1);
	TreeSqliteFixture::$pdo->commit();

	allow();
	TreeSqliteFixture::resetCounters();

	expect(get_tree_visible_branches(2))->toBe([]);

	// 1110 branches, 1000 graphs and 1000 devices: one read of the items and one
	// batch each for the graph and device permission helpers, not one query per item
	expect(TreeSqliteFixture::$queries)->toBeLessThanOrEqual(20);
});

test('a tree change in the same request is not answered from the cache', function () {
	allow();
	expect(is_tree_branch_empty(1, 6))->toBeTrue();

	TreeSqliteFixture::items([['id' => 7, 'parent' => 6, 'graph_tree_id' => 1, 'local_graph_id' => 70]]);
	allow([70]);

	expect(is_tree_branch_empty(1, 6))->toBeFalse();
});

test('a permission change in the same request is honoured both ways', function () {
	allow();
	expect(is_tree_branch_empty(1, 2))->toBeTrue();

	// only the grant changes; the tree itself and its change time stay as they are.
	// The permission pages call reset_user_perms() or reset_group_perms() after a
	// change, which clear the per-request visibility cache as done here.
	TreeSqliteFixture::insert('user_auth_perms', [['user_id' => USER, 'item_id' => 50, 'type' => 1]]);
	reset_tree_visible_branches();
	expect(is_tree_branch_empty(1, 2))->toBeFalse()
		->and(array_column(get_allowed_tree_content(1, 0), 'id'))->toEqual([1]);

	TreeSqliteFixture::$pdo->exec('DELETE FROM user_auth_perms');
	reset_tree_visible_branches();
	expect(is_tree_branch_empty(1, 2))->toBeTrue()
		->and(get_allowed_tree_content(1, 0))->toBe([]);
});

test('listing many branches reads the tree once', function () {
	allow([50, 70]);

	for ($i = 1000; $i < 1050; $i++) {
		TreeSqliteFixture::items([
			['id' => $i, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'branch ' . $i],
			['id' => $i + 1000, 'parent' => $i, 'graph_tree_id' => 1, 'local_graph_id' => 70],
		]);
	}

	TreeSqliteFixture::resetCounters();

	// the 50 new branches and branch 1; branch 6 is empty, and device 300 is not allowed
	expect(get_allowed_tree_content(1, 0))->toHaveCount(51)
		->and(TreeSqliteFixture::$queries)->toBeLessThanOrEqual(40);
});

test('root visibility follows the requested user when the session user has different rights', function () {
	allow();
	TreeSqliteFixture::user(4);
	$total = 0;

	expect(array_column(get_allowed_tree_content(0, 0, '', '', '', $total, 4), 'tree_id'))->toEqual([1]);

	$_SESSION[SESS_USER_ID] = 4;
	unset($_SESSION[SESS_TREE_PERMS], $_SESSION[SESS_SIMPLE_PERMS]);
	expect(get_allowed_tree_content(0, 0, '', '', '', $total, USER))->toBe([]);
});

test('a parent in a different tree cannot make a hidden branch visible', function () {
	allow([70]);
	TreeSqliteFixture::items([['id' => 15, 'parent' => 6, 'graph_tree_id' => 2, 'local_graph_id' => 70]]);

	expect(get_tree_visible_branches([1, 2], USER))->not->toHaveKey(6);
});

test('sites beyond the first batch can populate a branch', function () {
	allow([], [100]);
	$sites = [];

	for ($id = 1000; $id <= 2000; $id++) {
		$sites[] = ['id' => $id, 'parent' => 20, 'graph_tree_id' => 2, 'site_id' => $id === 2000 ? 7 : $id];
	}

	TreeSqliteFixture::items([['id' => 20, 'parent' => 0, 'graph_tree_id' => 2, 'title' => 'sites']]);
	TreeSqliteFixture::items($sites);

	expect(is_tree_branch_empty(2, 20))->toBeFalse();
});

test('the root of another user does not read or change the session tree decision', function () {
	allow();
	TreeSqliteFixture::$pdo->exec('UPDATE user_auth SET policy_trees = 2 WHERE id = 3');
	TreeSqliteFixture::user(4);
	$total = 0;

	expect(is_tree_allowed(1, USER))->toBeFalse()
		->and(array_column(get_allowed_tree_content(0, 0, '', '', '', $total, 4), 'tree_id'))->toEqual([1])
		->and($_SESSION[SESS_TREE_PERMS][1])->toBeFalse()
		->and(is_tree_allowed(1, USER))->toBeFalse();
});

test('checking several branches of one tree reads the tree once per request', function () {
	allow([50]);
	TreeSqliteFixture::resetCounters();

	expect(is_tree_branch_empty(1, 2))->toBeFalse();

	$first = TreeSqliteFixture::$queries;

	expect(is_tree_branch_empty(1, 1))->toBeFalse()
		->and(is_tree_branch_empty(1, 6))->toBeTrue()
		->and(is_tree_branch_empty(1, 0))->toBeFalse()
		->and(TreeSqliteFixture::$queries)->toBe($first);
});

test('the per-request visibility cache keeps users apart', function () {
	allow([50]);
	TreeSqliteFixture::user(4, ['policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2]);

	expect(get_tree_visible_branches(1, USER))->toHaveKey(2)
		->and(get_tree_visible_branches(1, 4))->toBe([])
		->and(get_tree_visible_branches(1, USER))->toHaveKey(2);
});

test('a tree write clears the per-request visibility cache', function () {
	allow();
	expect(is_tree_branch_empty(1, 6))->toBeTrue();

	// as api_tree and tree.php do after they change graph_tree_items
	TreeSqliteFixture::$pdo->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (3, 70, 1)');
	TreeSqliteFixture::items([['id' => 7, 'parent' => 6, 'graph_tree_id' => 1, 'local_graph_id' => 70]]);
	expect(is_tree_branch_empty(1, 6))->toBeTrue();

	reset_tree_visible_branches();
	expect(is_tree_branch_empty(1, 6))->toBeFalse();
});

test('the tree writers clear the per-request visibility cache', function () {
	$sources = file_get_contents(dirname(__DIR__, 2) . '/lib/api_tree.php') . file_get_contents(dirname(__DIR__, 2) . '/tree.php');

	// every place that records a tree change also drops the cached visibility,
	// right after it or after the block that records it
	preg_match_all("/set_config_option\\('time_last_change_branch', time\\(\\)\\);(?:\\s*\\}|\\s*\\/\\/[^\\n]*)*\\s*reset_tree_visible_branches\\(\\);/", $sources, $paired);

	expect(substr_count($sources, "set_config_option('time_last_change_branch'"))->toBeGreaterThan(0)
		->and(count($paired[0]))->toBe(substr_count($sources, "set_config_option('time_last_change_branch'"));
});

/**
 * The body of function $name in $file, from its signature to its closing brace.
 */
function function_body(string $file, string $name) : string {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	expect(preg_match('/^function &?' . $name . '\(.*?^}$/ms', $source, $match))->toBe(1);

	return $match[0];
}

test('the permission resets clear the per-request visibility cache', function (string $name) {
	expect(function_body('lib/auth.php', $name))->toContain('reset_tree_visible_branches();');
})->with(['reset_user_perms', 'reset_group_perms', 'auth_clear_session_caches']);

test('moving an item to another parent records the change and clears the cache', function () {
	$move = function_body('lib/api_tree.php', 'api_tree_move_node');

	// the move commits a new parent or position in one transaction, then records it
	expect($move)->toMatch("/db_commit_transaction\\(\\)\\) \\{\\s*return false;\\s*\\}\\s*\\\$transaction = false;\\s*(?:\\/\\/[^\\n]*\\s*)*set_config_option\\('time_last_change_branch', time\\(\\)\\);\\s*reset_tree_visible_branches\\(\\);/");
});

test('an edited tree item clears the cache as a new one does', function () {
	$save = function_body('lib/api_tree.php', 'api_tree_item_save');

	// an edit can change the parent, device, site or graph of the item
	expect(preg_match("/if \\(empty\\(\\\$save\\['id'\\]\\)\\) \\{(.*?)\\n\\t\\t\\t\\}/s", $save, $new))->toBe(1)
		->and($new[1])->not->toContain('reset_tree_visible_branches')
		->and($save)->toContain('reset_tree_visible_branches();');
});
