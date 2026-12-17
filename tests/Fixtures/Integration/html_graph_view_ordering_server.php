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

/*
 * Stand-alone HTTP server fixture served by `php -S` for
 * HtmlGraphViewOrderingE2eTest.
 *
 * Boots the real Cacti graph view stack (lib/html_graph.php, lib/auth.php,
 * lib/dsstats.php, lib/graphs.php, lib/database.php, lib/html_utility.php,
 * lib/html_validate.php) backed by an in-memory SQLite FakeMySQLPDO database
 * and dispatches incoming HTTP requests to html_graph_preview_view() or
 * html_graph_list_view().
 */

$root = realpath(__DIR__ . '/../../..');

if ($root === false) {
	http_response_code(500);
	print 'html_graph_view_ordering_server: cannot resolve Cacti base path';
	exit(1);
}

require_once $root . '/tests/bootstrap-unit.php';
require_once $root . '/lib/auth.php';
require_once $root . '/lib/dsstats.php';
require_once $root . '/lib/graphs.php';
require_once $root . '/lib/html_graph.php';
require_once __DIR__ . '/html_graph_view_ordering_db.php';

$dsstats_flag   = getenv('FIXTURE_DSSTATS_ENABLE');
$dsstats_enable = ($dsstats_flag === 'off' || $dsstats_flag === '') ? '' : 'on';

$db = html_graph_ordering_seed_db($dsstats_enable);
html_graph_ordering_wire_env($db);

// Seed $_CACTI_REQUEST from the incoming HTTP query string without altering
// any parameter so html_graph_preview_view() and html_graph_list_view()
// exercise their own gfrv(), html_graph_sql_limit(), and dsstats validators.
$GLOBALS['_CACTI_REQUEST'] = $_REQUEST;

header('Content-Type: text/html; charset=UTF-8');

$action = isset($_GET['action']) && is_scalar($_GET['action']) ? (string) $_GET['action'] : 'preview';

if ($action === 'list') {
	html_graph_list_view();
} else {
	html_graph_preview_view();
}

// Re-check host table integrity after the view finishes so SQLi payloads can
// be verified not to have mutated the database.
$GLOBALS['database_sessions'] = ['unittest:0:unittest' => $db];
$host_count                   = (int) db_fetch_cell('SELECT COUNT(*) FROM host');
print "\n<!-- host_count=" . $host_count . " -->\n";
