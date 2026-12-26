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
 * Child-process probe for TreeDeviceTemplateAggregateAlgoTest (#9018 port).
 *
 * Each scenario declares only the Cacti runtime fakes it needs, requires the
 * real production library, exercises it and prints a JSON verdict. Running in
 * its own process keeps these fakes away from the Pest collection process.
 */

error_reporting(E_ALL);

$repo     = dirname(__DIR__, 2);
$scenario = $argv[1] ?? '';

// records request coverage only when CACTI_PR_RAW_COVERAGE is set by the coverage runner
require dirname(__DIR__) . '/Helpers/RequestCoverage.php';

require_once $repo . '/include/global_constants.php';

function cacti_sizeof(mixed $v) : int {
	return is_array($v) ? count($v) : 0;
}

// lib/auth.php owns the per-request tree visibility cache that tree writes drop
function reset_tree_visible_branches() : void {
}

function array_rekey(mixed $array, string $key, string|array $value) : array {
	$ret = [];

	if (is_array($array)) {
		foreach ($array as $item) {
			if (is_array($value)) {
				foreach ($value as $v) {
					$ret[$item[$key]][$v] = $item[$v];
				}
			} else {
				$ret[$item[$key]] = $item[$value];
			}
		}
	}

	return $ret;
}

function cacti_log(...$args) : void {
}

function __(string $s, ...$args) : string {
	return $args ? vsprintf($s, $args) : $s;
}

function htmle(mixed $s) : string {
	return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

switch ($scenario) {
	case 'tree_get_main':
		$GLOBALS['queries']      = [];
		$GLOBALS['view_allowed'] = false;
		$GLOBALS['tree_allowed'] = true;
		$GLOBALS['tree_name']    = 'Secret Tree';

		function is_view_allowed(string $view = 'show_tree') : bool {
			return $GLOBALS['view_allowed'];
		}

		function is_tree_allowed(int $tree_id, int $user_id = 0) : bool {
			return $GLOBALS['tree_allowed'];
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			$GLOBALS['queries'][] = ['sql' => $sql, 'params' => $params];

			return $GLOBALS['tree_name'];
		}

		function draw_dhtml_tree_level_graphing(int $tree_id, int $parent = 0) : array {
			return ['<ul><li>child</li></ul>'];
		}

		require_once $repo . '/lib/api_tree.php';

		$run = static function () : string {
			ob_start();
			api_tree_get_main(5, -1);

			return (string) ob_get_clean();
		};

		$out_no_view     = $run();
		$queries_no_view = count($GLOBALS['queries']);

		$GLOBALS['view_allowed'] = true;
		$GLOBALS['tree_allowed'] = false;
		$out_no_tree             = $run();
		$queries_no_tree         = count($GLOBALS['queries']);

		$GLOBALS['tree_allowed'] = true;
		$GLOBALS['tree_name']    = false;
		$out_disabled            = $run();
		$disabled_sql            = $GLOBALS['queries'][0]['sql'];

		$GLOBALS['tree_name'] = 'Prod Tree';
		$out_allowed          = $run();

		// a branch expansion request for an unpublished tree must return nothing either
		$GLOBALS['tree_name'] = false;
		ob_start();
		api_tree_get_main(5, 7);
		$out_disabled_branch = (string) ob_get_clean();

		print json_encode([
			'out_no_view'         => $out_no_view,
			'queries_no_view'     => $queries_no_view,
			'out_no_tree'         => $out_no_tree,
			'queries_no_tree'     => $queries_no_tree,
			'out_disabled'        => $out_disabled,
			'disabled_sql'        => $disabled_sql,
			'out_allowed'         => $out_allowed,
			'out_disabled_branch' => $out_disabled_branch,
		]);

		break;
	case 'tree_move_inherit':
		// a real SQLite graph_tree_items table behind the db_* layer
		$GLOBALS['pdo'] = new PDO('sqlite::memory:');
		$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$GLOBALS['pdo']->exec("CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, parent INTEGER NOT NULL DEFAULT 0,
			position INTEGER, graph_tree_id INTEGER NOT NULL DEFAULT 0, local_graph_id INTEGER NOT NULL DEFAULT 0,
			title TEXT NOT NULL DEFAULT '', host_id INTEGER NOT NULL DEFAULT 0, site_id INTEGER NOT NULL DEFAULT 0,
			sort_children_type INTEGER NOT NULL DEFAULT 0)");
		$GLOBALS['pdo']->exec('CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, sort_type INTEGER NOT NULL DEFAULT 1)');
		$GLOBALS['pdo']->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT)');
		$GLOBALS['pdo']->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT)');
		$GLOBALS['pdo']->exec('CREATE TABLE graph_templates_graph (local_graph_id INTEGER, title_cache TEXT)');
		$GLOBALS['pdo']->exec('INSERT INTO graph_tree (id, sort_type) VALUES (1, ' . TREE_ORDERING_NONE . ')');

		// PA(30) sorts alphabetically, PN(31) keeps manual order; M(32) inherits and holds c, b, a
		$GLOBALS['pdo']->exec('INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, sort_children_type) VALUES
			(30, 0, 1, 1, \'PA\', ' . TREE_ORDERING_ALPHABETIC . '),
			(31, 0, 2, 1, \'PN\', ' . TREE_ORDERING_NONE . '),
			(32, 31, 1, 1, \'M\', ' . TREE_ORDERING_INHERIT . "),
			(33, 32, 1, 1, 'c', 0), (34, 32, 2, 1, 'b', 0), (35, 32, 3, 1, 'a', 0)");

		function tree_probe_run(string $sql, array $params) : PDOStatement {
			$statement = $GLOBALS['pdo']->prepare($sql);
			$statement->execute(array_values($params));

			return $statement;
		}

		function input_validate_input_number(mixed $value, string $variable_name = '') : void {
		}

		function set_config_option(string $name, mixed $value) : void {
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			$row = tree_probe_run($sql, $params)->fetch(PDO::FETCH_NUM);

			return $row === false ? false : $row[0];
		}

		function db_fetch_row_prepared(string $sql, array $params = []) : array {
			$row = tree_probe_run($sql, $params)->fetch(PDO::FETCH_ASSOC);

			return $row === false ? [] : $row;
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			return tree_probe_run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
		}

		function db_execute_prepared(string $sql, array $params = []) : bool {
			tree_probe_run($sql, $params);

			return true;
		}

		require_once $repo . '/lib/api_tree.php';

		api_tree_move_node(1, 'tbranch:32', 'tbranch:30', 0);

		print json_encode([
			'parent'   => (int) db_fetch_cell_prepared('SELECT parent FROM graph_tree_items WHERE id = 32'),
			'children' => array_column(db_fetch_assoc_prepared('SELECT title FROM graph_tree_items WHERE parent = 32 ORDER BY position, id'), 'title'),
		]);

		break;
	case 'tree_move_node':
		$GLOBALS['selects'] = [];
		$GLOBALS['updates'] = [];

		function input_validate_input_number(mixed $value, string $variable_name = '') : void {
		}

		function set_config_option(string $name, mixed $value) : void {
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			// the moved item belongs to tree 7, which the move validation reads first
			if (str_contains($sql, 'SELECT graph_tree_id')) {
				return 7;
			}

			return str_contains($sql, 'SELECT sort_type') ? TREE_ORDERING_NONE : 0;
		}

		function db_fetch_row_prepared(string $sql, array $params = []) : array {
			return str_contains($sql, 'SELECT parent, graph_tree_id') ? ['parent' => 0, 'graph_tree_id' => 7] : [];
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			$GLOBALS['selects'][] = ['sql' => $sql, 'params' => $params];

			return str_contains($sql, 'AND position >= ?') ? [['id' => 20], ['id' => 21]] : [];
		}

		function db_execute_prepared(string $sql, array $params = []) : bool {
			$GLOBALS['updates'][] = ['sql' => $sql, 'params' => $params];

			return true;
		}

		function db_execute(string $sql) : bool {
			$GLOBALS['updates'][] = ['sql' => $sql, 'params' => []];

			return true;
		}

		require_once $repo . '/lib/api_tree.php';

		api_tree_move_node(7, 'tbranch:10', '#', 0);

		print json_encode(['selects' => $GLOBALS['selects'], 'updates' => $GLOBALS['updates']]);

		break;
	case 'tree_delete_and_sort':
		$GLOBALS['config_sets']   = 0;
		$GLOBALS['deletes']       = [];
		$GLOBALS['sort_queries']  = [];
		$GLOBALS['batch_updates'] = [];

		function set_config_option(string $name, mixed $value) : void {
			if ($name === 'time_last_change_branch') {
				$GLOBALS['config_sets']++;
			}
		}

		// no database connection: the content is deleted without a transaction of its own
		function db_current_connection(mixed $db_conn) : mixed {
			return false;
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			if (str_contains($sql, 'SELECT id, parent, host_id, local_graph_id')) {
				return [
					['id' => 2, 'parent' => 1, 'host_id' => 0, 'local_graph_id' => 0], ['id'  => 3, 'parent' => 1, 'host_id' => 10, 'local_graph_id' => 0],
					['id' => 4, 'parent' => 2, 'host_id' => 11, 'local_graph_id' => 0], ['id' => 5, 'parent' => 2, 'host_id' => 12, 'local_graph_id' => 0],
				];
			}

			$GLOBALS['sort_queries'][] = ['sql' => $sql, 'params' => $params];

			if (str_contains($sql, 'MIN(id) AS first_child')) {
				return [['parent' => 100, 'first_child' => 200]];
			}

			if (str_contains($sql, 'SELECT id, title, position, sort_children_type')) {
				return match ((int) $params[0]) {
					0 => [
						['id' => 100, 'title' => 'Beta', 'position' => 1, 'sort_children_type' => TREE_ORDERING_INHERIT],
						['id' => 101, 'title' => 'Alpha', 'position' => 2, 'sort_children_type' => TREE_ORDERING_INHERIT],
					],
					100 => [
						['id' => 200, 'title' => 'Child2', 'position' => 1, 'sort_children_type' => TREE_ORDERING_NONE],
						['id' => 201, 'title' => 'Child1', 'position' => 2, 'sort_children_type' => TREE_ORDERING_NONE],
					],
					default => [],
				};
			}

			return [];
		}

		function db_fetch_row_prepared(string $sql, array $params = []) : array {
			return ($params[0] == 200) ? ['parent' => 100, 'graph_tree_id' => 1] : ['parent' => 0, 'graph_tree_id' => 1];
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			$GLOBALS['sort_queries'][] = ['sql' => $sql, 'params' => $params];

			return TREE_ORDERING_NATURAL;
		}

		function db_execute_prepared(string $sql, array $params = []) : bool {
			if (str_contains($sql, 'DELETE')) {
				$GLOBALS['deletes'][] = ['sql' => $sql, 'params' => $params];
			} elseif (str_contains($sql, 'CASE id')) {
				// render the bound values so the batch can be asserted as SQL text
				$GLOBALS['batch_updates'][] = preg_replace_callback('/\?/', static function () use (&$params) : string {
					return (string) array_shift($params);
				}, $sql);
			}

			return true;
		}

		function db_execute(string $sql) : bool {
			$GLOBALS['batch_updates'][] = $sql;

			return true;
		}

		require_once $repo . '/lib/api_tree.php';

		api_tree_delete_node_content(1, 1);

		api_tree_sort_branch(0, 1, false, false);
		$non_recursive_queries = $GLOBALS['sort_queries'];
		$non_recursive_updates = $GLOBALS['batch_updates'];

		$GLOBALS['sort_queries']  = [];
		$GLOBALS['batch_updates'] = [];
		api_tree_sort_branch(0, 1, false, true);

		print json_encode([
			'config_sets'                => $GLOBALS['config_sets'],
			'deletes'                    => $GLOBALS['deletes'],
			'non_recursive_min_queries'  => count(array_filter($non_recursive_queries, static fn (array $q) : bool => str_contains($q['sql'], 'MIN(id)'))),
			'non_recursive_updates'      => $non_recursive_updates,
			'recursive_ordering_lookups' => count(array_filter($GLOBALS['sort_queries'], static fn (array $q) : bool => str_contains($q['sql'], 'SELECT sort_children_type, parent'))),
			'recursive_updates'          => $GLOBALS['batch_updates'],
		]);

		break;
	case 'host_graph_list':
		$GLOBALS['captured_where'] = [];

		function grv(string $name, mixed $default = '') : mixed {
			return '';
		}

		function read_config_option(string $name, bool $force = false) : mixed {
			return '';
		}

		function read_user_setting(string $name, mixed $default = false, bool $force = false, int $user = 0) : mixed {
			return 'off';
		}

		function html_transform_graph_template_ids(mixed $ids) : string {
			return (string) $ids;
		}

		function naturally_sort_graphs(array $a, array $b) : int {
			return strnatcasecmp($a['title_cache'], $b['title_cache']);
		}

		function get_allowed_graph_templates(string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0) : array {
			return [
				['id' => '5', 'name' => 'Interface Traffic'],
				['id' => '9', 'name' => 'CPU Usage'],
			];
		}

		function get_allowed_graphs(string $sql_where = '', mixed $sql_order = '') : array {
			$GLOBALS['captured_where'][] = $sql_where;

			return [
				['local_graph_id' => 10, 'title_cache' => 'A - Traffic', 'template_name' => 'Interface Traffic', 'graph_template_id' => 5],
				['local_graph_id' => 11, 'title_cache' => 'B - CPU', 'template_name' => 'CPU Usage', 'graph_template_id' => 9],
				['local_graph_id' => 12, 'title_cache' => 'C - Custom', 'template_name' => null, 'graph_template_id' => 0],
			];
		}

		function get_allowed_aggregate_graphs(string $sql_where = '') : array {
			return [];
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			$GLOBALS['dq_queries'][] = ['sql' => $sql, 'params' => $params];

			return [];
		}

		require_once $repo . '/lib/html_tree.php';

		get_host_graph_list(1, '5', -1, (string) HOST_GROUPING_GRAPH_TEMPLATE);
		$all = get_host_graph_list(1, '-1', -1, (string) HOST_GROUPING_GRAPH_TEMPLATE);
		get_host_graph_list(1, '0', -1, (string) HOST_GROUPING_GRAPH_TEMPLATE);
		get_host_graph_list(4, '', 6, (string) HOST_GROUPING_DATA_QUERY_INDEX);

		print json_encode([
			'where_filtered' => $GLOBALS['captured_where'][0],
			'where_all'      => $GLOBALS['captured_where'][1],
			'where_zero'     => $GLOBALS['captured_where'][2],
			'names'          => array_column($all, 'graph_template_name'),
			'dq_query'       => $GLOBALS['dq_queries'][0] ?? null,
		]);

		break;
	case 'host_branch_expand':
		define('CACTI_PATH_LIBRARY', $repo . '/lib');
		define('CACTI_PATH_URL', '/');

		$unique_id = 0;

		function strip_domain(string $hostname) : string {
			return $hostname;
		}

		function read_config_option(string $name, bool $force = false) : mixed {
			return '';
		}

		function read_user_setting(string $name, mixed $default = false, bool $force = false, int $user = 0) : mixed {
			return $name === 'expand_hosts' ? 'on' : $default;
		}

		function get_allowed_graph_templates(string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0) : array {
			return [['id' => 5, 'name' => 'Traffic']];
		}

		function get_allowed_graphs(string $sql_where = '', mixed $sql_order = '') : array {
			return [['local_graph_id' => 1]];
		}

		function get_allowed_aggregate_graphs(string $sql_where = '') : array {
			return [];
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			return [];
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			return false;
		}

		require_once $repo . '/lib/html_tree.php';

		$out = [];

		foreach ([1 => HOST_GROUPING_GRAPH_TEMPLATE, 2 => HOST_GROUPING_DATA_QUERY_INDEX, 3 => 3] as $id => $grouping) {
			$leaf     = ['id' => $id, 'host_id' => 100 + $id, 'hostname' => 'h' . $id, 'host_grouping_type' => $grouping];
			$out[$id] = implode('', create_host_branch($leaf, -1, -1, HOST_UP));
		}

		print json_encode($out);

		break;
	case 'tree_level_graphing':
		define('CACTI_PATH_LIBRARY', $repo . '/lib');
		define('CACTI_PATH_URL', '/');

		$unique_id                 = 0;
		$GLOBALS['cell_queries']   = 0;
		$GLOBALS['assoc_queries']  = [];

		function strip_domain(string $hostname) : string {
			return $hostname;
		}

		function read_user_setting(string $name, mixed $default = false, bool $force = false, int $user = 0) : mixed {
			return 'off';
		}

		function get_allowed_tree_content(int $tree_id, int $parent = 0) : array {
			return [
				['id' => 10, 'site_id' => 0, 'host_id' => 0, 'title' => 'Branch A'],
				['id' => 11, 'site_id' => 0, 'host_id' => 0, 'title' => 'Branch B'],
				['id' => 12, 'site_id' => 0, 'host_id' => 101, 'hostname' => 'host-1', 'host_grouping_type' => 1],
				['id' => 13, 'site_id' => 0, 'host_id' => 102, 'hostname' => 'host-2', 'host_grouping_type' => 1],
				['id' => 14, 'site_id' => 5, 'host_id' => 0, 'sitename' => 'HQ'],
			];
		}

		function get_allowed_site_devices(int $site_id, string $sql_where = '', string $sql_order = 'description') : array {
			return [
				['id' => 201, 'description' => 'sw1', 'host_template_id' => 1, 'host_template_name' => 'Switch', 'status' => HOST_UP],
				['id' => 202, 'description' => 'sw2', 'host_template_id' => 1, 'host_template_name' => 'Switch', 'status' => HOST_DOWN],
			];
		}

		function get_allowed_graph_templates(string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0) : array {
			return [];
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			$GLOBALS['assoc_queries'][] = $sql;

			if (str_contains($sql, 'GROUP BY parent')) {
				return [['parent' => 10, 'totals' => 2]];
			}

			if (str_contains($sql, 'FROM host')) {
				return [['id' => 101, 'status' => HOST_UP], ['id' => 102, 'status' => HOST_DOWN]];
			}

			return [];
		}

		function db_fetch_assoc(string $sql) : array {
			return db_fetch_assoc_prepared($sql);
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			$GLOBALS['cell_queries']++;

			return false;
		}

		require_once $repo . '/lib/html_tree.php';

		$html = implode('', draw_dhtml_tree_level_graphing(1, 0));

		print json_encode([
			'cell_queries'        => $GLOBALS['cell_queries'],
			'assoc_query_count'   => count($GLOBALS['assoc_queries']),
			'has_branch_a_closed' => str_contains($html, "id='tbranch-10' class='jstree-closed'"),
			'has_branch_b_open'   => str_contains($html, "id='tbranch-11' >"),
			'has_host_up'         => str_contains($html, "class='deviceUp'"),
			'has_host_down'       => str_contains($html, "class='deviceDown'"),
			'class_unknown'       => get_device_leaf_class(1, '0'),
			'class_missing'       => get_device_leaf_class(1, false),
		]);

		break;
	case 'enable_devices':
		$GLOBALS['buffer_calls'] = [];
		$GLOBALS['cache_count']  = '5';
		$GLOBALS['ds_count']     = 1200;

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			if (str_contains($sql, 'SELECT poller_id')) {
				return 1;
			}

			if (str_contains($sql, 'COUNT(local_data_id)')) {
				return $GLOBALS['cache_count'];
			}

			return 0;
		}

		function db_execute_prepared(string $sql, array $params = []) : bool {
			return true;
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			return array_map(static fn (int $i) : array => ['id' => $i], range(1, $GLOBALS['ds_count']));
		}

		function update_poller_cache(mixed $local_data, bool $commit = false, int $poller_id = 1) : array {
			return ['item_' . (is_array($local_data) ? $local_data['id'] : $local_data)];
		}

		function poller_update_poller_cache_from_buffer(array $local_data_ids, array &$poller_items, int $poller_id = 1) : void {
			$GLOBALS['buffer_calls'][] = ['ids' => count($local_data_ids), 'items' => count($poller_items)];
		}

		require_once $repo . '/lib/api_device.php';

		api_device_enable_devices([10]);
		$calls_when_populated = $GLOBALS['buffer_calls'];

		$GLOBALS['cache_count'] = '0';
		api_device_enable_devices([10]);

		print json_encode(['when_populated' => $calls_when_populated, 'when_empty' => $GLOBALS['buffer_calls']]);

		break;
	case 'delete_graphs':
		$GLOBALS['sql_log']        = [];
		$GLOBALS['disassoc_calls'] = 0;
		$GLOBALS['ds_removed']     = [];
		$GLOBALS['agg_items']      = [10 => [99], 11 => [99]];
		$GLOBALS['events']         = [];

		function set_config_option(string $name, mixed $value) : void {
		}

		function api_plugin_hook_function(string $name, mixed $parm = null) : mixed {
			return $parm;
		}

		// the real placeholder builder, so the bound lists are the production ones
		require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';
		cacti_fixture_source_function($repo . '/lib/database.php', 'db_in_params', '');

		function api_aggregate_disassociate(int $aggregate_graph_id, array $local_graph_ids) : void {
			$GLOBALS['disassoc_calls']++;

			foreach ($local_graph_ids as $lgid) {
				$lgid                          = (int) $lgid;
				$GLOBALS['events'][]           = 'disassoc:' . $lgid;
				$GLOBALS['agg_items'][$lgid]   = array_values(array_diff($GLOBALS['agg_items'][$lgid] ?? [], [$aggregate_graph_id]));
			}
		}

		function api_data_source_remove_multi(array $local_data_ids, bool $delete_files = true) : void {
			$GLOBALS['events'][]     = 'ds_remove';
			$GLOBALS['ds_removed'][] = array_values($local_data_ids);
		}

		function db_execute(string $sql) : bool {
			return true;
		}

		function db_execute_prepared(string $sql, array $params = []) : bool {
			return true;
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			return 0;
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			if (!str_contains($sql, 'aggregate_graphs_items')) {
				$GLOBALS['events'][]  = 'sql';
				$GLOBALS['sql_log'][] = ['sql' => $sql, 'params' => $params];

				return str_contains($sql, 'COUNT(DISTINCT gti.local_graph_id)') ? [] : [['local_data_id' => 500]];
			}

			$lgid = (int) ($params[0] ?? 0);

			return array_map(static fn (int $ag) : array => ['aggregate_graph_id' => $ag], $GLOBALS['agg_items'][$lgid] ?? []);
		}

		require_once $repo . '/lib/api_graph.php';

		$ids = [10, 11];
		api_delete_graphs($ids, 2, false);

		print json_encode([
			'disassoc_calls' => $GLOBALS['disassoc_calls'],
			'events'         => $GLOBALS['events'],
			'sql_log'        => $GLOBALS['sql_log'],
			'ds_removed'     => $GLOBALS['ds_removed'],
		]);

		break;
	case 'resequence_graphs':
		$_SESSION            = [];
		$GLOBALS['updates']  = [];

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			if (str_contains($sql, 'AND local_graph_id = 0')) {
				return [['id' => 10, 'sequence' => 1], ['id' => 11, 'sequence' => 2]];
			}

			if (str_contains($sql, 'FROM graph_local')) {
				return [['id' => 101], ['id' => 102], ['id' => 103]];
			}

			return [['id' => 1, 'local_graph_template_item_id' => 10], ['id' => 2, 'local_graph_template_item_id' => 11]];
		}

		function db_execute_prepared(string $sql, array $params = []) : bool {
			$GLOBALS['updates'][] = ['sql' => $sql, 'params' => $params];

			return true;
		}

		require_once $repo . '/lib/template.php';

		resequence_graphs(5, 0, true);

		print json_encode(['updates' => $GLOBALS['updates']]);

		break;
	case 'push_out_custom_data':
		if (!defined('VALID_HOST_FIELDS')) {
			define('VALID_HOST_FIELDS', '(hostname|host_id)');
		}

		$GLOBALS['inserts'] = [];

		require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';
		cacti_fixture_source_function($repo . '/lib/database.php', 'db_in_params', '');

		function db_qstr(mixed $s) : string {
			return "'" . $s . "'";
		}

		function db_fetch_row_prepared(string $sql, array $params = []) : array {
			return ['id' => 1, 'data_input_id' => 7];
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			if (str_contains($sql, 'WHERE hash IN')) {
				return [];
			}

			if (str_contains($sql, 'SELECT data_template_data.id')) {
				return [['id' => 100], ['id' => 101], ['id' => 102]];
			}

			if (str_contains($sql, 'local_data_template_data_id = 0')) {
				return [
					['id' => 50, 'value' => 'new_val', 't_value' => '', 'type_code' => 'custom_arg'],
					['id' => 70, 'value' => 'tmpl_host', 't_value' => '', 'type_code' => 'hostname'],
				];
			}

			return [
				['id' => 50, 'value' => 'old_1', 't_value' => '', 'type_code' => 'custom_arg', 'data_template_data_id' => 100, 'data_template_id' => 7, 'local_data_id' => 1000, 'host_id' => 3],
				['id' => 50, 'value' => 'old_2', 't_value' => '', 'type_code' => 'custom_arg', 'data_template_data_id' => 101, 'data_template_id' => 7, 'local_data_id' => 1001, 'host_id' => 3],
				['id' => 60, 'value' => 'stray', 't_value' => '', 'type_code' => 'custom_arg', 'data_template_data_id' => 102, 'data_template_id' => 7, 'local_data_id' => 1002, 'host_id' => 3],
				// a host field is pushed only where it deviates from the template
				['id' => 70, 'value' => 'tmpl_host', 't_value' => '', 'type_code' => 'hostname', 'data_template_data_id' => 100, 'data_template_id' => 7, 'local_data_id' => 1000, 'host_id' => 3],
				['id' => 70, 'value' => 'other_host', 't_value' => '', 'type_code' => 'hostname', 'data_template_data_id' => 101, 'data_template_id' => 7, 'local_data_id' => 1001, 'host_id' => 3],
			];
		}

		function db_execute(string $sql) : bool {
			$GLOBALS['inserts'][] = $sql;

			return true;
		}

		require_once $repo . '/lib/template.php';

		push_out_data_source_custom_data(7);

		print json_encode(['inserts' => $GLOBALS['inserts']]);

		break;
	case 'aggregate_member_ties':
		// real tables: two members whose items have identical sort keys, stored in member order 102, 101
		$GLOBALS['pdo'] = new PDO('sqlite::memory:');
		$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$GLOBALS['pdo']->sqliteCreateFunction('FIELD', static function (mixed $value, mixed ...$list) : int {
			$position = array_search((string) $value, array_map('strval', $list), true);

			return $position === false ? 0 : $position + 1;
		});
		$GLOBALS['pdo']->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_source_name TEXT)');
		$GLOBALS['pdo']->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER, task_item_id INTEGER,
			graph_type_id INTEGER, color_id INTEGER, sequence INTEGER, graph_template_id INTEGER DEFAULT 0)');
		$GLOBALS['pdo']->exec('CREATE TABLE graph_templates_graph (local_graph_id INTEGER, title_cache TEXT)');
		$GLOBALS['pdo']->exec('CREATE TABLE aggregate_graphs (id INTEGER PRIMARY KEY, local_graph_id INTEGER)');
		$GLOBALS['pdo']->exec('CREATE TABLE aggregate_graphs_items (aggregate_graph_id INTEGER, local_graph_id INTEGER, sequence INTEGER)');
		$GLOBALS['pdo']->exec("INSERT INTO data_template_rrd VALUES (101, 101, 'traffic'), (102, 102, 'traffic')");
		$GLOBALS['pdo']->exec("INSERT INTO graph_templates_graph VALUES (101, 'Same title'), (102, 'Same title')");
		$GLOBALS['pdo']->exec('INSERT INTO aggregate_graphs VALUES (1, 900)');
		// rows inserted against member order, so an unbroken tie falls the wrong way
		$GLOBALS['pdo']->exec('INSERT INTO aggregate_graphs_items VALUES (1, 101, 2), (1, 102, 1)');
		// member graphs and the aggregate's items, the aggregate items currently in the wrong order
		$GLOBALS['pdo']->exec('INSERT INTO graph_templates_item VALUES
			(1, 101, 101, 4, 1, 1, 0), (2, 102, 102, 4, 1, 1, 0),
			(11, 900, 101, 4, 1, 1, 0), (12, 900, 102, 4, 1, 2, 0)');

		require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';
		cacti_fixture_source_function($repo . '/lib/database.php', 'db_in_params', '');

		function tie_probe_run(string $sql, array $params = []) : PDOStatement {
			$statement = $GLOBALS['pdo']->prepare($sql);
			$statement->execute(array_values($params));

			return $statement;
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			$row = tie_probe_run($sql, $params)->fetch(PDO::FETCH_NUM);

			return $row === false ? false : $row[0];
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			return tie_probe_run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
		}

		function db_fetch_assoc(string $sql) : array {
			return tie_probe_run($sql)->fetchAll(PDO::FETCH_ASSOC);
		}

		function db_execute(string $sql) : bool {
			tie_probe_run($sql);

			return true;
		}

		require_once $repo . '/lib/aggregate.php';
		require_once $repo . '/lib/api_aggregate.php';

		$order = static function () : array {
			return array_map('intval', array_column(db_fetch_assoc('SELECT task_item_id FROM graph_templates_item WHERE local_graph_id = 900 ORDER BY sequence'), 'task_item_id'));
		};

		aggregate_reorder_ds_graph(0, '0', 900, AGGREGATE_ORDER_DS_GRAPH, 0);
		$by_source = $order();
		aggregate_reorder_ds_graph(0, '0', 900, AGGREGATE_ORDER_GRAPH_DS, 0);
		$by_graph = $order();

		print json_encode(['by_source' => $by_source, 'by_graph' => $by_graph]);

		break;
	case 'aggregate_helpers':
		$GLOBALS['queries']       = [];
		$GLOBALS['deletes']       = [];
		$GLOBALS['delete_params'] = [];

		function db_fetch_row(string $sql) : array {
			$GLOBALS['queries'][] = ['fn' => 'row', 'sql' => $sql, 'params' => []];

			return [];
		}

		function db_fetch_row_prepared(string $sql, array $params = []) : array {
			$GLOBALS['queries'][] = ['fn' => 'row_prepared', 'sql' => $sql, 'params' => $params];

			if (str_contains($sql, 'FROM color_template_items') && $params[0] == 42) {
				return ['sequence' => 9];
			}

			return [];
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			$GLOBALS['queries'][] = ['fn' => 'assoc', 'sql' => $sql, 'params' => $params];

			return str_contains($sql, 'FROM aggregate_graphs_items AS pagi') ? [['aggregate_graph_id' => 88, 'local_graph_id' => 701]] : [];
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			$GLOBALS['queries'][] = ['fn' => 'cell', 'sql' => $sql, 'params' => $params];

			if (str_contains($sql, 'SELECT id') && str_contains($sql, 'FROM aggregate_graphs')) {
				return 88;
			}

			if (str_contains($sql, 'SELECT local_graph_id') && str_contains($sql, 'FROM aggregate_graphs')) {
				return 555;
			}

			return 0;
		}

		function db_execute(string $sql) : bool {
			$GLOBALS['deletes'][]       = $sql;
			$GLOBALS['delete_params'][] = [];

			return true;
		}

		function db_execute_prepared(string $sql, array $params = []) : bool {
			$GLOBALS['deletes'][]       = $sql;
			$GLOBALS['delete_params'][] = $params;

			return true;
		}

		require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';
		cacti_fixture_source_function($repo . '/lib/database.php', 'db_in_params', '');

		require_once $repo . '/lib/aggregate.php';

		$seq_found    = get_next_sequence(42, 'sequence', 'color_template_items', 'color_template_id=7', 'color_template_id');
		$seq_missing  = get_next_sequence(99, 'sequence', 'color_template_items', 'color_template_id=7', 'color_template_id');
		$stacked_zero = aggregate_is_stacked_graph(0);
		aggregate_prune_graphs(555);

		print json_encode([
			'seq_found'     => $seq_found,
			'seq_missing'   => $seq_missing,
			'stacked_zero'  => $stacked_zero,
			'queries'       => $GLOBALS['queries'],
			'deletes'       => $GLOBALS['deletes'],
			'delete_params' => $GLOBALS['delete_params'],
		]);

		break;
	case 'update_host_template':
		$GLOBALS['assoc_queries'] = [];
		$GLOBALS['executes']      = [];

		function object_cache_get_totals(string $class, mixed $object_ids, bool $diff = false) : void {
		}

		function object_cache_update_totals(string $class) : void {
		}

		function api_plugin_hook_function(string $name, mixed $parm = null) : mixed {
			return $parm;
		}

		function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
			// the local Data Collector, so no remote pushes
			return 1;
		}

		function db_execute_prepared(string $sql, array $params = []) : bool {
			$GLOBALS['executes'][] = ['sql' => preg_replace('/\s+/', ' ', $sql), 'params' => $params];

			return true;
		}

		function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
			$GLOBALS['assoc_queries'][] = ['sql' => $sql, 'params' => $params];

			return str_contains($sql, 'HAVING gtid IS NULL') ? [['id' => 33, 'name' => 'Unused', 'gtid' => null]] : [];
		}

		require_once $repo . '/lib/api_device.php';

		api_device_update_host_template(5, 2);

		$unused = array_values(array_filter($GLOBALS['assoc_queries'], static fn (array $q) : bool => str_contains($q['sql'], 'HAVING gtid IS NULL')));

		print json_encode([
			'unused_params' => $unused[0]['params'] ?? null,
			'executes'      => $GLOBALS['executes'],
		]);

		break;
	case 'grow_right_pane_tree':
	case 'site_graphs':
	case 'host_group_data':
	case 'pager_link':
		define('CACTI_PATH_INCLUDE', $repo . '/include');
		define('CACTI_PATH_LIBRARY', $repo . '/lib');
		define('CACTI_PATH_URL', '/');
		define('POLLER_ID', 1);
		define('CACTI_WEB', false);
		define('CACTI_SERVER_OS', 'unix');

		// include/global_arrays.php, which the pane re-includes, runs in the global namespace
		function __x(string $context, string $s, ...$args) : string {
			return $args ? vsprintf($s, $args) : $s;
		}

		function read_config_option(string $name, bool $force = false) : mixed {
			return '';
		}

		function get_rrdtool_version() : string {
			return '1.7.2';
		}

		function cacti_version_compare(string $a, string $b, string $op = '>=') : bool {
			return version_compare($a, $b, $op);
		}

		function is_realm_allowed(int $realm) : bool {
			return false;
		}

		function get_auth_realms(bool $login = false) : array {
			return [];
		}

		function api_plugin_hook(string $name) : void {
		}

		// the pane's own collaborators are namespaced so lib/html_tree.php's siblings stay unloaded
		require dirname(__DIR__) . '/Helpers/SourceSlice.php';
		require __DIR__ . '/tree_right_pane_probe_stubs.php';

		cacti_fixture_source_function($repo . '/lib/html_tree.php', 'html_tree_parse_host_group_data', 'TreeRightPaneProbe');
		cacti_fixture_source_function($repo . '/lib/html_tree.php', 'grow_right_pane_tree', 'TreeRightPaneProbe');

		if ($scenario === 'site_graphs') {
			$wheres = [];

			foreach (['-1', '', '0', '7,8'] as $templates) {
				$GLOBALS['right_pane'] = ['type' => 'site', 'request' => ['site_id' => '3', 'graph_template_id' => $templates]];

				ob_start();
				TreeRightPaneProbe\grow_right_pane_tree(1, 10, '');
				ob_end_clean();

				$wheres[] = [$templates, $GLOBALS['right_pane']['graphs_where'], $GLOBALS['right_pane']['aggregates_where']];
			}

			print json_encode($wheres);

			break;
		}

		if ($scenario === 'host_group_data') {
			$panes = [];

			foreach (['gt:4', 'dq:6', 'dq:0', 'dqi:6:eth0', 'dqi:6', 'gt:abc', 'dqi:x:1'] as $hgd) {
				$GLOBALS['right_pane'] = ['type' => 'site', 'request' => ['hgd' => $hgd]];

				ob_start();
				TreeRightPaneProbe\grow_right_pane_tree(1, 10, $hgd);
				$html = (string) ob_get_clean();

				preg_match("/<div class='tableHeaderGraph left'><span>(.*?)<\/span><\/div>/", $html, $title);

				$panes[$hgd] = [$title[1] ?? null, $GLOBALS['right_pane']['graphs_where']];
			}

			print json_encode($panes);

			break;
		}

		if ($scenario === 'pager_link') {
			$links = [];

			foreach (['dq:6', 'dqi:6:2001:db8::1', 'dqi:6:Research & Dev', 'dqi:6:50%25'] as $hgd) {
				$GLOBALS['right_pane'] = ['type' => 'site', 'request' => ['hgd' => $hgd]];

				ob_start();
				TreeRightPaneProbe\grow_right_pane_tree(1, 10, $hgd);
				ob_end_clean();

				parse_str((string) parse_url($GLOBALS['right_pane']['pager'], PHP_URL_QUERY), $query);

				$links[$hgd] = $query['hgd'];
			}

			print json_encode($links);

			break;
		}

		ob_start();
		TreeRightPaneProbe\grow_right_pane_tree(1, 10, '');
		$html = (string) ob_get_clean();

		preg_match('/var navBar = (.*?);\n/', $html, $nav);

		print json_encode(['nav_bar' => $nav[1] ?? null]);

		break;
	default:
		fwrite(STDERR, "unknown scenario: $scenario\n");

		exit(2);
}
