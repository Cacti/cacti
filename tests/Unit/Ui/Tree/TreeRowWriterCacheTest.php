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

require_once dirname(__DIR__, 3) . '/Helpers/TreeSqliteFixture.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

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

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/api_graph.php', 'api_graph_remove_multi', __NAMESPACE__);

beforeEach(function () {
	$GLOBALS['settings_user'] = [];
	$_SESSION                 = [SESS_USER_ID => USER];

	TreeSqliteFixture::reset(20000);
	TreeSqliteFixture::$pdo->exec('CREATE TABLE IF NOT EXISTS graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER)');
	TreeSqliteFixture::$pdo->exec('CREATE TABLE IF NOT EXISTS reports_items (id INTEGER PRIMARY KEY, local_graph_id INTEGER)');
	TreeSqliteFixture::$pdo->exec('INSERT INTO host (id, site_id) VALUES (999, 0)');
	TreeSqliteFixture::insert('graph_tree', [['id' => 1, 'name' => 'Fixture tree']]);
	TreeSqliteFixture::insert('graph_local', [['id' => 50, 'host_id' => 999]]);
	TreeSqliteFixture::insert('graph_templates_graph', [['local_graph_id' => 50, 'title_cache' => 'g50']]);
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

/**
 * The body of function $name in $file, from its signature to its closing brace.
 */
function function_body(string $file, string $name) : string {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $file);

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
