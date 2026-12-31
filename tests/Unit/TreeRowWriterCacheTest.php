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

namespace CactiTreeRowWriterCacheFixture;

use TreeSqliteFixture;

/*
 * Graph, device, template and automation code also writes graph_tree_items.
 * Each such writer clears the per-request tree visibility result, so a
 * visibility check later in the same request sees the change.
 */

require_once dirname(__DIR__) . '/Helpers/TreeSqliteFixture.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

const USER = 3;

// the graph removal runs for real; the parts it calls outside the tree are not under test
function api_graph_remove_bad_graphs(array &$local_graph_ids) : void {
}

function api_plugin_hook_function(string $name, mixed $data = null) : mixed {
	return $data;
}

function api_graph_remove_aggregate_items(mixed $local_graph_ids) : void {
}

function set_config_option(string $name, mixed $value) : void {
}

function object_cache_get_totals(string $type, int $id) : void {
}

function object_cache_update_totals(string $type) : void {
}

function get_hash_graph_template(int $id, string $type = 'graph_template') : string {
	return 'hash' . $id;
}

// tree.php's form_actions() under test, with the request and the page's exit replaced
class FormActionsDone extends \RuntimeException {
}

function header(string $header) : void {
	throw new FormActionsDone($header);
}

function csrf_require_post() : void {
}

function isrv(string $name) : bool {
	return isset($GLOBALS['fixture_request'][$name]);
}

function gfrv(string $name) : mixed {
	return $GLOBALS['fixture_request'][$name] ?? null;
}

function gnrv(string $name) : mixed {
	return $GLOBALS['fixture_request'][$name] ?? '';
}

function sanitize_unserialize_selected_items(mixed $items) : mixed {
	return $items;
}

function cacti_authorize_resource(int $user_id, int $resource_id, string $resource_type) : bool {
	return true;
}

cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_graph.php', 'api_graph_remove_multi', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_graph.php', 'api_graph_remove', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/template.php', 'graph_to_graph_template', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_automation.php', 'automation_tree_rule_create_tree', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 2) . '/tree.php', 'form_actions', __NAMESPACE__);

beforeEach(function () {
	$GLOBALS['settings_user'] = [];
	$_SESSION                 = [SESS_USER_ID => USER];

	TreeSqliteFixture::reset(20000);
	TreeSqliteFixture::$pdo->exec('CREATE TABLE IF NOT EXISTS graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER, graph_template_id INTEGER, local_graph_template_item_id INTEGER, task_item_id INTEGER, hash TEXT)');
	TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_templates_graph ADD COLUMN title TEXT');
	TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_templates_graph ADD COLUMN graph_template_id INTEGER');
	TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_templates_graph ADD COLUMN local_graph_template_graph_id INTEGER');
	TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_templates ADD COLUMN hash TEXT');
	$GLOBALS['fixture_request'] = [];
	TreeSqliteFixture::$pdo->exec('CREATE TABLE IF NOT EXISTS reports_items (id INTEGER PRIMARY KEY, local_graph_id INTEGER)');
	TreeSqliteFixture::$pdo->exec('INSERT INTO host (id, site_id) VALUES (999, 0)');
	TreeSqliteFixture::insert('graph_tree', [['id' => 1, 'name' => 'Fixture tree']]);
	TreeSqliteFixture::insert('graph_local', [['id' => 50, 'host_id' => 999]]);
	TreeSqliteFixture::insert('graph_templates_graph', [['local_graph_id' => 50, 'title_cache' => 'g50', 'title' => 'g50']]);
	TreeSqliteFixture::user(USER);

	// 1 (branch) > 2 (graph 50)
	TreeSqliteFixture::items([
		['id' => 1, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'branch'],
		['id' => 2, 'parent' => 1, 'graph_tree_id' => 1, 'local_graph_id' => 50],
	]);
});

afterEach(function () {
	TreeSqliteFixture::restore();
});

test('a graph removed later in the request empties its branch', function () {
	expect(is_tree_branch_empty(1, 1))->toBeFalse();

	api_graph_remove_multi([50]);

	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items WHERE local_graph_id = 50')->fetchColumn())->toBe(0)
		->and(is_tree_branch_empty(1, 1))->toBeTrue();
});

test('a graph removed on its own empties its branch', function () {
	expect(is_tree_branch_empty(1, 1))->toBeFalse();

	api_graph_remove(50);

	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items WHERE local_graph_id = 50')->fetchColumn())->toBe(0)
		->and(is_tree_branch_empty(1, 1))->toBeTrue();
});

test('a graph converted to a template empties its branch', function () {
	expect(is_tree_branch_empty(1, 1))->toBeFalse();

	graph_to_graph_template(50, 'template <graph_title>');

	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items WHERE local_graph_id = 50')->fetchColumn())->toBe(0)
		->and(TreeSqliteFixture::$pdo->query("SELECT COUNT(*) FROM graph_templates WHERE name LIKE 'template%'")->fetchColumn())->toBe(1)
		->and(is_tree_branch_empty(1, 1))->toBeTrue();
});

test('a tree rule that adds a branch drops the cached visibility result', function () {
	expect(is_tree_branch_empty(1, 1))->toBeFalse();

	// the graph leaves the branch without going through a writer that clears the result
	TreeSqliteFixture::$pdo->exec('DELETE FROM graph_tree_items WHERE id = 2');

	expect(is_tree_branch_empty(1, 1))->toBeFalse();

	[$tree_id, $branch_id] = automation_tree_rule_create_tree(
		['name' => 'Fixture tree', 'sort_type' => 1],
		[['title' => 'branch'], ['title' => 'rule branch']]
	);

	expect($tree_id)->toBe(1)
		->and((int) $branch_id)->toBeGreaterThan(0)
		->and(TreeSqliteFixture::childTitles(1))->toBe(['rule branch'])
		->and(is_tree_branch_empty(1, 1))->toBeTrue();
});

/**
 * Run tree.php's form_actions() for the given action on tree 1.
 */
function run_tree_action(string $action) : void {
	$GLOBALS['fixture_request'] = ['drp_action' => $action, 'selected_items' => [1]];

	try {
		form_actions();
	} catch (FormActionsDone $done) {
		expect($done->getMessage())->toBe('Location: tree.php');

		return;
	}

	throw new \LogicException('form_actions() did not redirect');
}

test('a tree deleted from the list empties its cached branches', function () {
	expect(is_tree_branch_empty(1, 1))->toBeFalse();

	run_tree_action('1');

	expect(TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree')->fetchColumn())->toBe(0)
		->and(is_tree_branch_empty(1, 1))->toBeTrue();
});

test('publishing or un-publishing a tree drops the cached visibility result', function (string $action, string $enabled) {
	TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_tree ADD COLUMN last_modified TEXT');
	TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_tree ADD COLUMN modified_by INTEGER');
	TreeSqliteFixture::$pdo->exec("UPDATE graph_tree SET enabled = 'x'");

	expect(is_tree_branch_empty(1, 1))->toBeFalse();

	// the graph leaves the branch without going through a writer that clears the result
	TreeSqliteFixture::$pdo->exec('DELETE FROM graph_tree_items WHERE id = 2');

	expect(is_tree_branch_empty(1, 1))->toBeFalse();

	run_tree_action($action);

	expect(TreeSqliteFixture::$pdo->query('SELECT enabled FROM graph_tree WHERE id = 1')->fetchColumn())->toBe($enabled)
		->and(is_tree_branch_empty(1, 1))->toBeTrue();
})->with([
	'publish'    => ['2', 'on'],
	'un-publish' => ['3', 'off'],
]);

/**
 * The body of function $name in $file, from its signature to its closing brace.
 */
function function_body(string $file, string $name) : string {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	expect(preg_match('/^function ' . $name . '\(.*?^}$/ms', $source, $match))->toBe(1);

	return $match[0];
}

test('every writer of tree rows clears the visibility result', function (string $file, string $name) {
	$body = function_body($file, $name);

	$write = strrpos($body, 'graph_tree_items');
	$reset = strrpos($body, 'reset_tree_visible_branches();');

	// the reset follows the last write of tree rows
	expect($write)->not->toBeFalse()
		->and($reset)->not->toBeFalse()
		->and($reset)->toBeGreaterThan($write);
})->with([
	'graph removal'               => ['lib/api_graph.php', 'api_graph_remove'],
	'graph removal in bulk'       => ['lib/api_graph.php', 'api_graph_remove_multi'],
	'device removal'              => ['lib/api_device.php', 'api_device_remove'],
	'device removal in bulk'      => ['lib/api_device.php', 'api_device_remove_multi'],
	'deleted device purge'        => ['lib/api_device.php', 'api_device_purge_deleted_devices'],
	'graph to template'           => ['lib/template.php', 'graph_to_graph_template'],
	'tree rule branch creation'   => ['lib/api_automation.php', 'automation_tree_rule_create_tree'],
]);
