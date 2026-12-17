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

test('deleting a branch removes every nested branch and leaf beneath it (#9018)', function () use ($seedTree) : void {
	$seedTree($this->db, TREE_ORDERING_NONE, [
		[10, 0, 1, 'Doomed'], [11, 0, 2, 'Kept'],
		[20, 10, 1, 'Child branch'], [21, 10, 2, 'Device leaf', 5], [30, 20, 1, 'Grandchild'],
		[40, 11, 1, 'Kept child'],
	]);

	api_tree_delete_node(1, 'tbranch:10');

	expect(array_map('intval', $this->db->query('SELECT id FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)))->toBe([11, 40]);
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
