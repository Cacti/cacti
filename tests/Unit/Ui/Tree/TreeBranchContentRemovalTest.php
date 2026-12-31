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

namespace CactiTreeBranchContentRemovalFixture;

use PDO;
use TreeSqliteFixture;

/*
 * api_tree_delete_node() removes a branch only after the branch's content is
 * gone. A content removal that fails, or whose commit is refused, must keep
 * the branch and log the failure. The tree code runs unchanged against the
 * SQLite fixture.
 */

require_once dirname(__DIR__, 3) . '/Helpers/TreeSqliteFixture.php';

beforeEach(function () {
	$GLOBALS['settings_user'] = [];
	$_SESSION                 = [SESS_USER_ID => 3];

	TreeSqliteFixture::reset(20000);

	// the branch delete also removes the report items that pointed at the removed rows
	TreeSqliteFixture::$pdo->exec('CREATE TABLE reports_items (id INTEGER PRIMARY KEY, item_type INTEGER NOT NULL DEFAULT 0,
		tree_id INTEGER NOT NULL DEFAULT 0, branch_id INTEGER NOT NULL DEFAULT 0, local_graph_id INTEGER NOT NULL DEFAULT 0)');

	TreeSqliteFixture::insert('graph_tree', [['id' => 1, 'name' => 'Fixture tree']]);
	TreeSqliteFixture::user(3);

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

		// SQLite keeps a transaction open after a refused commit; end it if the code under test did not
		if ($pdo->inTransaction()) {
			$pdo->rollBack();
		}

		api_tree_delete_node(1, 'tbranch:10');

		expect(branch_rows())->toContain(10);
	} finally {
		unlink($log);
	}
});
