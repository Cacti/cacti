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
 * The refusal paths of the tree editor (#10095): a tree whose write lock cannot
 * be taken, a transaction that cannot begin or commit, and a statement that
 * fails part way through. Each test runs the production functions through the
 * real db_* layer against SQLite and proves that a refused edit reports false,
 * leaves the stored tree exactly as it was and leaves no transaction open.
 */

require_once dirname(__DIR__) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/lib/api_tree.php';
require_once dirname(__DIR__, 2) . '/lib/api_automation.php';
require_once dirname(__DIR__, 2) . '/lib/html_tree.php';

if (!class_exists('TreeFailurePDO')) {
	/**
	 * A database that refuses what a test asks it to refuse: the tree write
	 * lock, a transaction begin or commit, or any statement matching a pattern.
	 */
	class TreeFailurePDO extends FakeMySQLPDO {
		public bool $lockFails = false;

		public bool $beginFails = false;

		public bool $commitFails = false;

		/** @var array<int, string> patterns of the statements that fail when executed */
		public array $failing = [];

		public function __construct() {
			parent::__construct();

			$this->sqliteCreateFunction('CACTI_TEST_FAIL', static function () : never {
				throw new PDOException('injected statement failure');
			}, 0);
		}

		public function prepare(string $query, array $options = []): PDOStatement|false {
			if ($this->lockFails && str_contains($query, 'GET_LOCK')) {
				return parent::prepare('SELECT 0, ?', $options);
			}

			foreach ($this->failing as $pattern) {
				if (preg_match($pattern, $query)) {
					return parent::prepare('SELECT CACTI_TEST_FAIL()', $options);
				}
			}

			return parent::prepare($query, $options);
		}

		public function beginTransaction(): bool {
			return $this->beginFails ? false : parent::beginTransaction();
		}

		public function commit(): bool {
			return $this->commitFails ? false : parent::commit();
		}
	}
}

beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default, $_SESSION ?? null];

	$database_hostname = 'tree-edit-failure';
	$database_port     = 0;
	$database_default  = 'tree-edit-failure';

	$this->db = new TreeFailurePDO();
	$this->db->exec("CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '')");
	$this->db->exec("CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '',
		enabled TEXT NOT NULL DEFAULT 'on', sort_type INTEGER NOT NULL DEFAULT 1, sequence INTEGER NOT NULL DEFAULT 0)");
	$this->db->exec("CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY AUTOINCREMENT,
		parent INTEGER NOT NULL DEFAULT 0, position INTEGER NOT NULL DEFAULT 0,
		graph_tree_id INTEGER NOT NULL DEFAULT 0, local_graph_id INTEGER NOT NULL DEFAULT 0,
		title TEXT NOT NULL DEFAULT '', host_id INTEGER NOT NULL DEFAULT 0, site_id INTEGER NOT NULL DEFAULT 0,
		host_grouping_type INTEGER NOT NULL DEFAULT 1, sort_children_type INTEGER NOT NULL DEFAULT 0)");
	$this->db->exec("CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '')");
	$this->db->exec("CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT NOT NULL DEFAULT '',
		deleted TEXT NOT NULL DEFAULT '')");
	$this->db->exec("CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY AUTOINCREMENT, local_graph_id INTEGER,
		title_cache TEXT NOT NULL DEFAULT '')");
	$this->db->exec('CREATE TABLE reports_items (item_type INTEGER, tree_id INTEGER, branch_id INTEGER)');

	$database_sessions = ["$database_hostname:$database_port:$database_default" => $this->db];

	$_SESSION = [SESS_USER_ID => 1, SESS_TREE_PERMS => [1 => true]];
});

afterEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default, $session] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

/** Tree 1 holds the given [id, parent, position, title, sort_children_type] rows. */
$seedEditTree = static function (PDO $db, int $sort_type, array $items) : void {
	$db->exec("INSERT INTO graph_tree (id, name, sort_type) VALUES (1, 'Main', $sort_type)");

	$insert = $db->prepare('INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, sort_children_type) VALUES (?, ?, ?, 1, ?, ?)');

	foreach ($items as $item) {
		$insert->execute([$item[0], $item[1], $item[2], $item[3], $item[4] ?? TREE_ORDERING_INHERIT]);
	}
};

$treeState = static fn (PDO $db) : array => [
	$db->query('SELECT id, parent, position, title FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
	$db->query('SELECT id, name FROM graph_tree ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
	$db->query('SELECT branch_id FROM reports_items ORDER BY branch_id')->fetchAll(PDO::FETCH_COLUMN),
	$db->inTransaction(),
];

test('every editor action leaves the tree alone while its write lock cannot be taken', function () use ($seedEditTree, $treeState) : void {
	$seedEditTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 0, 2, 'B']]);
	$this->db->exec('INSERT INTO reports_items VALUES (3, 1, 1)');
	$before              = $treeState($this->db);
	$this->db->lockFails = true;

	ob_start();
	$results = [
		api_tree_create_node(1, '#', 0, 'New'),
		api_tree_copy_node(1, 'tbranch:1', '#', 0),
		api_tree_move_node(1, 'tbranch:1', 'tbranch:2', 0),
		api_tree_delete_tree(1),
	];
	api_tree_delete_node(1, 'tbranch:1');
	api_tree_rename_node(1, 'tbranch:1', 'Renamed');
	api_tree_rename_node(1, 'no-colon', 'Renamed');
	$printed = ob_get_clean();

	expect($results)->toBe([false, false, false, false])
		->and($printed)->toBe('{"id":"tbranch:1","result":"false","text":""}{"id":"no-colon","result":"false","text":""}')
		->and($treeState($this->db))->toBe($before);

	// the same actions run once the lock is available again
	$this->db->lockFails = false;
	ob_start();
	api_tree_rename_node(1, 'tbranch:1', 'Renamed');
	ob_end_clean();

	expect($this->db->query('SELECT title FROM graph_tree_items WHERE id = 1')->fetchColumn())->toBe('Renamed');
});

test('a transaction that cannot begin or commit leaves every editor action undone', function (string $refusal) use ($seedEditTree, $treeState) : void {
	$seedEditTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 0, 2, 'B'], [3, 1, 1, 'C']]);
	$this->db->exec("INSERT INTO host (id, description) VALUES (7, 'Device');
		INSERT INTO reports_items VALUES (3, 1, 3)");
	$before = $treeState($this->db);

	$this->db->$refusal = true;

	ob_start();
	$results = [
		api_tree_create_node(1, '#', 0, 'New'),
		api_tree_copy_node(1, 'thost:7', '#', 0),
		api_tree_move_node(1, 'tbranch:3', 'tbranch:2', 0),
		api_tree_delete_tree(1),
	];
	api_tree_delete_node(1, 'tbranch:2');
	api_tree_delete_node(1, 'tbranch:1');
	ob_end_clean();

	expect($results)->toBe([false, false, false, false])
		->and($treeState($this->db))->toBe($before);
})->with(['begin' => 'beginFails', 'commit' => 'commitFails']);

test('deleting a node that has no usable id changes nothing', function () use ($seedEditTree, $treeState) : void {
	$seedEditTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A']]);
	$before = $treeState($this->db);

	api_tree_delete_node(1, 'tbranch:0');
	api_tree_delete_node(1, 'tbranch:99');

	expect($treeState($this->db))->toBe($before);
});

test('a branch whose items cannot be read is not deleted', function () use ($seedEditTree, $treeState) : void {
	$seedEditTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 1, 1, 'B']]);
	$this->db->exec('INSERT INTO reports_items VALUES (3, 1, 2)');
	$before                = $treeState($this->db);
	$this->db->failing     = ['/SELECT id, parent, host_id, local_graph_id/'];

	expect(api_tree_delete_node_content(1, 1))->toBeFalse();
	api_tree_delete_node(1, 'tbranch:1');

	expect($treeState($this->db))->toBe($before);
});

test('branch content whose own delete cannot be committed is kept and no transaction is left open', function () use ($seedEditTree, $treeState) : void {
	$seedEditTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 1, 1, 'B'], [3, 2, 1, 'C']]);
	$this->db->exec('INSERT INTO reports_items VALUES (3, 1, 2)');
	$before                = $treeState($this->db);
	$this->db->commitFails = true;

	expect(api_tree_delete_node_content(1, 1))->toBeFalse()
		->and($treeState($this->db))->toBe($before);
});

test('sibling positions are renumbered or reported as failed without a partial write', function () use ($seedEditTree) : void {
	$seedEditTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 0, 7, 'B']]);
	$positions = fn () => $this->db->query('SELECT position FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

	// a drop index past the end of the list is clamped to the next free position
	expect(api_tree_renumber_siblings(1, 0, 2, 9))->toBeTrue()
		->and($positions())->toBe([1, 2]);

	$this->db->exec('UPDATE graph_tree_items SET position = 7 WHERE id = 2');
	$this->db->exec("CREATE TRIGGER keep_position BEFORE UPDATE OF position ON graph_tree_items WHEN OLD.id = 2
		BEGIN SELECT RAISE(ABORT, 'position is locked'); END");

	expect(api_tree_renumber_siblings(1, 0, 2, 9))->toBeFalse()
		->and($positions())->toBe([1, 7]);

	$this->db->failing = ['/ORDER BY position ASC, id ASC/'];

	expect(api_tree_renumber_siblings(1, 0, 2, 9))->toBeFalse()
		->and($positions())->toBe([1, 7]);
});

test('a move is refused when an ancestor is missing, the item cannot be updated or the sort fails', function () use ($seedEditTree, $treeState) : void {
	$seedEditTree($this->db, TREE_ORDERING_ALPHABETIC, [[1, 0, 1, 'B'], [2, 99, 1, 'Detached'], [3, 0, 2, 'A']]);
	$before = $treeState($this->db);

	// the destination hangs below a parent that no longer exists
	expect(api_tree_move_node(1, 'tbranch:1', 'tbranch:2', 0))->toBeFalse()
		->and($treeState($this->db))->toBe($before);

	// the item itself cannot be updated
	$this->db->exec("CREATE TRIGGER keep_parent BEFORE UPDATE OF parent ON graph_tree_items WHEN OLD.id = 3
		BEGIN SELECT RAISE(ABORT, 'parent is locked'); END");
	expect(api_tree_move_node(1, 'tbranch:3', 'tbranch:1', 0))->toBeFalse()
		->and($treeState($this->db))->toBe($before);
	$this->db->exec('DROP TRIGGER keep_parent');

	// the destination cannot be sorted
	$this->db->failing = ['/site_id = 0 ORDER BY/'];
	expect(api_tree_move_node(1, 'tbranch:3', '#', 0))->toBeFalse()
		->and($treeState($this->db))->toBe($before);
});

test('a move to another parent is refused when the moved branch cannot be re-sorted', function () use ($seedEditTree, $treeState) : void {
	// C inherits its ordering, so moving it from A to B re-sorts its children
	$seedEditTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A'], [2, 0, 2, 'B'], [3, 1, 1, 'C', TREE_ORDERING_INHERIT], [4, 3, 1, 'D']]);
	$before            = $treeState($this->db);
	$this->db->failing = ['/SELECT MIN\\(id\\)/'];

	expect(api_tree_move_node(1, 'tbranch:3', 'tbranch:2', 0))->toBeFalse()
		->and($treeState($this->db))->toBe($before);

	// the same move goes through once the branch can be read
	$this->db->failing = [];
	expect(api_tree_move_node(1, 'tbranch:3', 'tbranch:2', 0))->toBeTrue();
});

test('sorting reports a failed read at each level and leaves the order as it was', function (string $pattern) use ($seedEditTree) : void {
	$seedEditTree($this->db, TREE_ORDERING_ALPHABETIC, [[1, 0, 1, 'B'], [2, 0, 2, 'A']]);
	$order = fn () => $this->db->query('SELECT title FROM graph_tree_items ORDER BY position')->fetchAll(PDO::FETCH_COLUMN);

	$this->db->failing = [$pattern];

	expect(api_tree_sort_branch(0, 1))->toBeFalse()
		->and($order())->toBe(['B', 'A']);

	$this->db->failing = [];

	expect(api_tree_sort_branch(0, 1))->toBeTrue()
		->and($order())->toBe(['A', 'B']);
})->with([
	'the branches'      => '/site_id = 0 ORDER BY/',
	'the sites'         => '/INNER JOIN sites/',
	'the devices'       => '/INNER JOIN host AS h/',
	'the graphs'        => '/INNER JOIN graph_templates_graph/',
	'inheriting parent' => '/GROUP BY parent/',
]);

test('sorting a branch whose own row cannot be read is refused', function () use ($seedEditTree) : void {
	$seedEditTree($this->db, TREE_ORDERING_ALPHABETIC, [[1, 0, 1, 'B'], [2, 0, 2, 'A']]);
	$this->db->failing = ['/SELECT parent, graph_tree_id\s+FROM graph_tree_items/'];

	expect(api_tree_sort_branch(2, 1))->toBeFalse()
		->and($this->db->query('SELECT title FROM graph_tree_items ORDER BY position')->fetchAll(PDO::FETCH_COLUMN))->toBe(['B', 'A']);
});

test('sorting stops when an inheriting branch cannot sort its own children', function () use ($seedEditTree) : void {
	$seedEditTree($this->db, TREE_ORDERING_ALPHABETIC, [[1, 0, 1, 'B'], [2, 0, 2, 'A'], [3, 1, 1, 'Y'], [4, 1, 2, 'X']]);
	$this->db->exec("CREATE TRIGGER keep_position BEFORE UPDATE OF position ON graph_tree_items WHEN OLD.id = 4
		BEGIN SELECT RAISE(ABORT, 'position is locked'); END");

	expect(api_tree_sort_branch(0, 1))->toBeFalse()
		->and($this->db->query('SELECT title FROM graph_tree_items ORDER BY position, id')->fetchAll(PDO::FETCH_COLUMN))
		->toBe(['B', 'Y', 'A', 'X']);
});

test('sorting without a branch or tree is refused and explicit orderings are not descended into', function () use ($seedEditTree) : void {
	$seedEditTree($this->db, TREE_ORDERING_ALPHABETIC, [[1, 0, 1, 'B', TREE_ORDERING_NONE], [2, 0, 2, 'A', TREE_ORDERING_NONE]]);

	expect(api_tree_sort_branch(0, 0))->toBeFalse()
		->and(api_tree_sort_branch(0, 1))->toBeTrue()
		->and($this->db->query('SELECT title FROM graph_tree_items ORDER BY position')->fetchAll(PDO::FETCH_COLUMN))->toBe(['A', 'B']);
});

test('a stored parent cycle is sorted once instead of forever', function () use ($seedEditTree) : void {
	$seedEditTree($this->db, TREE_ORDERING_ALPHABETIC, [[1, 2, 1, 'A'], [2, 1, 1, 'B']]);

	expect(api_tree_sort_branch(1, 1))->toBeTrue()
		->and((int) $this->db->query('SELECT COUNT(*) FROM graph_tree_items')->fetchColumn())->toBe(2);
});

test('an imported tree path is refused when its tree cannot be locked, read or extended', function () use ($seedEditTree, $treeState) : void {
	$seedEditTree($this->db, TREE_ORDERING_NONE, [[1, 0, 1, 'A']]);
	$before = $treeState($this->db);
	$path   = [['title' => 'New']];

	$this->db->lockFails = true;
	expect(automation_tree_rule_create_tree(['name' => 'Main'], $path))->toBe([0, 0])
		->and($treeState($this->db))->toBe($before);
	$this->db->lockFails = false;

	// the tree cannot be confirmed to exist under the lock
	$this->db->failing = ['/SELECT id\s+FROM graph_tree\s+WHERE id = \?/'];
	expect(automation_tree_rule_create_tree(['name' => 'Main'], $path))->toBe([0, 0])
		->and($treeState($this->db))->toBe($before);
	$this->db->failing = [];

	// the new branch cannot be stored
	$this->db->exec("CREATE TRIGGER refuse_branch BEFORE INSERT ON graph_tree_items
		BEGIN SELECT RAISE(ABORT, 'refused'); END");
	expect(automation_tree_rule_create_tree(['name' => 'Main'], $path))->toBe([0, 0])
		->and($treeState($this->db))->toBe($before);
});

test('a missing mapping rolls back the device rule and a valid retry saves it', function () : void {
	$this->db->exec("CREATE TABLE host_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT);
		INSERT INTO host_template VALUES (1, 'host', 'Router');
		CREATE TABLE automation_templates (id INTEGER PRIMARY KEY, hash TEXT, host_template INTEGER);
		INSERT INTO automation_templates VALUES (2, 'template', 1);
		CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, hash TEXT);
		INSERT INTO automation_tree_rules VALUES (5, 'tree-rule');
		CREATE TABLE automation_templates_rules (id INTEGER PRIMARY KEY, hash TEXT, template_id INTEGER, rule_type INTEGER, rule_id INTEGER);
		INSERT INTO automation_templates_rules VALUES (3, 'mapped', 2, 2, 123)");

	$data = ['device' => [[
		'hash'          => 'template',
		'host_template' => 'host',
		'graph_rules'   => [],
		'tree_rules'    => [],
		'device_rules'  => [
			['hash' => 'mapped', 'rule_type' => 2, 'rule_id' => 'tree-rule'],
			['hash' => 'unmapped', 'rule_type' => 2, 'rule_id' => 'absent-rule'],
		],
	]]];
	$items = static fn (array $lines) : array => array_values(array_filter($lines, static fn (string $line) : bool => str_contains($line, 'Rule Item')));

	$result = automation_template_import($data);

	expect($this->db->query('SELECT id, hash, rule_id FROM automation_templates_rules ORDER BY id')->fetchAll(PDO::FETCH_NUM))->toBe([[3, 'mapped', 123]])
		->and($result)->not->toHaveKey('success')
		->and($items($result['failure']))->toHaveCount(1);

	array_pop($data['device'][0]['device_rules']);
	$result = automation_template_import($data);

	expect($this->db->query('SELECT id, hash, rule_id FROM automation_templates_rules ORDER BY id')->fetchAll(PDO::FETCH_NUM))->toBe([[3, 'mapped', 5]])
		->and($items($result['success']))->toHaveCount(1);
});
