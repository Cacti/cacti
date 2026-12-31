<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Tree, graph, template and aggregate fixes ported from #9018 (#9074), run
 * through the real db_* layer against a SQLite database.
 *
 * tests/Unit/Core/TreeDeviceTemplateAggregateAlgoTest.php drives most of these
 * functions in a child process with faked queries. These tests call the
 * production functions in-process with the real database layer instead, so
 * each statement, including the multi-line SQL arguments, is measured where it
 * runs and the stored rows prove the result.
 */

require_once dirname(__DIR__) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/lib/api_tree.php';
require_once dirname(__DIR__, 2) . '/lib/api_automation.php';
require_once dirname(__DIR__, 2) . '/lib/data_query.php';
require_once dirname(__DIR__, 2) . '/lib/html_tree.php';
require_once dirname(__DIR__, 2) . '/lib/api_aggregate.php';
require_once dirname(__DIR__, 2) . '/lib/api_data_source.php';
require_once dirname(__DIR__, 2) . '/lib/api_graph.php';
require_once dirname(__DIR__, 2) . '/lib/template.php';

beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default, $_SESSION ?? null];

	$database_hostname = 'tree-integration';
	$database_port     = 0;
	$database_default  = 'tree-integration';

	$this->db = new FakeMySQLPDO();
	$this->db->exec("CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '')");
	$this->db->exec("CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '',
		enabled TEXT NOT NULL DEFAULT 'on', sort_type INTEGER NOT NULL DEFAULT 1, sequence INTEGER NOT NULL DEFAULT 0)");
	$this->db->exec("CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY AUTOINCREMENT,
		parent INTEGER NOT NULL DEFAULT 0, position INTEGER NOT NULL DEFAULT 0,
		graph_tree_id INTEGER NOT NULL DEFAULT 0, local_graph_id INTEGER NOT NULL DEFAULT 0,
		title TEXT NOT NULL DEFAULT '', host_id INTEGER NOT NULL DEFAULT 0, site_id INTEGER NOT NULL DEFAULT 0,
		host_grouping_type INTEGER NOT NULL DEFAULT 1, sort_children_type INTEGER NOT NULL DEFAULT 0)");
	$this->db->exec("CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '')");
	$this->db->exec("CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT NOT NULL DEFAULT '', hostname TEXT NOT NULL DEFAULT '',
		status INTEGER NOT NULL DEFAULT 0, host_template_id INTEGER NOT NULL DEFAULT 0, site_id INTEGER NOT NULL DEFAULT 0,
		poller_id INTEGER NOT NULL DEFAULT 1, disabled TEXT NOT NULL DEFAULT '', deleted TEXT NOT NULL DEFAULT '',
		location TEXT NOT NULL DEFAULT '')");
	$this->db->exec("CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY AUTOINCREMENT, local_graph_id INTEGER,
		graph_template_id INTEGER NOT NULL DEFAULT 0, title_cache TEXT NOT NULL DEFAULT '',
		width INTEGER NOT NULL DEFAULT 700, height INTEGER NOT NULL DEFAULT 200)");

	$this->db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');

	$database_sessions = ["$database_hostname:$database_port:$database_default" => $this->db];

	// db_table_exists() caches its answer per process, so whether read_user_setting() reaches
	// settings_user depends on earlier tests; serve the settings these paths read from the session
	$_SESSION = [
		SESS_USER_ID    => 1,
		SESS_TREE_PERMS => [1 => true],
		OPTIONS_USER    => ['hide_disabled' => '', 'show_aggregates' => 'on', 'expand_hosts' => ''],
	];
});

// Restore the default connection: later tests must not reach this SQLite handle.
afterEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default, $session] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

$treeRows = static function (PDO $db, int $parent) : array {
	return $db->query('SELECT title FROM graph_tree_items WHERE parent = ' . $parent . ' ORDER BY position, id')->fetchAll(PDO::FETCH_COLUMN);
};

$seedTree = static function (PDO $db, int $sort_type, array $items) : void {
	$db->exec("INSERT INTO graph_tree (id, name, sort_type) VALUES (1, 'Main', $sort_type)");

	$insert = $db->prepare('INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id, sort_children_type) VALUES (?, ?, ?, 1, ?, ?, ?)');

	foreach ($items as $item) {
		$insert->execute([$item[0], $item[1], $item[2], $item[3], $item[4] ?? 0, $item[5] ?? TREE_ORDERING_INHERIT]);
	}
};

// A viewer with allow-by-default policies and no explicit permission rows.
$seedViewer = static function (PDO $db, int $user) : void {
	// the row-count cache stamps rows with MySQL's FROM_UNIXTIME()
	$db->sqliteCreateFunction('FROM_UNIXTIME', static fn (mixed $time) : string => gmdate('Y-m-d H:i:s', (int) $time), 1);
	// the graph permission queries classify graphs with MySQL's IF()
	$db->sqliteCreateFunction('IF', static fn (mixed $condition, mixed $then, mixed $else) : mixed => $condition ? $then : $else, 3);

	$policies = 'policy_graphs INTEGER DEFAULT 1, policy_trees INTEGER DEFAULT 1, policy_hosts INTEGER DEFAULT 1,
		policy_graph_templates INTEGER DEFAULT 1, show_tree TEXT DEFAULT \'on\', show_list TEXT DEFAULT \'on\',
		show_preview TEXT DEFAULT \'on\', graph_settings TEXT DEFAULT \'on\'';

	$db->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT DEFAULT 'on', $policies)");
	$db->exec("CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT DEFAULT 'on', $policies)");
	$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
	$db->exec('CREATE TABLE user_auth_row_cache (user_id INTEGER, class TEXT, hash TEXT, total_rows INTEGER, time TEXT DEFAULT CURRENT_TIMESTAMP)');
	$db->exec("INSERT INTO user_auth (id, username) VALUES ($user, 'viewer')");

	$db->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER DEFAULT 0, graph_template_id INTEGER DEFAULT 0,
		snmp_query_id INTEGER DEFAULT 0, snmp_query_graph_id INTEGER DEFAULT 0, snmp_index TEXT DEFAULT \'\')');
	$db->exec("CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT DEFAULT '')");
	$db->exec("CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT DEFAULT '')");
	$db->exec("CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, name TEXT DEFAULT '')");
	$db->exec('CREATE TABLE aggregate_graphs (id INTEGER PRIMARY KEY, local_graph_id INTEGER)');
	$db->exec('CREATE TABLE aggregate_graphs_items (aggregate_graph_id INTEGER, local_graph_id INTEGER, sequence INTEGER)');
};

test('new branches, copies and saved items are placed by the tree ordering (#9018)', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_ALPHABETIC, [[10, 0, 1, 'Bravo'], [11, 0, 2, 'Delta'], [12, 0, 3, 'Echo']]);
	$this->db->exec("INSERT INTO host (id, description) VALUES (7, 'core-switch')");

	ob_start();
	$created = api_tree_create_node(1, 'tbranch:0', 99, 'Charlie');
	api_tree_copy_node(1, 'thost:7', 'tbranch:0', 99);
	ob_end_clean();

	// renaming Echo through the edit form moves it to the front
	$saved = api_tree_item_save(12, 1, TREE_ITEM_TYPE_HEADER, 0, 'Alpha', 0, 0, 0, HOST_GROUPING_GRAPH_TEMPLATE, TREE_ORDERING_INHERIT, false);

	expect($created)->toBeTrue()
		->and($saved)->toBe(12)
		// branches sort alphabetically ahead of the copied device
		->and($treeRows($this->db, 0))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta', '']);
});

test('the editor rejects stale parents and missing copy sources without inserting rows', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'Main'], [2, 1, 1, '', 7]]);
	$this->db->exec("INSERT INTO host (id, deleted) VALUES (7, ''), (8, 'on');
		CREATE TABLE graph_local (id INTEGER PRIMARY KEY);
		INSERT INTO graph_tree (id, name) VALUES (2, 'Other');
		INSERT INTO graph_tree_items (id, graph_tree_id, title) VALUES (3, 2, 'Other')");

	foreach (['tbranch:2', 'tbranch:3', 'tbranch:99', 'thost:7'] as $parent) {
		expect(api_tree_create_node(1, $parent, 0, 'Orphan'))->toBeFalse()
			->and(api_tree_copy_node(1, 'thost:7', $parent, 0))->toBeFalse();
	}

	foreach (['tbranch:3', 'thost:7_tsite:5', 'thost:8', 'thost:99', 'tsite:99', 'tgraph:99'] as $source) {
		expect(api_tree_copy_node(1, $source, '#', 0))->toBeFalse();
	}

	expect((int) $this->db->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(3);
});

test('manual creation and repeated copies preserve jsTree indexes and sibling identities', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 0, 2, 'B'], [3, 1, 2, '', 8], [4, 1, 3, '', 9]]);
	$this->db->exec('INSERT INTO host (id) VALUES (7), (8), (9);
		INSERT INTO sites (id) VALUES (5);
		CREATE TABLE graph_local (id INTEGER PRIMARY KEY);
		INSERT INTO graph_local VALUES (6);
		INSERT INTO graph_templates_graph (local_graph_id) VALUES (6)');

	ob_start();
	api_tree_create_node(1, '#', 1, 'A');
	api_tree_copy_node(1, 'thost:7', 'tbranch:1', 1);
	api_tree_copy_node(1, 'thost:7', 'tbranch:1', 0);
	api_tree_copy_node(1, 'tbranch:1', 'tbranch:2', 0);
	api_tree_copy_node(1, 'tsite:5', 'tbranch:2', 1);
	api_tree_copy_node(1, 'tgraph:6', 'tbranch:2', 2);
	ob_end_clean();

	expect($treeRows($this->db, 0))->toBe(['A', 'A (1)', 'B'])
		->and($this->db->query('SELECT host_id FROM graph_tree_items WHERE parent = 1 ORDER BY position')->fetchAll(PDO::FETCH_COLUMN))->toBe([8, 7, 9])
		->and($treeRows($this->db, 2))->toBe(['A', '', ''])
		->and((int) $this->db->query('SELECT SUM(site_id + local_graph_id) FROM graph_tree_items WHERE parent = 2')->fetchColumn())->toBe(11);
});

test('the editor preserves unique siblings and reorders a renamed header', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_ALPHABETIC, [
		[1, 0, 1, 'East'], [2, 0, 2, 'West'], [3, 1, 1, 'Site'], [4, 2, 1, 'Site'],
		[5, 1, 2, '', 7], [6, 2, 2, '', 7],
	]);

	expect(api_tree_move_node(1, 'tbranch:4', 'tbranch:1', 0))->toBeFalse()
		->and(api_tree_move_node(1, 'tbranch:6_thost:7', 'tbranch:1', 0))->toBeFalse();

	ob_start();
	api_tree_rename_node(1, 'tbranch:2', 'East');
	$reply = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
	expect($reply['result'])->toBe('false')->and($reply['text'])->toBe('West');

	ob_start();
	api_tree_rename_node(1, 'tbranch:2', 'Central');
	ob_end_clean();
	expect($treeRows($this->db, 0))->toBe(['Central', 'East'])
		->and($treeRows($this->db, 2))->toBe(['Site', '']);
});

test('deleting a branch removes every nested branch and leaf beneath it (#9018)', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [
		[10, 0, 1, 'Doomed'], [11, 0, 2, 'Kept'],
		[20, 10, 1, 'Child branch'], [21, 10, 2, 'Device leaf', 5], [30, 20, 1, 'Grandchild'],
		[40, 11, 1, 'Kept child'],
	]);

	$this->db->exec('CREATE TABLE reports_items (id INTEGER PRIMARY KEY, item_type INTEGER, tree_id INTEGER, branch_id INTEGER)');
	$this->db->exec('INSERT INTO reports_items VALUES (1,3,1,10), (2,3,1,30), (3,3,1,40), (4,3,1,0), (5,3,2,0), (6,1,1,10)');

	api_tree_delete_node(1, 'tbranch:10');

	expect($this->db->query('SELECT id FROM reports_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe([3, 4, 5, 6]);

	expect(array_map('intval', $this->db->query('SELECT id FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)))->toBe([11, 40]);

	expect(api_tree_delete_tree(1))->toBeTrue()
		->and($this->db->query('SELECT id FROM reports_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe([5, 6])
		->and((int) $this->db->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(0)
		->and((int) $this->db->query('SELECT COUNT(*) FROM graph_tree')->fetchColumn())->toBe(0);
});

test('a failed deletion rolls back both the subtree and its report items', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'Parent'], [2, 1, 1, 'Child']]);
	$this->db->exec("CREATE TABLE reports_items (item_type INTEGER, tree_id INTEGER, branch_id INTEGER);
		INSERT INTO reports_items VALUES (3, 1, 1), (3, 1, 2);
		CREATE TRIGGER prevent_delete BEFORE DELETE ON graph_tree_items WHEN OLD.id = 1
		BEGIN SELECT RAISE(ABORT, 'parent in use'); END");

	api_tree_delete_node(1, 'tbranch:1');

	expect($this->db->inTransaction())->toBeFalse()
		->and((int) $this->db->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(2)
		->and((int) $this->db->query('SELECT COUNT(*) FROM reports_items')->fetchColumn())->toBe(2)
		->and(api_tree_delete_tree(1))->toBeFalse()
		->and($this->db->inTransaction())->toBeFalse()
		->and((int) $this->db->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(2)
		->and((int) $this->db->query('SELECT COUNT(*) FROM reports_items')->fetchColumn())->toBe(2);
});

test('a failed position update rolls back the deletion and its report reference', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'First'], [2, 0, 2, 'Second']]);
	$this->db->exec("CREATE TABLE reports_items (item_type INTEGER, tree_id INTEGER, branch_id INTEGER);
		INSERT INTO reports_items VALUES (3, 1, 1);
		CREATE TRIGGER keep_position BEFORE UPDATE OF position ON graph_tree_items
		BEGIN SELECT RAISE(ABORT, 'position is locked'); END");

	api_tree_delete_node(1, 'tbranch:1');
	expect($this->db->inTransaction())->toBeFalse()
		->and($treeRows($this->db, 0))->toBe(['First', 'Second'])
		->and($this->db->query('SELECT branch_id FROM reports_items')->fetchColumn())->toBe(1);
});

test('a failed descendant write preserves the entire branch and its reports', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 1, 1, 'B'], [3, 2, 1, 'C']]);
	$this->db->exec("CREATE TABLE reports_items (item_type INTEGER, tree_id INTEGER, branch_id INTEGER);
		INSERT INTO reports_items VALUES (3, 1, 3);
		CREATE TRIGGER keep_child BEFORE DELETE ON graph_tree_items WHEN OLD.id = 3
		BEGIN SELECT RAISE(ABORT, 'preserve child'); END");

	api_tree_delete_node(1, 'tbranch:1');
	api_tree_delete_node(1, 'tbranch:99');

	expect((int) $this->db->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(3)
		->and((int) $this->db->query('SELECT branch_id FROM reports_items')->fetchColumn())->toBe(3)
		->and($this->db->inTransaction())->toBeFalse();
});

test('moving a node renumbers its new siblings and re-sorts inheriting subtrees by the new parent ordering (#9018)', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [
		// root siblings in manual order
		[1, 0, 1, 'A', 0, TREE_ORDERING_NONE], [2, 0, 2, 'B', 0, TREE_ORDERING_NONE], [3, 0, 3, 'C', 0, TREE_ORDERING_NONE],
		[4, 0, 4, 'Numeric parent', 0, TREE_ORDERING_NUMERIC],
		// M inherits; its branch "10" inherits too, so both re-sort numerically under the new parent
		[5, 1, 1, 'M'], [6, 5, 1, '100'], [7, 5, 2, '9'], [8, 5, 3, '10'],
		[9, 8, 1, '20'], [12, 8, 2, '3'], [13, 8, 3, '1'],
		// E keeps its own manual ordering wherever it moves
		[14, 2, 1, 'E', 0, TREE_ORDERING_NONE], [15, 14, 1, '2'], [16, 14, 2, '1'],
	]);

	// jstree positions are zero based: put C first among the root branches
	api_tree_move_node(1, 'tbranch:3', '#', 0);
	api_tree_move_node(1, 'tbranch:5', 'tbranch:4', 0);
	api_tree_move_node(1, 'tbranch:14', 'tbranch:4', 1);

	expect($treeRows($this->db, 0))->toBe(['C', 'A', 'B', 'Numeric parent'])
		->and($treeRows($this->db, 5))->toBe(['9', '10', '100'])
		->and($treeRows($this->db, 8))->toBe(['1', '3', '20'])
		->and($treeRows($this->db, 14))->toBe(['2', '1']);
});

test('api_tree_move_node renumbers siblings within the same tree only (#9018)', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[10, 0, 3, 'Last'], [20, 0, 1, 'First'], [21, 0, 2, 'Second']]);
	$this->db->exec("INSERT INTO graph_tree (id, name) VALUES (2, 'Other')");
	$this->db->exec("INSERT INTO graph_tree_items (id, graph_tree_id, title, position) VALUES (22, 2, 'Unrelated', 1)");

	api_tree_move_node(1, 'tbranch:10', 'tbranch:0', 0);

	expect($this->db->query('SELECT id, position FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR))
		->toBe([10 => 1, 20 => 2, 21 => 3, 22 => 1]);
});

test('manual moves retain the requested index in both directions', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 0, 2, 'B'], [3, 0, 3, 'C'], [4, 0, 4, 'D']]);

	foreach (range(0, 3) as $from) {
		foreach (range(0, 3) as $to) {
			$this->db->exec('UPDATE graph_tree_items SET position = id');
			$expected = ['A', 'B', 'C', 'D'];
			$moved    = array_splice($expected, $from, 1);
			array_splice($expected, $to, 0, $moved);
			api_tree_move_node(1, 'tbranch:' . ($from + 1), '#', $to);

			expect($treeRows($this->db, 0))->toBe($expected);
		}
	}
});

test('delete then insert preserves every manual jsTree index', function (string $operation) use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, []);
	$this->db->exec('CREATE TABLE reports_items (item_type INTEGER, tree_id INTEGER, branch_id INTEGER)');
	$this->db->exec("INSERT INTO host (id, description) VALUES (7, 'Device')");
	$insert = $this->db->prepare('INSERT INTO graph_tree_items (id, graph_tree_id, title, position) VALUES (?, 1, ?, ?)');

	for ($size = 2; $size <= 6; $size++) {
		$ids = range(1, $size);

		foreach ($ids as $deleted) {
			for ($index = 0; $index < $size; $index++) {
				$this->db->exec('DELETE FROM graph_tree_items');
				$expected = [];

				foreach ($ids as $id) {
					$insert->execute([$id, 'Branch ' . $id, $id]);

					if ($id !== $deleted) {
						$expected[] = 'Branch ' . $id;
					}
				}

				api_tree_delete_node(1, 'tbranch:' . $deleted);
				$positions = fn () => $this->db->query('SELECT position FROM graph_tree_items ORDER BY position')->fetchAll(PDO::FETCH_COLUMN);
				expect($positions())->toBe(range(1, $size - 1));

				// Existing trees can also have gaps from earlier edits.
				$this->db->exec('UPDATE graph_tree_items SET position = 2 * position');
				ob_start();

				if ($operation === 'create') {
					api_tree_create_node(1, '#', $index, 'New');
				} else {
					api_tree_copy_node(1, 'thost:7', '#', $index);
				}

				ob_end_clean();
				array_splice($expected, $index, 0, [$operation === 'create' ? 'New' : '']);
				expect($treeRows($this->db, 0))->toBe($expected)
					->and($positions())->toBe($ids);
			}
		}
	}
})->with(['create', 'copy']);

test('moving between manual parents closes the old gap and keeps mixed item order', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [
		[1, 0, 1, 'Source'], [2, 0, 2, 'Destination'],
		[3, 1, 1, '', 7], [4, 1, 2, 'Remaining'], [5, 2, 1, 'Last'],
	]);
	$this->db->exec("INSERT INTO host (id, description) VALUES (7, 'Device')");
	expect(api_tree_move_node(1, 'tbranch:3_thost:7', 'tbranch:2', 0))->toBeTrue()
		->and($treeRows($this->db, 2))->toBe(['', 'Last'])
		->and($this->db->query('SELECT position FROM graph_tree_items WHERE id = 4')->fetchColumn())->toBe(1);
});

test('a failed alphabetical sort rolls back the new branch', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_ALPHABETIC, [[1, 0, 1, 'B'], [2, 0, 2, 'C']]);
	$this->db->exec("CREATE TRIGGER keep_position BEFORE UPDATE OF position ON graph_tree_items WHEN OLD.id = 1
		BEGIN SELECT RAISE(ABORT, 'position is locked'); END");

	expect(api_tree_create_node(1, '#', 2, 'A'))->toBeFalse()
		->and($this->db->inTransaction())->toBeFalse()
		->and($treeRows($this->db, 0))->toBe(['B', 'C']);
});

test('a failed sibling update rolls back inserts and cross-parent moves', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [
		[1, 0, 1, 'Source'], [2, 0, 2, 'Destination'], [3, 1, 1, 'Moved'], [4, 1, 2, 'Kept'],
	]);
	$this->db->exec("INSERT INTO host (id, description) VALUES (7, 'Device');
		CREATE TRIGGER keep_position BEFORE UPDATE OF position ON graph_tree_items WHEN OLD.id = 4
		BEGIN SELECT RAISE(ABORT, 'position is locked'); END");
	$snapshot = fn () => $this->db->query('SELECT * FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
	$before   = $snapshot();

	expect(api_tree_create_node(1, 'tbranch:1', 0, 'New'))->toBeFalse()
		->and(api_tree_copy_node(1, 'thost:7', 'tbranch:1', 0))->toBeFalse()
		->and(api_tree_move_node(1, 'tbranch:3', 'tbranch:2', 0))->toBeFalse()
		->and($this->db->inTransaction())->toBeFalse()
		->and($snapshot())->toBe($before);
});

test('tree moves reject cyclic, stale, leaf and foreign destinations without changing siblings', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [
		[1, 0, 1, 'A', 0, TREE_ORDERING_NONE], [2, 1, 1, 'B', 0, TREE_ORDERING_NONE],
		[3, 2, 1, 'C', 0, TREE_ORDERING_NONE], [4, 0, 2, 'Device', 8],
	]);
	$this->db->exec("INSERT INTO graph_tree (id, name) VALUES (2, 'Other')");
	$this->db->exec("INSERT INTO graph_tree_items (id, graph_tree_id, title) VALUES (5, 2, 'Elsewhere')");
	$rows   = fn () => $this->db->query('SELECT id, parent, position FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
	$before = $rows();

	foreach ([3, 1, 4, 5, 999] as $parent) {
		api_tree_move_node(1, 'tbranch:1', 'tbranch:' . $parent, 0);
		expect($rows())->toBe($before);
	}

	api_tree_move_node(1, 'tbranch:5', '#', 0);
	expect($rows())->toBe($before);
});

test('imported branches round trip within the target tree even when root names repeat', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'Region']]);
	$this->db->exec("INSERT INTO graph_tree (id, name) VALUES (2, 'Other')");
	$path            = [['title' => 'Region'], ['title' => 'West']];
	[$tree, $branch] = automation_tree_rule_create_tree(['name' => 'Other'], $path);

	expect((int) $tree)->toBe(2)
		->and(api_tree_valid_parent($tree, $branch))->toBeTrue()
		->and(array_column(automation_device_rule_export_branches($tree, $branch), 'title'))->toBe(['Region', 'West'])
		->and(automation_tree_rule_create_tree(['name' => 'Other'], $path))->toEqual([$tree, $branch]);
});

test('automation rejects partial, cyclic and ambiguous paths but keeps a real root', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [
		[1, 99, 1, 'Detached'], [2, 3, 1, 'Cycle'], [3, 2, 1, 'Cycle child'],
		[4, 0, 1, '', 7], [5, 0, 2, 'Repeated'], [6, 0, 3, 'Repeated'],
	]);

	$this->db->exec('CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, hash TEXT)');

	foreach ([1, 2, 4, 99] as $id) {
		$path = automation_device_rule_export_branches(1, $id);
		$rule = ['hash' => 'detached', 'name' => 'Detached', 'tree_item_id' => $id,
			'tree_data'    => ['name' => 'Main', 'sort_type' => 1], 'tree_branch_data' => $path];

		expect($path)->toBeEmpty()
			->and(automation_tree_rule_import(['tree_rules' => [$rule]], true)['failure'])->not->toBeEmpty();
	}

	expect(automation_tree_rule_create_tree(['name' => 'Main'], [['title' => 'Repeated']]))->toBe([0, 0])
		->and(automation_import_tree_path(['tree_item_id' => 0, 'tree_data' => ['name' => 'Main'], 'tree_branch_data' => []]))->toEqual([1, 0]);

	$this->db->exec("INSERT INTO graph_tree (id, name) VALUES (2, 'Main')");
	expect(automation_tree_rule_create_tree(['name' => 'Main'], [['title' => 'New']]))->toBe([0, 0])
		->and((int) $this->db->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(6);
});

test('an imported branch takes its requested rank exactly once', function () use ($seedTree, $treeRows) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 0, 2, 'C']]);

	foreach ([1, 2] as $pass) {
		automation_tree_rule_create_tree(['name' => 'Main'], [['title' => 'B', 'position' => 2]]);
		expect($treeRows($this->db, 0))->toBe(['A', 'B', 'C'])
			->and($this->db->query('SELECT position FROM graph_tree_items ORDER BY position')->fetchAll(PDO::FETCH_COLUMN))->toBe([1, 2, 3]);
	}
});

test('a failed tree import leaves the existing device rule mapping intact', function () : void {
	$this->db->exec("CREATE TABLE host_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT);
		INSERT INTO host_template VALUES (1, 'host', 'Router');
		CREATE TABLE automation_templates (id INTEGER PRIMARY KEY, hash TEXT, host_template INTEGER);
		INSERT INTO automation_templates VALUES (2, 'template', 1);
		CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, hash TEXT);
		CREATE TABLE automation_templates_rules (id INTEGER PRIMARY KEY, hash TEXT, template_id INTEGER, rule_type INTEGER, rule_id INTEGER);
		INSERT INTO automation_templates_rules VALUES (3, 'mapping', 2, 2, 123)");

	$result = automation_template_import(['device' => [[
		'hash'          => 'template',
		'host_template' => 'host',
		'graph_rules'   => [],
		'tree_rules'    => [['hash' => 'missing', 'name' => 'Missing', 'tree_item_id' => 99, 'tree_data' => ['name' => 'Main', 'sort_type' => 1], 'tree_branch_data' => []]],
		'device_rules'  => [['hash' => 'mapping', 'rule_type' => 2, 'rule_id' => 'missing']],
	]]], true);

	expect($result['failure'])->not->toBeEmpty()
		->and((int) $this->db->query('SELECT rule_id FROM automation_templates_rules WHERE id = 3')->fetchColumn())->toBe(123);
});

test('sorting a branch that no longer exists changes nothing (#9018)', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_ALPHABETIC, [[10, 0, 1, 'Zulu'], [11, 0, 2, 'Alpha']]);

	api_tree_sort_branch(999, 1, false, true);

	expect($this->db->query('SELECT title FROM graph_tree_items ORDER BY position')->fetchAll(PDO::FETCH_COLUMN))->toBe(['Zulu', 'Alpha']);
});

test('api_tree_get_main renders an enabled tree with batched branch counts and device statuses (#9018)', function () use ($seedTree, $seedViewer) : void {
	$user = 9074;

	$seedViewer($this->db, $user);
	$this->db->exec('INSERT INTO host (id, description, status) VALUES
		(101, \'recovering-host\', ' . HOST_RECOVERING . '), (102, \'error-host\', ' . HOST_ERROR . '), (103, \'nested-host\', ' . HOST_UP . ')');

	$seedTree($this->db, TREE_ORDERING_NONE, [[10, 0, 1, 'Core'], [11, 0, 2, 'r', 101], [12, 0, 3, 'e', 102], [20, 10, 1, 'n', 103]]);

	$_SESSION[SESS_USER_ID] = $user;

	ob_start();
	api_tree_get_main(1, -1);
	$html = (string) ob_get_clean();

	expect($html)->toContain("id='tree_anchor-1'")
		->and($html)->toContain("id='tbranch-10' class='jstree-closed'")
		->and($html)->toContain("class='deviceRecovering'")
		->and($html)->toContain("class='deviceError'")
		->and(get_device_leaf_class(103, 'not-a-status'))->toBe('')
		->and(get_device_leaf_class(103, 99))->toBe('');
});

test('get_host_graph_list labels each graph by its template and includes untemplated graphs when asked (#9018)', function () use ($seedViewer) : void {
	$user = 9074;

	$seedViewer($this->db, $user);
	$this->db->exec("INSERT INTO host (id, description) VALUES (101, 'router')");
	$this->db->exec("INSERT INTO graph_templates (id, name) VALUES (5, 'Traffic'), (9, 'CPU')");
	$this->db->exec('INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (1, 101, 5), (2, 101, 0), (3, 101, 9)');
	$this->db->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title_cache) VALUES
		(1, 5, 'router - Traffic'), (2, 0, 'router - Custom'), (3, 9, 'router - CPU')");

	$_SESSION[SESS_USER_ID] = $user;

	// with authentication on, every listing checks the session viewer's own permissions
	global $config;

	$saved_options = $config[OPTIONS_CLI] ?? null;

	$config[OPTIONS_CLI]['auth_method']       = '1';
	$config[OPTIONS_CLI]['graph_auth_method'] = '1';

	$names = static fn (array $graphs) : array => array_column($graphs, 'graph_template_name', 'local_graph_id');

	try {
		expect($names(get_host_graph_list(101, '5,0', -1, (string) HOST_GROUPING_GRAPH_TEMPLATE)))
			->toBe([2 => '(Non Graph Template)', 1 => 'Traffic'])
			->and($names(get_host_graph_list(101, '-1', -1, (string) HOST_GROUPING_GRAPH_TEMPLATE)))
			->toBe([3 => 'CPU', 2 => '(Non Graph Template)', 1 => 'Traffic'])
			// data query grouping falls back to the non-query graphs of the device
			->and(array_column(get_host_graph_list(101, '', 0, (string) HOST_GROUPING_DATA_QUERY_INDEX), 'data_query_name', 'local_graph_id'))
			->toBe([3 => 'Non Query Based', 2 => 'Non Query Based', 1 => 'Non Query Based']);
	} finally {
		if ($saved_options === null) {
			unset($config[OPTIONS_CLI]);
		} else {
			$config[OPTIONS_CLI] = $saved_options;
		}
	}
});

test('deleting graphs with their data sources keeps sources a surviving graph still uses (#9018)', function () use ($seedViewer) : void {
	$seedViewer($this->db, 9074);
	$this->db->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER, task_item_id INTEGER, hash TEXT DEFAULT \'\')');
	$this->db->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_source_path TEXT DEFAULT \'\')');
	$this->db->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER)');
	$this->db->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INTEGER DEFAULT 0)');
	$this->db->exec('CREATE TABLE reports_items (id INTEGER PRIMARY KEY, local_graph_id INTEGER)');
	$this->db->exec('CREATE TABLE data_input_data (data_template_data_id INTEGER)');
	$this->db->exec('CREATE TABLE poller_item (local_data_id INTEGER, host_id INTEGER, poller_id INTEGER)');
	$this->db->exec('CREATE TABLE data_debug (datasource INTEGER)');

	foreach (['daily', 'hourly', 'hourly_cache', 'hourly_last', 'monthly', 'weekly', 'yearly'] as $period) {
		$this->db->exec("CREATE TABLE data_source_stats_$period (local_data_id INTEGER)");
	}

	$this->db->exec('CREATE TABLE poller_output (local_data_id INTEGER)');
	$this->db->exec('CREATE TABLE poller_output_boost (local_data_id INTEGER)');

	// 500 feeds only graph 10; 501 also feeds surviving graph 12; 502 also feeds aggregate graph 900
	$this->db->exec('INSERT INTO graph_local (id) VALUES (10), (11), (12), (900)');
	$this->db->exec('INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (1, 900)');
	$this->db->exec('INSERT INTO data_local (id) VALUES (500), (501), (502)');
	$this->db->exec('INSERT INTO data_template_data (id, local_data_id) VALUES (1500, 500), (1501, 501), (1502, 502)');
	$this->db->exec('INSERT INTO data_template_rrd (id, local_data_id) VALUES (2500, 500), (2501, 501), (2502, 502)');
	$this->db->exec('INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES
		(1, 10, 2500), (2, 11, 2501), (3, 11, 2502), (4, 12, 2501), (5, 900, 2502)');

	$ids = [10, 11];
	api_delete_graphs($ids, 2, false);

	expect(array_map('intval', $this->db->query('SELECT local_data_id FROM data_template_data ORDER BY local_data_id')->fetchAll(PDO::FETCH_COLUMN)))->toBe([501])
		->and(array_map('intval', $this->db->query('SELECT id FROM graph_local ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)))->toBe([12, 900]);
});

test('the aggregate template graph form reads the graph template defaults, not a graph (#9018)', function () : void {
	// global_form.php binds its dropdown arrays as globals, so global_arrays.php must fill those
	global $struct_graph, $image_types, $rrd_axis_formatters, $rrd_legend_direction, $rrd_legend_position;

	$previous = [$struct_graph ?? null, $image_types ?? null, $rrd_axis_formatters ?? null, $rrd_legend_direction ?? null, $rrd_legend_position ?? null];

	// without a signed-in user the arrays skip their realm and external link lookups
	unset($_SESSION[SESS_USER_ID]);

	require dirname(__DIR__, 2) . '/include/global_arrays.php';
	require dirname(__DIR__, 2) . '/include/global_form.php';

	try {
		$fields  = array_keys(array_filter($struct_graph, static fn (array $field) : bool => $field['method'] != 'spacer'));
		$columns = implode(', ', array_map(static fn (string $field) : string => "$field TEXT DEFAULT ''", $fields));
		$toggles = implode(', ', array_map(static fn (string $field) : string => "t_$field TEXT DEFAULT ''", $fields));

		$this->db->exec('DROP TABLE graph_templates_graph');
		$this->db->exec("CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_id INTEGER, graph_template_id INTEGER, $columns)");
		$this->db->exec("CREATE TABLE aggregate_graph_templates_graph (aggregate_template_id INTEGER, $columns, $toggles)");
		$this->db->exec("CREATE TABLE graph_templates_gprint (id INTEGER PRIMARY KEY, name TEXT, gprint_text TEXT DEFAULT '')");

		// a graph made from the template must not be mistaken for the template itself
		$this->db->exec("INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, height, width) VALUES (1, 77, 5, '111', '222')");
		$this->db->exec("INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, height, width) VALUES (2, 0, 5, '200', '700')");
		$this->db->exec("INSERT INTO aggregate_graph_templates_graph (aggregate_template_id, height, t_height) VALUES (3, '400', 'on')");

		ob_start();
		draw_aggregate_template_graph_config(3, 5);
		$html = (string) ob_get_clean();
	} finally {
		[$struct_graph, $image_types, $rrd_axis_formatters, $rrd_legend_direction, $rrd_legend_position] = $previous;
	}

	expect($html)->toMatch("/id='height'[^>]*value='400'/")
		->and($html)->toMatch("/id='width'[^>]*value='700'/");
});

test('pruning all aggregates drops every orphaned member and its dangling items (#9018)', function () : void {
	$this->db->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY)');
	$this->db->exec('CREATE TABLE aggregate_graphs (id INTEGER PRIMARY KEY, local_graph_id INTEGER)');
	$this->db->exec('CREATE TABLE aggregate_graphs_items (aggregate_graph_id INTEGER, local_graph_id INTEGER, sequence INTEGER)');
	$this->db->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER, task_item_id INTEGER, graph_type_id INTEGER)');
	$this->db->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER)');

	// graph 11 is gone and belongs to both aggregates; the first aggregate still draws its source
	$this->db->exec('INSERT INTO graph_local (id) VALUES (10), (12), (900), (901)');
	$this->db->exec('INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (1, 900), (2, 901)');
	$this->db->exec('INSERT INTO aggregate_graphs_items VALUES (1, 10, 1), (1, 11, 2), (2, 11, 1), (2, 12, 2)');
	$this->db->exec('INSERT INTO data_template_rrd (id, local_data_id) VALUES (2500, 500)');
	$this->db->exec('INSERT INTO graph_templates_item (id, local_graph_id, task_item_id, graph_type_id) VALUES
		(1, 900, 2500, 4), (2, 900, 2511, 4), (3, 901, 2511, 1)');

	aggregate_prune_graphs();

	expect($this->db->query('SELECT aggregate_graph_id, local_graph_id FROM aggregate_graphs_items ORDER BY aggregate_graph_id, local_graph_id')->fetchAll(PDO::FETCH_NUM))
		->toBe([[1, 10], [2, 12]])
		// only plottable items whose data source is gone are removed
		->and(array_map('intval', $this->db->query('SELECT id FROM graph_templates_item ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)))->toBe([1, 3]);
});

test('resequence_graphs repairs a graph with stray and duplicated template items (#9018)', function () : void {
	// a template id no other test uses: resequence_graphs() caches template items per process
	$template = 90740;

	$this->db->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, graph_template_id INTEGER)');
	$this->db->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, graph_template_id INTEGER, local_graph_id INTEGER,
		local_graph_template_item_id INTEGER, sequence INTEGER)');
	$this->db->exec("INSERT INTO graph_local VALUES (77, $template)");
	$this->db->exec("INSERT INTO graph_templates_item VALUES
		(10, $template, 0, 0, 1), (11, $template, 0, 0, 2),
		(1, $template, 77, 11, 9), (2, $template, 77, 10, 9), (3, $template, 77, 10, 9), (4, $template, 77, 99, 9)");

	expect(resequence_graphs($template, 77, true))->toBeTrue()
		->and($this->db->query('SELECT id, sequence FROM graph_templates_item WHERE local_graph_id = 77 ORDER BY id')->fetchAll(PDO::FETCH_NUM))
		->toBe([[1, 2], [2, 1]]);
});
