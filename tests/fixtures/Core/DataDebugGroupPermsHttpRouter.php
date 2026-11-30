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

namespace Cacti\Test\DataDebug;

use DataDebugSqliteRuntime;

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/DataDebugFixtureEnv.php';

/*
 * Built-in PHP HTTP server router for end-to-end verification of data_debug.php
 * rendering, dsdebug_poller_bottom() state transitions, and the Graph Perms
 * query in user_group_admin.php against a real SQLite database.
 */

$root    = dirname(__DIR__, 3);
$dbPath  = getenv('CACTI_E2E_SQLITE_DB');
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
$GLOBALS['cacti_test_nonce']  = "nonce='e2e-test-nonce'";

$db = DataDebugSqliteRuntime::open('sqlite:' . $dbPath);

function get_filter_request_var(string $name) : int {
	return isset($_GET[$name]) ? (int) $_GET[$name] : 0;
}

function get_request_var(string $name) : string {
	return isset($_GET[$name]) ? (string) $_GET[$name] : '';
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

	return (int) $status['done'] === 1 ? 'complete' : 'analysis';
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

\cacti_fixture_source_function($root . '/lib/html_utility.php', 'form_selectable_cell', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html_utility.php', 'form_selectable_ecell', __NAMESPACE__);
\cacti_fixture_source_function($root . '/data_debug.php', 'debug_icon', __NAMESPACE__);
\cacti_fixture_source_function($root . '/data_debug.php', 'debug_icon_valid_result', __NAMESPACE__);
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
	$groupId    = get_filter_request_var('id');
	$associated = get_request_var('associated');
	$method     = isset($_GET['graph_auth_method']) ? (int) $_GET['graph_auth_method'] : 1;
	$GLOBALS['graph_auth_method'] = $method;

	$sql_where = 'WHERE (gtg.local_graph_id > 0)';
	$policies  = DataDebugSqliteRuntime::fetchGroupPolicies($db, $groupId);

	if ($associated === 'false') {
		$sql_where = get_policy_where($method, $policies, $sql_where);
	}

	$details = get_policy_join_select($policies);
	$graphs  = DataDebugSqliteRuntime::fetchAll(
		DataDebugSqliteRuntime::buildGraphPermsSql($details, $sql_where),
		$db
	);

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
