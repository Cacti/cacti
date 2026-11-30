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

namespace Cacti\Test\GroupPermsDataDebugHttp;

use PDO;

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Built-in PHP HTTP server router for end-to-end verification of data_debug.php
 * rendering, dsdebug_poller_bottom() state transitions, and the Graph Perms
 * query in user_group_admin.php against a real SQLite database.
 */

$root = dirname(__DIR__, 3);
$dbPath = getenv('CACTI_E2E_SQLITE_DB');
$rraPath = getenv('CACTI_E2E_RRA_PATH');

if ($dbPath === false || $dbPath === '' || $rraPath === false || $rraPath === '') {
	http_response_code(500);
	print 'Missing CACTI_E2E_SQLITE_DB or CACTI_E2E_RRA_PATH';

	exit;
}

$GLOBALS['config'] = array(
	'rra_path'        => $rraPath,
	'cacti_server_os' => 'unix'
);
$GLOBALS['graph_auth_method'] = 1;

class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return "nonce='e2e-test-nonce'";
	}
}

$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['db'] = $db;

function __(string $text) : string {
	$args = func_get_args();
	array_shift($args);

	return empty($args) ? $text : vsprintf($text, $args);
}

function __esc(string $text) : string {
	$args = func_get_args();

	return html_escape(call_user_func_array(__NAMESPACE__ . '\\__', $args));
}

function cacti_sizeof($value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_unserialize($value) {
	if (!is_string($value) || $value === '') {
		return array();
	}

	return unserialize($value, array('allowed_classes' => false));
}

function get_filter_request_var(string $name) : int {
	return isset($_GET[$name]) ? (int) $_GET[$name] : 0;
}

function get_request_var(string $name) : string {
	return isset($_GET[$name]) ? (string) $_GET[$name] : '';
}

function read_config_option(string $name) : string {
	if ($name === 'graph_auth_method') {
		return (string) $GLOBALS['graph_auth_method'];
	}

	if ($name === 'path_rrdtool') {
		return '/usr/bin/rrdtool';
	}

	return '';
}

function read_user_setting(string $name, $default = false) {
	return $default;
}

function db_table_exists(string $table) : bool {
	$stmt = $GLOBALS['db']->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
	$stmt->execute(array($table));

	return $stmt->fetchColumn() !== false;
}

function db_fetch_assoc(string $sql) : array {
	return $GLOBALS['db']->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_assoc_prepared(string $sql, array $params = array()) : array {
	$stmt = $GLOBALS['db']->prepare($sql);
	$stmt->execute(array_values($params));

	return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared(string $sql, array $params = array()) : array {
	$stmt = $GLOBALS['db']->prepare($sql);
	$stmt->execute(array_values($params));
	$row = $stmt->fetch(PDO::FETCH_ASSOC);

	return is_array($row) ? $row : array();
}

function db_execute_prepared(string $sql, array $params = array()) : bool {
	$stmt = $GLOBALS['db']->prepare($sql);

	return $stmt->execute(array_values($params));
}

function set_error_handler($callback) {
	if (is_string($callback) && function_exists(__NAMESPACE__ . '\\' . $callback)) {
		$callback = __NAMESPACE__ . '\\' . $callback;
	}

	return \set_error_handler($callback);
}

function dsdebug_error_handler($errno, $errmsg, $filename, $linenum, $vars = array()) : bool {
	return false;
}

function prepare_validate_result($value) : bool {
	return is_numeric($value) || (is_string($value) && $value !== '' && $value !== 'U');
}

function debug_process_status($id) : string {
	$status = db_fetch_row_prepared('SELECT done, issue FROM data_debug WHERE datasource = ?', array($id));

	if (cacti_sizeof($status) == 0) {
		return 'notset';
	}

	if ($status['issue'] === null) {
		return 'waiting';
	}

	if ((int) $status['done'] === 1) {
		return 'complete';
	}

	return 'analysis';
}

function get_data_source_title($id) : string {
	$row = db_fetch_row_prepared('SELECT name_cache FROM data_template_data WHERE local_data_id = ?', array($id));

	return isset($row['name_cache']) ? (string) $row['name_cache'] : 'Unknown Data Source';
}

function get_data_source_path($id, bool $expand) : string {
	$row = db_fetch_row_prepared('SELECT data_source_path FROM data_template_data WHERE local_data_id = ?', array($id));

	if (!isset($row['data_source_path'])) {
		return '';
	}

	return $expand
		? str_replace('<path_rra>', $GLOBALS['config']['rra_path'], $row['data_source_path'])
		: $row['data_source_path'];
}

function is_resource_writable(string $path) : bool {
	return is_writable($path);
}

function get_running_user() : string {
	return 'poller';
}

function rrdtool_function_info($id) : array {
	return array('last_update' => 2000);
}

function rrdtool_cacti_compare($id, array $rrdinfo) : array {
	return array();
}

function log_dsdebug_statistics(string $type, int $checks, int $issues) : void {
}

function cacti_log(string $message, bool $output = false, string $environ = 'SYSTEM') : void {
}

function html_start_box(string $title) : void {
	print "<div class='cactiTableTitle'>" . $title . "</div>\n<table>\n";
}

function html_header(array $columns) : void {
	print '<tr>';

	foreach ($columns as $column) {
		print '<th>' . html_escape((string) $column) . '</th>';
	}

	print "</tr>\n";
}

function html_end_box() : void {
	print "</table>\n";
}

function form_alternate_row($row_id = '') : void {
	print "<tr id='" . html_escape((string) $row_id) . "'>";
}

function form_end_row() : void {
	print "</tr>\n";
}

\cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html_utility.php', 'form_selectable_cell', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html_utility.php', 'form_selectable_ecell', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/dsdebug.php', 'dsdebug_format_value', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/dsdebug.php', 'dsdebug_repair_status', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/dsdebug.php', 'dsdebug_poller_bottom', __NAMESPACE__);
\cacti_fixture_source_function($root . '/data_debug.php', 'debug_icon', __NAMESPACE__);
\cacti_fixture_source_function($root . '/data_debug.php', 'debug_icon_valid_result', __NAMESPACE__);
\cacti_fixture_source_function($root . '/data_debug.php', 'debug_view', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'get_policy_join_select', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'get_policy_where', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'get_permission_string', __NAMESPACE__);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/data_debug.php' && get_request_var('action') === 'view') {
	header('Content-Type: text/html; charset=UTF-8');
	debug_view();

	return true;
}

if ($path === '/dsdebug_poller_bottom' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	dsdebug_poller_bottom();
	header('Content-Type: application/json; charset=UTF-8');
	print json_encode(array('ok' => true), JSON_THROW_ON_ERROR);

	return true;
}

if ($path === '/user_group_admin.php' && get_request_var('action') === 'edit' && get_request_var('tab') === 'permsg') {
	$groupId = get_filter_request_var('id');
	$associated = get_request_var('associated');
	$method = isset($_GET['graph_auth_method']) ? (int) $_GET['graph_auth_method'] : 1;
	$GLOBALS['graph_auth_method'] = $method;

	$sql_where = 'WHERE (gtg.local_graph_id > 0)';

	$policies = db_fetch_assoc_prepared("SELECT uag.id, 'group' AS type, uag.name,
		uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates
		FROM user_auth_group AS uag
		WHERE uag.enabled = 'on'
		AND uag.id = ?",
		array($groupId));

	if ($associated === 'false') {
		$sql_where = get_policy_where($method, $policies, $sql_where);
	}

	$details = get_policy_join_select($policies);
	$sql_select = cacti_sizeof($details) ? $details['sql_select'] : '';
	$sql_join = cacti_sizeof($details) ? $details['sql_join'] : '';

	$graphs = db_fetch_assoc("SELECT gtg.local_graph_id, h.description,
		h.disabled, h.deleted, gt.name AS template_name,
		gtg.title_cache, gtg.width, gtg.height, gl.snmp_index, gl.snmp_query_id, $sql_select
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id = gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		$sql_join
		$sql_where
		ORDER BY gtg.title_cache
		LIMIT 0,30");

	header('Content-Type: text/html; charset=UTF-8');
	print "<table class='graphPerms'>\n";

	foreach ($graphs as $graph) {
		print "<tr data-graph-id='" . (int) $graph['local_graph_id'] . "'>";
		print '<td>' . html_escape($graph['title_cache']) . '</td>';
		print '<td>' . get_permission_string($graph, $policies) . '</td>';
		print "</tr>\n";
	}

	print "</table>\n";

	return true;
}

http_response_code(404);
print 'Not Found';

return true;
