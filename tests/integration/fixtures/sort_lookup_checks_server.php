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

/*
 * Live HTTP + SQLite router for SortLookupChecksE2eTest.
 *
 * Served by `php -S 127.0.0.1:<port> sort_lookup_checks_server.php` with
 * SORT_LOOKUP_E2E_DB pointing at a file-based SQLite database and
 * SORT_LOOKUP_E2E_SESSION_DIR pointing at a per-test PHP session directory.
 *
 * Exercises the unmodified production code in lib/html.php, lib/html_tree.php,
 * lib/html_utility.php, lib/auth.php, lib/api_tree.php, and user_group_admin.php
 * over real HTTP GET requests with persistent session cookies and real SQLite
 * query execution through FakeMySQLPDO.
 */

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);

	exit;
}

$db_path     = (string) getenv('SORT_LOOKUP_E2E_DB');
$session_dir = (string) getenv('SORT_LOOKUP_E2E_SESSION_DIR');

if ($db_path === '' || !is_file($db_path)) {
	http_response_code(500);
	print 'Missing SORT_LOOKUP_E2E_DB fixture database';

	exit;
}

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/FakeMySQLPDO.php';

/**
 * File-backed SQLite subclass of FakeMySQLPDO so state persists across live
 * HTTP requests served by php -S while keeping FakeMySQLPDO's MySQL syntax
 * rewrites and strict exception mode.
 */
final class SortLookupFilePDO extends FakeMySQLPDO {
	public function __construct(string $sqlite_path) {
		PDO::__construct('sqlite:' . $sqlite_path);
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		return parent::prepare($this->rewriteFunctions($query), $options);
	}

	public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
		$rewritten = $this->rewriteFunctions($statement);

		return $fetchMode === null
			? parent::query($rewritten)
			: parent::query($rewritten, $fetchMode, ...$fetchModeArgs);
	}

	public function exec(string $statement) : int|false {
		return parent::exec($this->rewriteFunctions($statement));
	}

	private function rewriteFunctions(string $sql) : string {
		$trim = ltrim($sql);

		if (preg_match('/^SHOW\s+GLOBAL\s+VARIABLES\b/i', $trim)) {
			return "SELECT 'version' AS Variable_name, '8.0.36' AS Value UNION ALL SELECT 'version_comment', 'MySQL'";
		}

		return (string) preg_replace('/FROM_UNIXTIME\s*\(([^)]+)\)/i', "datetime($1, 'unixepoch')", $sql);
	}
}

global $database_sessions, $database_hostname, $database_port, $database_default, $db_cnn_id, $config, $group_actions;

$pdo = new SortLookupFilePDO($db_path);

// Wire the SQLite PDO handle before include/global.php runs so db_table_exists()
// caches live SQLite table presence rather than false against an unwired connection.
$database_sessions['localhost:3306:cacti'] = $pdo;

if ($session_dir !== '' && is_dir($session_dir)) {
	session_save_path($session_dir);
}

session_name('CACTI_SORT_LOOKUP_E2E');

$no_http_headers = true;
$_SERVER['argv'] = ['sort_lookup_checks_server.php'];

require_once $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/lib/html_tree.php';
require_once $root . '/lib/api_tree.php';

$database_sessions["$database_hostname:$database_port:$database_default"] = $pdo;
$db_cnn_id                                                                = $pdo;
$config['config_options_array']                                           = [];
$config['user_setting_array']                                             = [];
$config['url_path']                                                       = '/';

if (session_status() !== PHP_SESSION_ACTIVE) {
	session_start();
}

$request_uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path        = (string) parse_url($request_uri, PHP_URL_PATH);

$_SERVER['SCRIPT_NAME'] = $path;
$_SERVER['PHP_SELF']    = $path;

// Authenticate as user 2 by default (policy_trees = deny, explicitly allowed tree 5 only).
$as_user = isset($_GET['as_user']) && is_numeric($_GET['as_user']) ? (int) $_GET['as_user'] : 2;

$_SESSION[SESS_USER_ID] = $as_user;

// Clear cached tree permissions and user settings between HTTP requests so each request checks SQLite live.
unset($_SESSION[SESS_TREE_PERMS], $_SESSION[OPTIONS_USER]);

if ($path === '/session_seed.php') {
	$mode   = (string) ($_GET['mode'] ?? '');
	$seeded = 'none';

	// Stored sort orders are kept under the name of the script that runs, which is this one.
	$table = '0_' . str_replace('.php', '', (string) get_current_page());

	if ($mode === 'stale_cdef') {
		unset($_SESSION['sess_cdef_sort_column'], $_SESSION['sess_cdef_sort_direction']);
		$_SESSION['valid_sort_columns']['/cdef.php'] = ['name', 'graphs', 'templates'];
		$_SESSION['sort_data'][$table]               = ['hash' => 'ASC', 'templates' => 'DESC'];
		$_SESSION['sort_string'][$table]             = 'ORDER BY `hash` ASC, `templates` DESC';
		$seeded                                      = 'stale_cdef';
	} elseif ($mode === 'orphan_cdef') {
		unset($_SESSION['sort_data'][$table], $_SESSION['valid_sort_columns']['/cdef.php']);
		$_SESSION['sort_string'][$table] = 'ORDER BY `hash` ASC';
		$seeded                          = 'orphan_cdef';
	} elseif ($mode === 'cross_script_cdef') {
		$_SESSION['valid_sort_columns']['/cdef.php'] = ['name', 'graphs', 'templates'];
		$seeded                                      = 'cross_script_cdef';
	} elseif ($mode === 'user_group_extra_column') {
		// Simulate another table on user_group_admin.php having listed 'id' in the script session list.
		$_SESSION['valid_sort_columns']['/user_group_admin.php'] = ['name', 'members', 'description', 'policy_graphs', 'policy_hosts', 'policy_graph_templates', 'enabled', 'id'];
		$seeded                                                  = 'user_group_extra_column';
	}

	header('Content-Type: application/json');
	print json_encode(['seeded' => $seeded], JSON_THROW_ON_ERROR);

	exit;
}

if ($path === '/cdef.php') {
	$filters = [
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'name',
			'options' => ['options' => 'sanitize_search_string'],
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string'],
		],
	];

	if (!isrv('skip_validate')) {
		validate_store_request_vars($filters, 'sess_cdef');
	}

	if (isrv('remove_col')) {
		remove_column_from_order_string((string) gnrv('remove_col'));
	}

	$sql_order = get_order_string();
	$rows      = db_fetch_assoc_prepared("SELECT id, name, graphs, templates, hash FROM cdef $sql_order", []);

	$display_text = [
		'name' => [
			'display' => 'CDEF Name',
			'sort'    => 'ASC',
		],
		'nosort' => [
			'display' => 'Deletable',
			'align'   => 'right',
		],
		'graphs' => [
			'display' => 'Graphs Using',
			'align'   => 'right',
			'sort'    => 'DESC',
		],
		'templates' => [
			'display' => 'Templates Using',
			'align'   => 'right',
			'sort'    => 'DESC',
		],
	];

	header('Content-Type: text/html; charset=utf-8');
	header('X-Cacti-Order-By: ' . $sql_order);

	print "<!doctype html><html><body><table id='cdef-list'>\n";
	html_header_sort_checkbox($display_text, (string) grv('sort_column'), (string) grv('sort_direction'), false);
	print "<tbody>\n";

	foreach ($rows as $row) {
		print "<tr class='cdef-row' data-id='" . (int) $row['id'] . "' data-name='" . htmle((string) $row['name']) . "'>"
			. "<td class='col-name'>" . htmle((string) $row['name']) . '</td>'
			. "<td class='col-deletable'>Yes</td>"
			. "<td class='col-graphs'>" . (int) $row['graphs'] . '</td>'
			. "<td class='col-templates'>" . (int) $row['templates'] . '</td>'
			. "</tr>\n";
	}

	print "</tbody></table></body></html>\n";

	exit;
}

if ($path === '/pollers.php') {
	$filters = [
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'name',
			'options' => ['options' => 'sanitize_search_string'],
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string'],
		],
	];

	validate_store_request_vars($filters, 'sess_pollers');

	$sql_order = get_order_string();
	$rows      = db_fetch_assoc_prepared("SELECT id, name, hostname, status, dbpass, dbsslkey FROM poller $sql_order", []);

	$display_text = [
		'name' => [
			'display' => 'Name',
			'sort'    => 'ASC',
		],
		'hostname' => [
			'display' => 'Hostname',
			'sort'    => 'ASC',
		],
		'status' => [
			'display' => 'Status',
			'sort'    => 'ASC',
		],
	];

	if (isrv('include_credential_header') && gnrv('include_credential_header') === '1') {
		$display_text['dbpass'] = [
			'display' => 'DB Pass',
			'sort'    => 'ASC',
		];
	}

	header('Content-Type: text/html; charset=utf-8');
	header('X-Cacti-Order-By: ' . $sql_order);

	print "<!doctype html><html><body><table id='poller-list'>\n";
	html_header_sort($display_text, (string) grv('sort_column'), (string) grv('sort_direction'));
	print "<tbody>\n";

	foreach ($rows as $row) {
		print "<tr class='poller-row' data-id='" . (int) $row['id'] . "' data-name='" . htmle((string) $row['name']) . "'>"
			. "<td class='col-name'>" . htmle((string) $row['name']) . '</td>'
			. "<td class='col-hostname'>" . htmle((string) $row['hostname']) . '</td>'
			. "<td class='col-status'>" . (int) $row['status'] . '</td>'
			. "</tr>\n";
	}

	print "</tbody></table></body></html>\n";

	exit;
}

if ($path === '/user_group_admin.php') {
	cacti_fixture_source_function($root . '/user_group_admin.php', 'user_group', '');

	$group_actions = [
		1 => 'Delete',
		2 => 'Copy',
		3 => 'Enable',
		4 => 'Disable',
	];

	header('Content-Type: text/html; charset=utf-8');

	print "<!doctype html><html><body>\n";
	user_group();
	print "\n</body></html>\n";

	exit;
}

if ($path === '/graph_view.php') {
	header('Content-Type: text/html; charset=utf-8');
	html_tree_get_node();

	exit;
}

http_response_code(404);
print 'Unknown fixture route';
