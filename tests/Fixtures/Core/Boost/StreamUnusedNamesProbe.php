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
 * Resolves the unused data source names the bulk Boost drain skips, against
 * an in-memory database, in its own process: the lookup caches its result for
 * the life of the process.  Prints the names by local_data_id.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/CactiStubs.php';
require_once $root . '/tests/Helpers/UnitStubs.php';
require_once $root . '/include/global_path.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/database.php';
require_once $root . '/lib/functions.php';
require_once $root . '/lib/poller.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';

$conn = new FakeMySQLPDO();
$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
$conn->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, type_id INTEGER)');
$conn->exec('CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, input_output TEXT, update_rra TEXT)');
$conn->exec('CREATE TABLE data_template_data (local_data_id INTEGER, data_input_id INTEGER)');
$conn->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, snmp_query_id INTEGER)');
$conn->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_template_id INTEGER, data_source_name TEXT)');
$conn->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, task_item_id INTEGER)');

// 21 is a templated Stream data source and 22 a Stream Data Query one, each with one field left off its graphs;
// 23 is a non templated Stream data source, which keeps every field
$conn->prepare('INSERT INTO data_input (id, type_id) VALUES (7, ?), (8, ?)')->execute([DATA_INPUT_TYPE_STREAM, DATA_INPUT_TYPE_STREAM_QUERY]);
$conn->exec('INSERT INTO data_local (id, snmp_query_id) VALUES (21, 0), (22, 5), (23, 0)');
$conn->exec('INSERT INTO data_template_data (local_data_id, data_input_id) VALUES (21, 7), (22, 8), (23, 7)');
$conn->exec("INSERT INTO data_template_rrd (id, local_data_id, data_template_id, data_source_name) VALUES
	(1, 21, 4, 'used'), (2, 21, 4, 'spare'), (3, 22, 6, 'rx'), (4, 22, 6, 'drops'), (5, 23, 0, 'value'), (6, 23, 0, 'other')");
$conn->exec('INSERT INTO graph_templates_item (id, task_item_id) VALUES (1, 1), (2, 3), (3, 5)');

$database_hostname = 'unused_probe_host';
$database_port     = '0';
$database_default  = 'unused_probe_db';

$GLOBALS['database_sessions']["$database_hostname:$database_port:$database_default"] = $conn;

$cache = [];

print json_encode([
	'21' => poller_get_unused_data_source_names(21, $cache),
	'22' => poller_get_unused_data_source_names(22, $cache),
	'23' => poller_get_unused_data_source_names(23, $cache),
]);
