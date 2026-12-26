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
 * Runs the 1.3.0 HTTP data input step against an in-memory database for
 * Upgrade130HttpDataInputTest.
 *
 * Usage: php Upgrade130HttpDataInputProbe.php fresh|earlier|edited
 *   fresh   no HTTP method yet
 *   earlier the method exists with the Timeout regexp an earlier build stored
 *   edited  the method exists with a Timeout regexp an administrator changed
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

define('IN_CACTI_INSTALL', true);

$root = dirname(__DIR__, 3);
require $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_BASE . '/install/functions.php';
require_once CACTI_PATH_BASE . '/install/upgrades/1_3_0.php';

$conn = new FakeMySQLPDO();
// db_install_execute() reads its log settings
$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
// SQLite has no DUAL; a one-row table answers the same SELECT ... FROM DUAL
$conn->exec('CREATE TABLE DUAL (x INTEGER)');
$conn->exec('INSERT INTO DUAL VALUES (1)');
$conn->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, input_string TEXT, type_id INTEGER)');
$conn->exec('CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, hash TEXT, data_input_id INTEGER, name TEXT, data_name TEXT, input_output TEXT, update_rra TEXT, sequence INTEGER, type_code TEXT, regexp_match TEXT, allow_nulls TEXT)');

$scenario = $argv[1] ?? 'fresh';

if ($scenario !== 'fresh') {
	$regexp = $scenario === 'earlier' ? '^(|[0-9]+[.]?[0-9]*|[.][0-9]+)$' : '^(|[1-9])$';

	$conn->exec("INSERT INTO data_input VALUES (13, '5d4a0c2b7f8e41a69b3c1e07d2f6a8b4', 'Get HTTP JSON Data', '', " . DATA_INPUT_TYPE_HTTP . ')');
	$conn->prepare("INSERT INTO data_input_fields VALUES (50, 'c0375ea5153e802f09700bb54cce49b5', 13, 'Timeout (seconds)', 'timeout', 'in', '', 4, 'http_timeout', ?, 'on')")->execute([$regexp]);
}

$GLOBALS['database_sessions']["$database_hostname:$database_port:$database_default"] = $conn;

ob_start();
upgrade_http_data_input();
upgrade_http_data_input();
ob_end_clean();

print json_encode([
	'methods' => (int) $conn->query('SELECT COUNT(*) FROM data_input')->fetchColumn(),
	'fields'  => $conn->query('SELECT type_code, regexp_match FROM data_input_fields ORDER BY sequence')->fetchAll(PDO::FETCH_KEY_PAIR),
], JSON_THROW_ON_ERROR);
