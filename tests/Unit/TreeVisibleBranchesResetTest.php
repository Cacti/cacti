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

namespace CactiTreeVisibleBranchesResetFixture;

use PDO;
use TreeSqliteFixture;

/*
 * get_tree_visible_branches() keeps its answer for the rest of the request.
 * Code that changes tree items must drop that answer with
 * reset_tree_visible_branches(). Each writer below runs unchanged against the
 * SQLite fixture, after the answer was cached, and the test then reads the
 * cache itself and asks again: a writer that forgot the reset leaves the old
 * answer in place. The branch delete that fails to remove a branch's content
 * must keep the branch and log the failure.
 */

require_once dirname(__DIR__) . '/Helpers/TreeSqliteFixture.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

const USER = 3;

// the parts of the graph and template code outside the tree are not under test
function api_plugin_hook_function(string $name, mixed $data = null) : mixed {
	return $data;
}

function api_graph_remove_aggregate_items(mixed $local_graph_ids) : void {
}

function api_graph_remove_bad_graphs(array &$local_graph_ids) : void {
}

function object_cache_get_totals(string $class, mixed $object_ids, bool $diff = false) : void {
}

function object_cache_update_totals(string $direction) : bool {
	return true;
}

function set_config_option(string $name, mixed $value) : void {
}

function get_hash_graph_template(int $id, string $type = 'graph_template') : string {
	return $type . '-' . $id;
}

$source = dirname(__DIR__, 2);

cacti_fixture_source_function($source . '/lib/api_graph.php', 'api_graph_remove', __NAMESPACE__);
cacti_fixture_source_function($source . '/lib/api_graph.php', 'api_graph_remove_multi', __NAMESPACE__);
cacti_fixture_source_function($source . '/lib/template.php', 'graph_to_graph_template', __NAMESPACE__);
cacti_fixture_source_function($source . '/lib/api_automation.php', 'automation_tree_rule_create_tree', __NAMESPACE__);

/**
 * Cache the visible branches of tree 1 and check the cache holds them.
 *
 * @return array<int, true>
 */
function prime_visible_branches() : array {
	$visible = get_tree_visible_branches(1, USER);

	expect($visible)->toHaveKey(1)
		->and(tree_visible_branches_cache())->not->toBe([]);

	return $visible;
}

beforeEach(function () {
	$GLOBALS['settings_user'] = [];
	$_SESSION                 = [SESS_USER_ID => USER];

	TreeSqliteFixture::reset(20000);

	$pdo = TreeSqliteFixture::$pdo;

	foreach ([
		'CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, hash TEXT NOT NULL DEFAULT \'\', local_graph_id INTEGER NOT NULL DEFAULT 0,
			local_graph_template_item_id INTEGER NOT NULL DEFAULT 0, graph_template_id INTEGER NOT NULL DEFAULT 0, task_item_id INTEGER NOT NULL DEFAULT 0)',
		'CREATE TABLE reports_items (id INTEGER PRIMARY KEY, local_graph_id INTEGER NOT NULL DEFAULT 0)',
		'ALTER TABLE graph_templates ADD COLUMN hash TEXT NOT NULL DEFAULT \'\'',
		'ALTER TABLE graph_templates_graph ADD COLUMN title TEXT NOT NULL DEFAULT \'\'',
		'ALTER TABLE graph_templates_graph ADD COLUMN local_graph_template_graph_id INTEGER NOT NULL DEFAULT 0',
		'ALTER TABLE graph_templates_graph ADD COLUMN graph_template_id INTEGER NOT NULL DEFAULT 0',
		'INSERT INTO host (id, site_id) VALUES (999, 0)',
	] as $statement) {
		$pdo->exec($statement);
	}

	TreeSqliteFixture::insert('graph_tree', [['id' => 1, 'name' => 'Fixture tree']]);
	TreeSqliteFixture::insert('graph_local', [['id' => 50, 'host_id' => 999]]);
	TreeSqliteFixture::insert('graph_templates_graph', [['local_graph_id' => 50, 'title_cache' => 'g50', 'title' => 'Graph 50']]);
	TreeSqliteFixture::insert('graph_templates_item', [['id' => 1, 'local_graph_id' => 50]]);
	TreeSqliteFixture::user(USER);

	// 1 (branch) > 2 (graph 50); 3 is a second branch with nothing in it
	TreeSqliteFixture::items([
		['id' => 1, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'branch'],
		['id' => 2, 'parent' => 1, 'graph_tree_id' => 1, 'local_graph_id' => 50],
		['id' => 3, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'empty'],
	]);
});

afterEach(function () {
	TreeSqliteFixture::restore();
});

test('removing one graph drops the cached visible branches', function () {
	prime_visible_branches();

	api_graph_remove(50);

	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items WHERE local_graph_id = 50')->fetchColumn())->toBe(0)
		->and(tree_visible_branches_cache())->toBe([])
		->and(get_tree_visible_branches(1, USER))->not->toHaveKey(1);
});

test('removing several graphs drops the cached visible branches', function () {
	prime_visible_branches();

	api_graph_remove_multi([50]);

	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items WHERE local_graph_id = 50')->fetchColumn())->toBe(0)
		->and(tree_visible_branches_cache())->toBe([])
		->and(get_tree_visible_branches(1, USER))->not->toHaveKey(1);
});

test('converting a graph to a template drops the cached visible branches', function () {
	prime_visible_branches();

	graph_to_graph_template(50, 'Template <graph_title>');

	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items WHERE local_graph_id = 50')->fetchColumn())->toBe(0)
		->and(TreeSqliteFixture::$pdo->query('SELECT name FROM graph_templates')->fetchColumn())->toBe('Template Graph 50')
		->and(tree_visible_branches_cache())->toBe([])
		->and(get_tree_visible_branches(1, USER))->not->toHaveKey(1);
});

test('creating branches for an automation rule drops the cached visible branches', function () {
	prime_visible_branches();

	[$tree_id, $parent] = automation_tree_rule_create_tree(
		['name' => 'Fixture tree', 'sort_type' => 1],
		// id first: the SQLite stand-in only turns a leading id of 0 into an automatic one
		[['id' => 0, 'title' => 'created by rule', 'position' => 1]]
	);

	expect($tree_id)->toBe(1)
		->and($parent)->toBeGreaterThan(3)
		->and(TreeSqliteFixture::$pdo->query('SELECT title FROM graph_tree_items WHERE id = ' . $parent)->fetchColumn())->toBe('created by rule')
		->and(tree_visible_branches_cache())->toBe([]);
});

/**
 * Send the log to a file for one test and return its path.
 */
function capture_log() : string {
	global $config;

	$file = tempnam(sys_get_temp_dir(), 'tree-reset-log-');

	$config[OPTIONS_CLI]['path_cactilog']          = $file;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;

	return $file;
}

function branch_rows() : array {
	return array_keys(TreeSqliteFixture::parents());
}

test('a branch whose content cannot be removed is kept and the failure logged', function () {
	$log = capture_log();

	// 10 is the branch to delete, with 11 and 12 below it
	TreeSqliteFixture::items([
		['id' => 10, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'doomed'],
		['id' => 11, 'parent' => 10, 'graph_tree_id' => 1, 'title' => 'child'],
		['id' => 12, 'parent' => 11, 'graph_tree_id' => 1, 'local_graph_id' => 50],
	]);
	TreeSqliteFixture::$pdo->exec('CREATE TRIGGER refuse BEFORE DELETE ON graph_tree_items WHEN OLD.parent = 11 BEGIN SELECT RAISE(ABORT, \'refused\'); END');

	try {
		api_tree_delete_node(1, 'tbranch:10');

		expect(branch_rows())->toBe([1, 2, 3, 10, 11, 12])
			->and(file_get_contents($log))->toContain('ERROR: Unable to remove the content of Tree Branch 10 in Tree 1');
	} finally {
		unlink($log);
	}
});

test('a branch whose content is removed goes with it', function () {
	TreeSqliteFixture::items([
		['id' => 10, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'doomed'],
		['id' => 11, 'parent' => 10, 'graph_tree_id' => 1, 'title' => 'child'],
	]);

	api_tree_delete_node(1, 'tbranch:10');

	expect(branch_rows())->toBe([1, 2, 3]);
});

test('a content removal that cannot be committed is logged and reported', function () {
	$log = capture_log();

	TreeSqliteFixture::items([
		['id' => 10, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'doomed'],
		['id' => 11, 'parent' => 10, 'graph_tree_id' => 1, 'title' => 'child'],
	]);

	// the delete itself succeeds; the deferred reference to the removed row fails the commit
	$pdo = TreeSqliteFixture::$pdo;
	$pdo->exec('PRAGMA foreign_keys = ON');
	$pdo->exec('CREATE TABLE pinned (item INTEGER NOT NULL REFERENCES graph_tree_items (id) DEFERRABLE INITIALLY DEFERRED)');
	$pdo->exec('INSERT INTO pinned (item) VALUES (11)');
	// a refused commit is a false result, not an exception, as MySQL reports it to PDO callers that do not throw
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

	try {
		expect(api_tree_delete_node_content(1, 10, false))->toBeFalse()
			->and(file_get_contents($log))->toContain('ERROR: Unable to remove the content of Tree Branch 10 in Tree 1');

		// the connection is left open by SQLite after a refused commit; end it
		$pdo->rollBack();

		api_tree_delete_node(1, 'tbranch:10');

		expect(branch_rows())->toContain(10);
	} finally {
		unlink($log);
	}
});
