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

namespace CactiTreeSearchAuthorizationFixture;

use TreeSqliteFixture;

/*
 * graph_view.php?action=ajax_search runs get_matching_nodes(). The function
 * runs against SQLite with the real tree and graph permission checks: it may
 * only return nodes of trees the user may view, may only open a branch for a
 * matched graph, device, site or heading the tree shows the user, answers
 * only a user with the tree view, needs at least three characters like the
 * client, and must stop on a parent cycle.
 */

require_once dirname(__DIR__) . '/Helpers/TreeSqliteFixture.php';

const USER = 4;

/*
 * The user may view only the trees in $allowed: trees are denied by default
 * and each allowed tree is a tree exception.
 */
function search(string $str, array $allowed = [1], bool $sort = true) : array {
	$pdo = TreeSqliteFixture::$pdo;
	$pdo->exec('DELETE FROM user_auth_perms WHERE type = 2');

	foreach ($allowed as $tree_id) {
		$pdo->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (' . USER . ", $tree_id, 2)");
	}

	$_SESSION = [SESS_USER_ID => USER];
	$_REQUEST = ['str' => $str];

	ob_start();

	try {
		get_matching_nodes();
	} finally {
		$out = ob_get_clean();
	}

	$nodes = json_decode($out === '' ? '[]' : $out, true);

	expect($nodes)->toBeArray();

	if ($sort) {
		sort($nodes);
	}

	return $nodes;
}

beforeEach(function () {
	$GLOBALS['settings_user'] = [];

	TreeSqliteFixture::reset(2000);

	// is_view_allowed() reads the tree view of the user and of the user's groups
	TreeSqliteFixture::$pdo->exec("ALTER TABLE user_auth ADD COLUMN show_tree TEXT NOT NULL DEFAULT 'on'");
	TreeSqliteFixture::$pdo->exec("ALTER TABLE user_auth_group ADD COLUMN show_tree TEXT NOT NULL DEFAULT ''");

	TreeSqliteFixture::user(USER, ['policy_trees' => 2]);
	TreeSqliteFixture::$pdo->exec("INSERT INTO graph_tree (id, name) VALUES (1, 'one'), (2, 'two')");
	TreeSqliteFixture::items([
		['id' => 1, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'Core'],
		['id' => 2, 'parent' => 1, 'graph_tree_id' => 1, 'title' => 'Traffic one'],
		['id' => 3, 'parent' => 0, 'graph_tree_id' => 2, 'title' => 'Edge'],
		['id' => 4, 'parent' => 3, 'graph_tree_id' => 2, 'title' => 'Traffic two'],
	]);
});

afterEach(function () {
	TreeSqliteFixture::restore();
});

test('search returns only nodes of trees the user may view', function () {
	expect(search('Traffic', [1]))->toBe(['tbranch-1', 'tree_anchor-1']);
	expect(search('Traffic', [1, 2]))->toBe(['tbranch-1', 'tbranch-3', 'tree_anchor-1', 'tree_anchor-2']);
	expect(search('Traffic', []))->toBe([]);
});

test('search needs at least three characters', function () {
	expect(search('', [1, 2]))->toBe([]);
	expect(search('Tr', [1, 2]))->toBe([]);
	expect(search('Tra', [1, 2]))->not->toBe([]);
});

test('search stops on a parent cycle', function () {
	TreeSqliteFixture::items([
		['id' => 10, 'parent' => 11, 'graph_tree_id' => 1, 'title' => 'loop a'],
		['id' => 11, 'parent' => 10, 'graph_tree_id' => 1, 'title' => 'loop b'],
		['id' => 12, 'parent' => 11, 'graph_tree_id' => 1, 'title' => 'Looped'],
	]);

	expect(search('Looped', [1]))->toBe([]);
});

test('search reads each matched tree once instead of once per ancestor', function () {
	$insert = TreeSqliteFixture::$pdo->prepare('INSERT INTO graph_tree_items (parent, graph_tree_id, title) VALUES (?, 1, ?)');
	$build  = function (int $parent, int $depth) use (&$build, $insert) : void {
		for ($i = 0; $i < 6; $i++) {
			$insert->execute([$parent, $depth < 4 ? "level $depth" : 'Leaf match']);
			$id = (int) TreeSqliteFixture::$pdo->lastInsertId();

			if ($depth < 4) {
				$build($id, $depth + 1);
			}
		}
	};

	$build(0, 1);
	TreeSqliteFixture::resetCounters();

	$nodes = search('Leaf match', [1]);

	// every branch above the 1,296 matches, plus the tree anchor; the ten
	// statements are the tree view of the user's groups and of the user, the
	// match search, the user policy, the tree exception, one read of the
	// matched tree, and the graph and device policies with their exceptions
	expect($nodes)->toHaveCount(6 + 36 + 216 + 1)
		->and(TreeSqliteFixture::$queries)->toBeLessThanOrEqual(10);
});

test('search handles a deep branch without retaining every ancestor prefix', function () {
	$insert = TreeSqliteFixture::$pdo->prepare('INSERT INTO graph_tree_items (id, parent, graph_tree_id, title) VALUES (?, ?, 1, ?)');

	for ($id = 100; $id <= 4100; $id++) {
		$insert->execute([$id, $id === 100 ? 0 : $id - 1, $id === 4100 ? 'Deep leaf' : 'branch']);
	}

	TreeSqliteFixture::resetCounters();
	memory_reset_peak_usage();
	$before = memory_get_usage();
	$nodes  = search('Deep leaf');

	expect($nodes)->toHaveCount(4001)
		->and(TreeSqliteFixture::$queries)->toBeLessThanOrEqual(10)
		->and(memory_get_peak_usage() - $before)->toBeLessThan(32 * 1024 * 1024);
});

test('search discards missing and cross-tree parent chains', function () {
	TreeSqliteFixture::items([
		['id' => 10, 'parent' => 999, 'graph_tree_id' => 1, 'title' => 'Broken leaf'],
		['id' => 11, 'parent' => 3, 'graph_tree_id' => 1, 'title' => 'Broken leaf'],
	]);

	expect(search('Broken leaf', [1, 2]))->toBe([]);
});

test('search emits shared ancestors once and opens parents before children', function () {
	TreeSqliteFixture::items([
		['id' => 10, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'root'],
		['id' => 11, 'parent' => 10, 'graph_tree_id' => 1, 'title' => 'branch'],
		['id' => 12, 'parent' => 11, 'graph_tree_id' => 1, 'title' => 'Leaf match'],
		['id' => 15, 'parent' => 10, 'graph_tree_id' => 1, 'title' => 'branch'],
		['id' => 16, 'parent' => 15, 'graph_tree_id' => 1, 'title' => 'Leaf match'],
		['id' => 20, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'root'],
		['id' => 21, 'parent' => 20, 'graph_tree_id' => 1, 'title' => 'branch'],
		['id' => 22, 'parent' => 21, 'graph_tree_id' => 1, 'title' => 'Leaf match'],
	]);

	$nodes = search('Leaf match', [1], false);
	$order = array_flip($nodes);

	expect($nodes)->toHaveCount(6)
		->and($order['tree_anchor-1'])->toBe(0)
		->and($order['tbranch-10'])->toBeLessThan($order['tbranch-11'])
		->and($order['tbranch-10'])->toBeLessThan($order['tbranch-15'])
		->and($order['tbranch-20'])->toBeLessThan($order['tbranch-21']);
});

/*
 * Rack(50) holds graph 100 and Closet(52) holds graph 101. With $allowed the
 * user's graphs, devices and templates are denied by default and each listed
 * graph is an exception; with null the user keeps simple graph permissions.
 */
function graph_matches(?array $allowed) : void {
	TreeSqliteFixture::insert('host', [['id' => 999]]);
	TreeSqliteFixture::insert('graph_local', [['id' => 100, 'host_id' => 999], ['id' => 101, 'host_id' => 999], ['id' => 102, 'host_id' => 999]]);
	TreeSqliteFixture::insert('graph_templates_graph', [
		['local_graph_id' => 100, 'title_cache' => 'Uplink traffic'],
		['local_graph_id' => 101, 'title_cache' => 'Uplink errors'],
		['local_graph_id' => 102, 'title_cache' => 'Uplink drops'],
	]);
	TreeSqliteFixture::items([
		['id' => 50, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'Rack'],
		['id' => 51, 'parent' => 50, 'graph_tree_id' => 1, 'local_graph_id' => 100],
		['id' => 52, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'Closet'],
		['id' => 53, 'parent' => 52, 'graph_tree_id' => 1, 'local_graph_id' => 101],
	]);

	$pdo = TreeSqliteFixture::$pdo;
	$pdo->exec('DELETE FROM user_auth_perms WHERE type = 1');

	if ($allowed !== null) {
		$pdo->exec('UPDATE user_auth SET policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2 WHERE id = ' . USER);

		foreach ($allowed as $graph_id) {
			TreeSqliteFixture::insert('user_auth_perms', [['user_id' => USER, 'item_id' => $graph_id, 'type' => 1]]);
		}
	}

	TreeSqliteFixture::touch();
}

test('a matched graph opens its branch only when the user may view the graph', function (array $allowed, array $nodes) {
	graph_matches($allowed);

	expect(search('Uplink'))->toBe($nodes);
})->with([
	'one graph'  => [[100], ['tbranch-50', 'tree_anchor-1']],
	'both'       => [[100, 101], ['tbranch-50', 'tbranch-52', 'tree_anchor-1']],
	'no graph'   => [[], []],
]);

test('a hidden graph does not hide a viewable match in the same branch', function () {
	graph_matches([102]);
	TreeSqliteFixture::items([['id' => 54, 'parent' => 52, 'graph_tree_id' => 1, 'local_graph_id' => 102]]);

	expect(search('Uplink'))->toBe(['tbranch-52', 'tree_anchor-1']);
});

test('simple graph permissions open every matched graph', function () {
	graph_matches(null);

	expect(search('Uplink'))->toBe(['tbranch-50', 'tbranch-52', 'tree_anchor-1']);
});

test('matched graphs are checked in one permission query, not one per graph', function () {
	graph_matches([100]);

	$graph = TreeSqliteFixture::$pdo->prepare("INSERT INTO graph_templates_graph (local_graph_id, title_cache) VALUES (?, 'Uplink port')");
	$local = TreeSqliteFixture::$pdo->prepare('INSERT INTO graph_local (id, host_id) VALUES (?, 999)');
	$item  = TreeSqliteFixture::$pdo->prepare('INSERT INTO graph_tree_items (parent, graph_tree_id, local_graph_id) VALUES (52, 1, ?)');

	for ($id = 1000; $id < 1200; $id++) {
		$graph->execute([$id]);
		$local->execute([$id]);
		$item->execute([$id]);
	}

	TreeSqliteFixture::resetCounters();

	expect(search('Uplink'))->toBe(['tbranch-50', 'tree_anchor-1'])
		->and(TreeSqliteFixture::$queries)->toBeLessThan(20);
});

/*
 * Floor(60) holds device 300, Basement(62) holds device 301 and Annex(64)
 * holds site 8, whose devices are 302 and 303. Cage(66) below Floor holds
 * only device 301. With $allowed the user's graphs, devices and templates are
 * denied by default and each listed device is an exception; with null the
 * user may view every graph and device.
 */
function device_matches(?array $allowed) : void {
	TreeSqliteFixture::insert('host', [
		['id' => 300, 'description' => 'Spine switch', 'hostname' => 'spine-1'],
		['id' => 301, 'description' => 'Spine router', 'hostname' => 'spine-2'],
		['id' => 302, 'description' => 'Lab box', 'hostname' => 'lab-1', 'site_id' => 8],
		['id' => 303, 'description' => 'Vault node', 'hostname' => 'vault-1', 'site_id' => 8],
	]);
	TreeSqliteFixture::insert('sites', [['id' => 8, 'name' => 'Lab']]);
	TreeSqliteFixture::items([
		['id' => 60, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'Floor'],
		['id' => 61, 'parent' => 60, 'graph_tree_id' => 1, 'host_id' => 300],
		['id' => 62, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'Basement'],
		['id' => 63, 'parent' => 62, 'graph_tree_id' => 1, 'host_id' => 301],
		['id' => 64, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'Annex'],
		['id' => 65, 'parent' => 64, 'graph_tree_id' => 1, 'site_id' => 8],
		['id' => 66, 'parent' => 60, 'graph_tree_id' => 1, 'title' => 'Cage'],
		['id' => 67, 'parent' => 66, 'graph_tree_id' => 1, 'host_id' => 301],
	]);

	if ($allowed !== null) {
		TreeSqliteFixture::$pdo->exec('UPDATE user_auth SET policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2 WHERE id = ' . USER);

		foreach ($allowed as $host_id) {
			TreeSqliteFixture::insert('user_auth_perms', [['user_id' => USER, 'item_id' => $host_id, 'type' => 3]]);
		}
	}

	TreeSqliteFixture::touch();
}

test('a matched device opens its branch only when the user may view the device', function () {
	device_matches([300]);

	expect(search('Spine'))->toBe(['tbranch-60', 'tree_anchor-1']);
});

test('a matched site opens its branch only when the user may view one of its devices', function (array $allowed, array $nodes) {
	device_matches($allowed);

	expect(search('Lab'))->toBe($nodes);
})->with([
	'no device of the site' => [[300], []],
	'a device of the site'  => [[302], ['tbranch-64', 'tree_anchor-1']],
]);

test('a site matched through its devices opens its branch only when the user may view a matching device', function (array $allowed, string $str, array $nodes) {
	device_matches($allowed);

	expect(search($str))->toBe($nodes);
})->with([
	'another device of the site' => [[302], 'Vault', []],
	'the matching device'        => [[303], 'Vault', ['tbranch-64', 'tree_anchor-1']],
	'the site by its name'       => [[303], 'Lab', ['tbranch-64', 'tree_anchor-1']],
]);

test('a site item matched by its own title opens its branch when the user may view one of its devices', function () {
	device_matches([302]);
	TreeSqliteFixture::$pdo->exec("UPDATE graph_tree_items SET title = 'Depot' WHERE id = 65");

	expect(search('Depot'))->toBe(['tbranch-64', 'tree_anchor-1']);
});

test('a matched heading opens its branch only when it holds something the user may view', function (array $allowed, string $str, array $nodes) {
	device_matches($allowed);

	expect(search($str))->toBe($nodes);
})->with([
	'only a device the user may not view' => [[300], 'Cage', []],
	'a device the user may view'          => [[301], 'Cage', ['tbranch-60', 'tree_anchor-1']],
	'nothing to view below a top heading' => [[300], 'Basement', []],
	'a device below a top heading'        => [[300], 'Floor', ['tree_anchor-1']],
]);

test('a matched heading that holds only a graph the user may not view stays closed', function () {
	graph_matches([100]);

	expect(search('Closet'))->toBe([])
		->and(search('Rack'))->toBe(['tree_anchor-1']);
});

test('a user without the tree view finds nothing', function () {
	expect(search('Traffic'))->toBe(['tbranch-1', 'tree_anchor-1']);

	TreeSqliteFixture::$pdo->exec("UPDATE user_auth SET show_tree = '' WHERE id = " . USER);

	expect(search('Traffic'))->toBe([]);
});

test('search leaves out a tree that is not published, as the tree navigation does', function (int $policy, array $exceptions) {
	TreeSqliteFixture::$pdo->prepare('UPDATE user_auth SET policy_trees = ? WHERE id = ?')->execute([$policy, USER]);

	expect(search('Traffic', $exceptions))->toBe(['tbranch-1', 'tbranch-3', 'tree_anchor-1', 'tree_anchor-2']);

	TreeSqliteFixture::$pdo->exec("UPDATE graph_tree SET enabled = '' WHERE id = 2");

	expect(search('Traffic', $exceptions))->toBe(['tbranch-1', 'tree_anchor-1']);
})->with([
	'tree allowed by exception' => [2, [1, 2]],
	'every tree allowed'        => [1, []],
]);

test('a graph, device or site matched in a tree that is not published opens nothing', function () {
	graph_matches(null);
	device_matches(null);
	TreeSqliteFixture::$pdo->exec('UPDATE graph_tree_items SET graph_tree_id = 2 WHERE id >= 50');

	expect(search('Uplink', [1, 2]))->toBe(['tbranch-50', 'tbranch-52', 'tree_anchor-2'])
		->and(search('Spine', [1, 2]))->toBe(['tbranch-60', 'tbranch-62', 'tbranch-66', 'tree_anchor-2'])
		->and(search('Lab', [1, 2]))->toBe(['tbranch-64', 'tree_anchor-2']);

	TreeSqliteFixture::$pdo->exec("UPDATE graph_tree SET enabled = '' WHERE id = 2");

	expect(search('Uplink', [1, 2]))->toBe([])
		->and(search('Spine', [1, 2]))->toBe([])
		->and(search('Lab', [1, 2]))->toBe([]);
});

test('a user who may view every graph and device finds every match, as before', function () {
	device_matches(null);
	TreeSqliteFixture::items([['id' => 68, 'parent' => 62, 'graph_tree_id' => 1, 'title' => 'Shelf']]);

	expect(search('Vault'))->toBe(['tbranch-64', 'tree_anchor-1'])
		->and(search('Cage'))->toBe(['tbranch-60', 'tree_anchor-1'])
		->and(search('Shelf'))->toBe(['tbranch-62', 'tree_anchor-1'])
		->and(search('Spine'))->toBe(['tbranch-60', 'tbranch-62', 'tbranch-66', 'tree_anchor-1']);
});

test('matched headings and sites are checked in a fixed number of queries', function () {
	$count = function (int $headings) : int {
		device_matches([300, 303]);

		$item = TreeSqliteFixture::$pdo->prepare("INSERT INTO graph_tree_items (parent, graph_tree_id, title) VALUES (?, 1, 'Vault row')");

		for ($i = 0; $i < $headings; $i++) {
			$item->execute([$i % 2 ? 60 : 62]);
		}

		TreeSqliteFixture::touch();
		TreeSqliteFixture::resetCounters();

		expect(search('Vault'))->toBe(['tbranch-64', 'tree_anchor-1']);

		return TreeSqliteFixture::$queries;
	};

	$few = $count(2);

	TreeSqliteFixture::$pdo->exec('DELETE FROM graph_tree_items WHERE id >= 60');
	TreeSqliteFixture::$pdo->exec('DELETE FROM host');
	TreeSqliteFixture::$pdo->exec('DELETE FROM sites');
	TreeSqliteFixture::$pdo->exec('DELETE FROM user_auth_perms WHERE type = 3');

	expect($count(300))->toBe($few);
});
