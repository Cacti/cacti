<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the unchanged tree.php form_actions() for one drop-down action
 * (delete, publish or unpublish) after the visible branches of the tree were
 * cached, and checks at shutdown that the action changed the trees and dropped
 * that cache, so the next visibility check in the request reads the new state.
 *
 *   php TreeActionsCacheReset.php delete|publish|unpublish
 */

namespace CactiTreeActionsCacheReset;

use RuntimeException;
use TreeSqliteFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/Helpers/TreeSqliteFixture.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$actions = ['delete' => '1', 'publish' => '2', 'unpublish' => '3'];
$action  = $argv[1] ?? '';

if (!isset($actions[$action])) {
	fwrite(STDERR, "Usage: TreeActionsCacheReset.php delete|publish|unpublish\n");

	exit(2);
}

// The POST token check is not under test; the action must still ask for it.
function csrf_require_post() : void {
	$GLOBALS['tree_action_token_checks'] = ($GLOBALS['tree_action_token_checks'] ?? 0) + 1;
}

// The real form exits after redirecting. Check persisted state at shutdown,
// before the coverage writer runs, so an early exit cannot pass this contract.
register_shutdown_function(static function () use ($action) : void {
	try {
		$tree   = TreeSqliteFixture::$pdo->query('SELECT enabled FROM graph_tree WHERE id = 1')->fetchColumn();
		$items  = (int) TreeSqliteFixture::$pdo->query('SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = 1')->fetchColumn();
		$wanted = ['delete' => [false, 0], 'publish' => ['on', 2], 'unpublish' => ['off', 2]][$action];

		if ($tree !== $wanted[0] || $items !== $wanted[1]) {
			throw new RuntimeException('The ' . $action . ' action did not change the tree.');
		}

		if (tree_visible_branches_cache() !== []) {
			throw new RuntimeException('The ' . $action . ' action left the cached visible branches in place.');
		}

		// the next check reads the tree again: nothing is left to see once it is deleted
		$visible = get_tree_visible_branches(1, 3);

		if (isset($visible[1]) !== ($action !== 'delete')) {
			throw new RuntimeException('The visible branches after the ' . $action . ' action are wrong.');
		}

		if (($GLOBALS['tree_action_token_checks'] ?? 0) !== 1) {
			throw new RuntimeException('The ' . $action . ' action did not require a POST token.');
		}
		print json_encode(['assertions' => 5, 'passed' => true], JSON_THROW_ON_ERROR) . "\n";
	} finally {
		TreeSqliteFixture::restore();
	}
});
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

$_SESSION = [SESS_USER_ID => 3];
TreeSqliteFixture::reset();
TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_tree ADD COLUMN last_modified TEXT');
TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_tree ADD COLUMN modified_by INTEGER');
// the acting user owns the tree, so the selection passes the ownership filter
TreeSqliteFixture::$pdo->exec('ALTER TABLE graph_tree ADD COLUMN user_id INTEGER');
TreeSqliteFixture::$pdo->exec("INSERT INTO graph_tree (id, name, enabled, user_id) VALUES (1, 'Fixture tree', 'off', 3)");
TreeSqliteFixture::$pdo->exec('INSERT INTO host (id, site_id) VALUES (999, 0)');
TreeSqliteFixture::insert('graph_local', [['id' => 50, 'host_id' => 999]]);
TreeSqliteFixture::insert('graph_templates_graph', [['local_graph_id' => 50, 'title_cache' => 'g50']]);
TreeSqliteFixture::user(3);
TreeSqliteFixture::items([
	['id' => 1, 'parent' => 0, 'graph_tree_id' => 1, 'title' => 'branch'],
	['id' => 2, 'parent' => 1, 'graph_tree_id' => 1, 'local_graph_id' => 50],
]);

// publishing starts from an unpublished tree, the other actions from a published one
if ($action !== 'publish') {
	TreeSqliteFixture::$pdo->exec("UPDATE graph_tree SET enabled = 'on' WHERE id = 1");
}
// the stand-in database has no NOW(), which the publish actions stamp the tree with
TreeSqliteFixture::$pdo->sqliteCreateFunction('NOW', static fn () : string => date('Y-m-d H:i:s'), 0);

// cache what the user may see now, as a page that checked visibility before the action would
if (!isset(get_tree_visible_branches(1, 3)[1]) || tree_visible_branches_cache() === []) {
	throw new RuntimeException('The visible branches were not cached before the action.');
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$_REQUEST                  = $_POST = [
	'drp_action'     => $actions[$action],
	'selected_items' => serialize(['1']),
];
$_CACTI_REQUEST = [];
cacti_fixture_source_function(dirname(__DIR__, 3) . '/tree.php', 'form_actions', __NAMESPACE__);
form_actions();
