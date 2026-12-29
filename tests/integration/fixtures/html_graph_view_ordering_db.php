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
*/

declare(strict_types = 1);

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

/**
 * Counting PDOStatement wrapper so sqlite SELECT queries report accurate
 * rowCount() values for lib/database.php callers.
 */
if (!class_exists('HtmlGraphViewOrderingStatement', false)) {
	class HtmlGraphViewOrderingStatement extends PDOStatement {
		/** @var array<int, array<string, mixed>>|null */
		private ?array $rows = null;
		private int $cursor  = 0;

		protected function __construct() {
		}

		public function execute(?array $params = null) : bool {
			$executed     = parent::execute($params);
			$this->rows   = $this->columnCount() > 0 ? parent::fetchAll(PDO::FETCH_ASSOC) : null;
			$this->cursor = 0;

			return $executed;
		}

		public function rowCount() : int {
			return $this->rows === null ? parent::rowCount() : count($this->rows);
		}

		public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args) : array {
			return $this->rows ?? parent::fetchAll($mode, ...$args);
		}

		public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0) : mixed {
			if ($this->rows === null) {
				return parent::fetch($mode, $cursorOrientation, $cursorOffset);
			}

			$row = $this->rows[$this->cursor++] ?? null;

			if ($row === null) {
				return false;
			}

			return match ($mode) {
				PDO::FETCH_NUM    => array_values($row),
				PDO::FETCH_BOTH   => $row + array_values($row),
				PDO::FETCH_COLUMN => reset($row),
				PDO::FETCH_OBJ    => (object) $row,
				default           => $row,
			};
		}

		public function fetchColumn(int $column = 0) : mixed {
			if ($this->rows === null) {
				return parent::fetchColumn($column);
			}

			$row = $this->rows[$this->cursor++] ?? null;

			return $row === null ? false : (array_values($row)[$column] ?? false);
		}
	}
}

/**
 * FakeMySQLPDO subclass adding the MySQL helper functions and statement
 * translations exercised by html_graph_preview_view(), html_graph_list_view(),
 * and get_allowed_graphs() against an in-memory SQLite database.
 */
if (!class_exists('HtmlGraphViewOrderingPDO', false)) {
	class HtmlGraphViewOrderingPDO extends FakeMySQLPDO {
		public function __construct() {
			parent::__construct();
			$this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [HtmlGraphViewOrderingStatement::class, []]);
			$this->sqliteCreateFunction('IF', static fn ($cond, $a, $b) => $cond ? $a : $b, 3);
			$this->sqliteCreateFunction('CONCAT', static fn (...$parts) => implode('', array_map('strval', $parts)), -1);
			$this->sqliteCreateFunction('FROM_UNIXTIME', static fn ($ts) => gmdate('Y-m-d H:i:s', (int) $ts), 1);
		}

		public function prepare(string $query, array $options = []) : PDOStatement|false {
			$query = preg_replace('/\bSQL_NO_CACHE\b/', '', $query);

			if (preg_match('/^\s*SHOW\s+GLOBAL\s+VARIABLES\b/i', $query) === 1) {
				$query = "SELECT 'max_allowed_packet' AS Variable_name, '4194304' AS Value UNION ALL SELECT 'version', '8.0.0'";
			}

			if (preg_match('/^\s*KILL\b/i', $query) === 1) {
				$query = 'SELECT 1';
			}

			// SQLite resolves unaliased GROUP BY column names against joined tables
			// before SELECT aliases; positional grouping matches MySQL semantics.
			$query = str_replace('GROUP BY id, name', 'GROUP BY 1, 2', $query);

			return parent::prepare($query, $options);
		}
	}
}

/**
 * Seeds a multi-site, multi-graph SQLite database with pairwise-distinct
 * orderings across title_cache, cf=avg p95n DESC, cf=max peak ASC, and
 * cf=avg average ASC (the clamped fallback order).
 *
 * Site 1 graphs: 101, 102, 104, 105
 *   - title_cache ASC:            [101, 102, 104, 105]
 *   - cf=avg, p95n DESC:          [104, 102, 105, 101]
 *   - cf=max, peak ASC:           [102, 105, 101, 104]
 *   - cf=avg, average ASC:        [101, 105, 104, 102]
 * Site 2 graphs: 103
 *
 * @param string $dsstats_enable 'on' or ''
 */
function html_graph_ordering_seed_db(string $dsstats_enable = 'on') : HtmlGraphViewOrderingPDO {
	$db = new HtmlGraphViewOrderingPDO();

	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$stmt = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');

	foreach ([
		['auth_method', '0'],
		['dsstats_enable', $dsstats_enable],
		['graph_auth_method', '1'],
		['preview_graphs_per_page', '20'],
		['num_rows_table', '20'],
		['page_refresh', '300'],
		['log_destination', '0'],
		['log_verbosity', '0'],
	] as $setting) {
		$stmt->execute($setting);
	}

	$db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
	$user_stmt = $db->prepare('INSERT INTO settings_user (user_id, name, value) VALUES (?, ?, ?)');

	foreach ([
		[1, 'page_refresh', '300'],
		[1, 'default_timespan', '1'],
		[1, 'num_columns', '2'],
		[1, 'preview_graphs_per_page', '20'],
		[1, 'show_business_hours', ''],
		[1, 'thumbnail_section_preview', ''],
		[1, 'hide_disabled', ''],
		[1, 'custom_fonts', ''],
		[1, 'default_width', '500'],
		[1, 'default_height', '120'],
		[1, 'graph_actions_display', 'menu'],
		[1, 'show_graph_title', 'on'],
		[0, 'hide_disabled', ''],
	] as $user_setting) {
		$user_stmt->execute($user_setting);
	}

	$db->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT)');
	$db->exec("INSERT INTO sites VALUES (1, 'Site Alpha'), (2, 'Site Beta')");

	$db->exec('CREATE TABLE host (
		id INTEGER PRIMARY KEY,
		site_id INTEGER,
		description TEXT,
		hostname TEXT,
		location TEXT,
		disabled TEXT,
		deleted TEXT
	)');
	$db->exec("INSERT INTO host VALUES
		(1, 1, 'Host Alpha', 'alpha.example.net', 'Rack 1', '', ''),
		(2, 2, 'Host Beta', 'beta.example.net', 'Rack 2', '', ''),
		(3, 1, 'Host Gamma', 'gamma.example.net', 'Rack 1', '', '')");

	$db->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT, hash TEXT)');
	$db->exec("INSERT INTO graph_templates VALUES (1, 'Interface Traffic', 'h1')");

	$db->exec('CREATE TABLE graph_local (
		id INTEGER PRIMARY KEY,
		graph_template_id INTEGER,
		host_id INTEGER,
		snmp_query_id INTEGER,
		snmp_query_graph_id INTEGER,
		snmp_index TEXT
	)');
	$db->exec("INSERT INTO graph_local VALUES
		(101, 1, 1, 0, 0, ''),
		(102, 1, 1, 0, 0, ''),
		(103, 1, 2, 0, 0, ''),
		(104, 1, 3, 0, 0, ''),
		(105, 1, 3, 0, 0, '')");

	$db->exec('CREATE TABLE graph_templates_graph (
		id INTEGER PRIMARY KEY,
		local_graph_id INTEGER,
		graph_template_id INTEGER,
		title_cache TEXT,
		width INTEGER,
		height INTEGER
	)');
	$db->exec("INSERT INTO graph_templates_graph VALUES
		(1, 101, 1, 'Graph Alpha', 500, 120),
		(2, 102, 1, 'Graph Bravo', 500, 120),
		(3, 103, 1, 'Graph Charlie', 500, 120),
		(4, 104, 1, 'Graph Delta', 500, 120),
		(5, 105, 1, 'Graph Echo', 500, 120)");

	$db->exec('CREATE TABLE data_template_rrd (
		id INTEGER PRIMARY KEY,
		local_data_id INTEGER,
		data_source_name TEXT
	)');
	$db->exec("INSERT INTO data_template_rrd VALUES
		(201, 301, 'traffic_in'),
		(202, 302, 'traffic_in'),
		(203, 303, 'traffic_in'),
		(204, 304, 'traffic_in'),
		(205, 305, 'traffic_in')");

	$db->exec('CREATE TABLE graph_templates_item (
		id INTEGER PRIMARY KEY,
		local_graph_id INTEGER,
		task_item_id INTEGER
	)');
	$db->exec('INSERT INTO graph_templates_item VALUES
		(1, 101, 201),
		(2, 102, 202),
		(3, 103, 203),
		(4, 104, 204),
		(5, 105, 205)');

	$db->exec('CREATE TABLE data_source_stats_daily (
		local_data_id INTEGER,
		rrd_name TEXT,
		cf INTEGER,
		average REAL,
		peak REAL,
		p25n REAL,
		p50n REAL,
		p75n REAL,
		p90n REAL,
		p95n REAL,
		sum REAL
	)');
	$db->exec("INSERT INTO data_source_stats_daily VALUES
		(301, 'traffic_in', 0, 15, 50, 5, 10, 15, 18, 20, 150),
		(302, 'traffic_in', 0, 45, 40, 15, 30, 45, 65, 80, 450),
		(303, 'traffic_in', 0, 50, 80, 10, 20, 35, 50, 60, 500),
		(304, 'traffic_in', 0, 35, 60, 20, 40, 60, 80, 95, 350),
		(305, 'traffic_in', 0, 25, 30, 12, 22, 32, 42, 50, 250),
		(301, 'traffic_in', 1, 11, 300, 10, 20, 30, 40, 310, 110),
		(302, 'traffic_in', 1, 22, 100, 10, 20, 30, 40, 110, 220),
		(303, 'traffic_in', 1, 33, 250, 10, 20, 30, 40, 260, 330),
		(304, 'traffic_in', 1, 44, 400, 10, 20, 30, 40, 410, 440),
		(305, 'traffic_in', 1, 55, 200, 10, 20, 30, 40, 210, 550)");

	$db->exec('CREATE TABLE user_auth (
		id INTEGER PRIMARY KEY,
		username TEXT,
		policy_graphs INTEGER,
		policy_hosts INTEGER,
		policy_graph_templates INTEGER,
		policy_trees INTEGER,
		show_preview TEXT,
		show_list TEXT,
		show_tree TEXT,
		graph_settings TEXT,
		reset_perms INTEGER DEFAULT 0
	)');
	$db->exec("INSERT INTO user_auth VALUES (1, 'admin', 1, 1, 1, 1, 'on', 'on', 'on', 'on', 0)");

	$db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$db->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_group (
		id INTEGER PRIMARY KEY,
		name TEXT,
		enabled TEXT,
		policy_graphs INTEGER,
		policy_hosts INTEGER,
		policy_graph_templates INTEGER,
		policy_trees INTEGER,
		show_preview TEXT,
		show_list TEXT,
		show_tree TEXT,
		graph_settings TEXT
	)');
	$db->exec('CREATE TABLE user_auth_group_members (user_id INTEGER, group_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
	$db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_row_cache (user_id INTEGER, class TEXT, hash TEXT, total_rows INTEGER, time TEXT)');
	$db->exec('CREATE TABLE reports (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT)');
	$db->exec('CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, name TEXT)');
	$db->exec('CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, snmp_query_id INTEGER, graph_template_id INTEGER, name TEXT)');
	$db->exec('CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY, name TEXT, hook TEXT, file TEXT, function TEXT, status INTEGER)');
	$db->exec('CREATE TABLE aggregate_graphs (id INTEGER PRIMARY KEY, local_graph_id INTEGER, aggregate_template_id INTEGER)');
	$db->exec('CREATE TABLE aggregate_graph_templates (id INTEGER PRIMARY KEY, name TEXT)');

	return $db;
}

/**
 * Points Cacti's default database handle and session/view globals at the
 * seeded SQLite connection.
 *
 * @param PDO $conn Seeded database handle.
 */
function html_graph_ordering_wire_env(PDO $conn) : void {
	$GLOBALS['database_hostname']          = 'unittest';
	$GLOBALS['database_port']              = 0;
	$GLOBALS['database_default']           = 'unittest';
	$GLOBALS['database_total_queries']     = 0;
	$GLOBALS['database_sessions']          = ['unittest:0:unittest' => $conn];
	$GLOBALS['config']                     = $GLOBALS['config'] ?? [];
	$GLOBALS['config'][OPTIONS_CLI]        = [];
	$GLOBALS['config']['cacti_version']    = defined('CACTI_VERSION') ? CACTI_VERSION : '1.3.0';
	$GLOBALS['config']['cacti_db_version'] = defined('CACTI_VERSION') ? CACTI_VERSION : '1.3.0';
	$GLOBALS['settings_user']              = $GLOBALS['settings_user'] ?? [];
	$GLOBALS['no_session_write']           = $GLOBALS['no_session_write'] ?? [];
	$GLOBALS['is_request_ajax']            = true;
	$GLOBALS['item_rows']                  = [-1 => 'Default', 2 => '2', 4 => '4', 10 => '10', 20 => '20'];
	$GLOBALS['graphs_per_page']            = [2 => '2', 4 => '4', 10 => '10', 20 => '20'];
	$GLOBALS['realtime_window']            = [60 => '1 Minute'];
	$GLOBALS['realtime_refresh']           = [5 => '5 Seconds'];
	$GLOBALS['graph_timespans']            = [1 => 'Last Half Hour'];
	$GLOBALS['graph_timeshifts']           = [1 => '30 Minutes'];
	$GLOBALS['alignment']                  = [1 => 'Center'];
	$GLOBALS['graph_sources']              = [0 => 'Not Templated', 1 => 'Data Query', 2 => 'Template'];
	$GLOBALS['navigation']                 = [
		'index.php:'             => ['title' => 'Console', 'mapping' => '', 'url' => 'index.php', 'level' => 0],
		'graph_view.php:'        => ['title' => 'Graphs', 'mapping' => '', 'url' => 'graph_view.php', 'level' => 0],
		'graph_view.php:preview' => ['title' => 'Preview Mode', 'mapping' => 'graph_view.php:', 'url' => 'graph_view.php', 'level' => 1],
		'graph_view.php:list'    => ['title' => 'List Mode', 'mapping' => 'graph_view.php:', 'url' => 'graph_view.php', 'level' => 1],
	];

	$_SESSION[OPTIONS_WEB]                     = [];
	$_SESSION[OPTIONS_USER]                    = [
		'page_refresh'              => 300,
		'default_timespan'          => 1,
		'num_columns'               => 2,
		'preview_graphs_per_page'   => 20,
		'show_business_hours'       => '',
		'thumbnail_section_preview' => '',
		'hide_disabled'             => '',
		'custom_fonts'              => '',
		'default_width'             => 500,
		'default_height'            => 120,
		'graph_actions_display'     => 'menu',
		'show_graph_title'          => 'on',
	];
	$_SESSION[SESS_USER_ID]                      = 1;
	$_SESSION[SESS_USER_PERMS_KEY]               = 0;
	$_SESSION[SESS_SIMPLE_PERMS]                 = [0 => true]; // auth_method 0 lists as user 0
	$_SESSION['refresh']                         = ['seconds' => 300, 'page' => '/graph_view.php', 'logout' => 'false'];
	$_SESSION['sess_current_timespan']           = 1;
	$_SESSION['sess_current_timespan_begin_now'] = time() - 3600;
	$_SESSION['sess_current_timespan_end_now']   = time();

	$_SERVER['SCRIPT_NAME']     = '/graph_view.php';
	$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . '/graph_view.php';
	$_SERVER['PHP_SELF']        = '/graph_view.php';

	if (empty($_SERVER['REQUEST_URI'])) {
		$_SERVER['REQUEST_URI'] = '/graph_view.php?action=preview';
	}
}
