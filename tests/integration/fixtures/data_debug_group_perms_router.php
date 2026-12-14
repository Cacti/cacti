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

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);

	exit;
}

/*
 * Built-in PHP HTTP server router for end-to-end verification of:
 * - debug_view() in data_debug.php
 * - dsdebug_poller_bottom(), dsdebug_format_value(), dsdebug_repair_status() in lib/dsdebug.php
 * - get_policy_join_select(), get_policy_where(), get_permission_string() in lib/auth.php
 *
 * All database reads and writes flow through lib/database.php against a
 * file-based SQLite database wrapped by FakeMySQLPDO.
 */

$root    = dirname(__DIR__, 3);
$dbPath  = getenv('CACTI_E2E_SQLITE_DB');
$rraPath = getenv('CACTI_E2E_RRA_PATH');

if ($dbPath === false || $dbPath === '' || $rraPath === false || $rraPath === '') {
	http_response_code(500);
	print 'Missing CACTI_E2E_SQLITE_DB or CACTI_E2E_RRA_PATH';

	return true;
}

if (!defined('CACTI_PATH_RRA')) {
	define('CACTI_PATH_RRA', $rraPath);
}

if (!defined('CACTI_SERVER_OS')) {
	define('CACTI_SERVER_OS', 'unix');
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 1);
	define('POLLER_VERBOSITY_LOW', 2);
	define('POLLER_VERBOSITY_MEDIUM', 3);
	define('POLLER_VERBOSITY_HIGH', 4);
	define('POLLER_VERBOSITY_DEBUG', 5);
	define('POLLER_VERBOSITY_DEVDBG', 6);
}

require_once $root . '/tests/Helpers/FakeMySQLPDO.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

if (!class_exists('DataDebugE2eSqlitePDO')) {
	/**
	 * File-backed FakeMySQLPDO subclass so multiple HTTP requests share
	 * persistent SQLite state while preserving FakeMySQLPDO's MySQL syntax
	 * translations for lib/database.php.
	 */
	final class DataDebugE2eSqlitePDO extends FakeMySQLPDO {
		public function __construct(string $dsn) {
			PDO::__construct($dsn);
			$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
			$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		}
	}
}

$GLOBALS['config']                 = [];
$GLOBALS['database_hostname']      = 'e2e-sqlite';
$GLOBALS['database_port']          = 3306;
$GLOBALS['database_default']       = 'cacti_e2e';
$GLOBALS['database_total_queries'] = 0;
$GLOBALS['database_log']           = false;
$GLOBALS['database_last_error']    = '';
$GLOBALS['affected_rows']          = [];
$GLOBALS['database_details']       = [];
$GLOBALS['tableCount']             = ['data_debug:0' => 0];
$GLOBALS['graph_auth_method']      = 1;

$pdo                          = new DataDebugE2eSqlitePDO('sqlite:' . $dbPath);
$GLOBALS['database_sessions'] = [
	$GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default'] => $pdo,
];

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function __esc(string $text, mixed ...$args) : string {
	return htmle(__($text, ...$args));
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_count(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_object_hash(mixed $object) : string {
	return is_object($object) ? spl_object_hash($object) : '';
}

function cacti_unserialize(mixed $value) : mixed {
	if (!is_string($value) || $value === '') {
		return [];
	}

	return unserialize($value, ['allowed_classes' => false]);
}

function cacti_log(string $string, bool $output = false, string $environ = 'SYSTEM', int $level = 0) : void {
}

function cacti_debug_backtrace(string $header = '', bool $output = true, bool $web = true, int $start = 0, int $limit = 0) : string {
	return '';
}

function set_config_option(string $config_name, mixed $value) : void {
}

function read_config_option(string $config_name, bool $force = false) : mixed {
	if ($config_name === 'graph_auth_method') {
		return (string) $GLOBALS['graph_auth_method'];
	}

	if ($config_name === 'path_rrdtool') {
		return '/usr/bin/rrdtool';
	}

	return '';
}

function read_user_setting(string $config_name, mixed $default = false, bool $force = false, mixed $user = 0) : mixed {
	if (str_starts_with($config_name, 'visible_columns_')) {
		return '{}';
	}

	return $default;
}

function gfrv(string $name) : int {
	return isset($_GET[$name]) ? (int) $_GET[$name] : 0;
}

function grv(string $name) : string {
	return isset($_GET[$name]) ? (string) $_GET[$name] : '';
}

function html_escape_url(string $url) : string {
	return htmle($url);
}

function form_get_table_id(mixed $increment = false) : string {
	return 'data_debug:0';
}

function prepare_validate_result(mixed $value) : bool {
	return is_numeric($value) || (is_string($value) && $value !== '' && $value !== 'U');
}

function is_resource_writable(string $path) : bool {
	return is_writable($path);
}

function get_running_user() : string {
	return 'poller';
}

function rrdtool_function_info(int $id) : array {
	return file_exists(get_data_source_path($id, true)) ? ['last_update' => 2000] : [];
}

function rrdtool_cacti_compare(int $id, array $rrdinfo) : array {
	return [];
}

function debug_process_status(mixed $id) : string {
	$status = db_fetch_row_prepared('SELECT done, issue FROM data_debug WHERE datasource = ?', [(int) $id]);

	if (!cacti_sizeof($status)) {
		return 'notset';
	}

	if ($status['issue'] === null) {
		return 'waiting';
	}

	return (int) $status['done'] === 1 ? 'complete' : 'analysis';
}

function get_data_source_title(mixed $id) : string {
	$row = db_fetch_row_prepared('SELECT name_cache FROM data_template_data WHERE local_data_id = ?', [(int) $id]);

	return isset($row['name_cache']) ? (string) $row['name_cache'] : 'Unknown Data Source';
}

function get_data_source_path(mixed $id, bool $expand = true) : string {
	$row = db_fetch_row_prepared('SELECT data_source_path FROM data_template_data WHERE local_data_id = ?', [(int) $id]);

	if (!isset($row['data_source_path'])) {
		return '';
	}

	return $expand
		? str_replace('<path_rra>', CACTI_PATH_RRA, (string) $row['data_source_path'])
		: (string) $row['data_source_path'];
}

function html_start_box(string $title, mixed ...$args) : void {
	print "<div class='cactiTableTitle'>" . $title . "</div>\n<table>\n";
}

function html_header(array $columns) : void {
	print '<tr>';

	foreach ($columns as $column) {
		print '<th>' . htmle((string) $column) . '</th>';
	}

	print "</tr>\n";
}

function html_end_box(mixed ...$args) : void {
	print "</table>\n";
}

function form_alternate_row(mixed $row_id = '', bool $light = false, bool $disabled = false) : void {
	print "<tr id='" . htmle((string) $row_id) . "'>";
}

function form_end_row() : void {
	print "</tr>\n";
}

require_once $root . '/lib/database.php';
require_once $root . '/lib/auth.php';
require_once $root . '/lib/dsdebug.php';

cacti_fixture_source_function($root . '/lib/functions.php', 'clean_up_lines', '');
cacti_fixture_source_function($root . '/lib/html.php', 'htmle', '');
cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', '');
cacti_fixture_source_function($root . '/lib/html_utility.php', 'form_selectable_cell', '');
cacti_fixture_source_function($root . '/lib/html_utility.php', 'form_selectable_ecell', '');
cacti_fixture_source_function($root . '/data_debug.php', 'debug_icon', '');
cacti_fixture_source_function($root . '/data_debug.php', 'debug_icon_valid_result', '');
cacti_fixture_source_function($root . '/data_debug.php', 'debug_view', '');

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/data_debug.php' && grv('action') === 'view') {
	header('Content-Type: text/html; charset=UTF-8');
	debug_view();

	return true;
}

if ($path === '/dsdebug_poller_bottom' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$result = dsdebug_poller_bottom();
	header('Content-Type: application/json; charset=UTF-8');
	print json_encode(['ok' => $result], JSON_THROW_ON_ERROR);

	return true;
}

if ($path === '/user_group_admin.php' && grv('action') === 'edit' && grv('tab') === 'permsg') {
	$groupId    = gfrv('id');
	$associated = grv('associated');
	$method     = isset($_GET['graph_auth_method']) ? (int) $_GET['graph_auth_method'] : 1;

	$GLOBALS['graph_auth_method'] = $method;

	$sql_where = 'WHERE (gtg.local_graph_id > 0)';

	$policies = db_fetch_assoc_prepared("SELECT uag.id, 'group' AS type, uag.name,
		uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates
		FROM user_auth_group AS uag
		WHERE uag.enabled = 'on'
		AND uag.id = ?",
		[$groupId]);

	if ($associated === 'false') {
		$sql_where = get_policy_where($method, $policies, $sql_where);
	}

	$details = get_policy_join_select($policies);
	$graphs  = db_fetch_assoc("SELECT gtg.local_graph_id, h.description,
		h.disabled, h.deleted, gt.name AS template_name,
		gtg.title_cache, gtg.width, gtg.height, gl.snmp_index, gl.snmp_query_id, {$details['sql_select']}
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id = gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		{$details['sql_join']}
		$sql_where
		ORDER BY gtg.title_cache
		LIMIT 0,30");

	header('Content-Type: text/html; charset=UTF-8');
	print "<table class='graphPerms'>\n";

	foreach ($graphs as $graph) {
		print "<tr data-graph-id='" . (int) $graph['local_graph_id'] . "'>";
		print '<td>' . htmle($graph['title_cache']) . '</td>';
		print '<td>' . get_permission_string($graph, $policies) . '</td>';
		print "</tr>\n";
	}

	print "</table>\n";

	return true;
}

http_response_code(404);
print 'Not Found';

return true;
