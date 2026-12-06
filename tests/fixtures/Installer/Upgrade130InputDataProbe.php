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
 * Runs the 1.3.0 input data cleanup against an in-memory database for
 * Upgrade130InputDataTest.  Upgrades run as the installer, which keeps
 * db_table_exists() from caching a table a scenario drops; IN_CACTI_INSTALL
 * cannot be undefined, so it is defined in this process and not in the suite.
 *
 * Usage: php Upgrade130InputDataProbe.php cleanup|no_tables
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
$conn->exec('CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, data_name TEXT)');
$conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_input_id INTEGER)');
$conn->exec('CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT, PRIMARY KEY (data_input_field_id, data_template_data_id))');

// Get SNMP Data (2) owns fields 1 to 3; a script method (5) owns field 20; Stream Data (7) owns field 30
$conn->exec("INSERT INTO data_input_fields VALUES (1, 2, 'management_ip'), (2, 2, 'snmp_community'), (3, 2, 'snmp_username'), (20, 5, 'device'), (30, 7, 'provider')");
$conn->exec('INSERT INTO data_template_data VALUES (4, 0, 7), (10, 0, 2), (11, 3, 2), (12, 4, 5)');
$conn->exec("INSERT INTO data_input_data VALUES
	(1, 68, '', ''),
	(2, 68, '', ''),
	(1, 4, '', ''),
	(2, 4, '', ''),
	(30, 4, 'on', 'telegraf'),
	(1, 10, 'on', ''),
	(2, 10, 'on', ''),
	(1, 11, '', '10.0.0.1'),
	(2, 11, '', 'public'),
	(20, 12, '', 'eth0'),
	(20, 99, '', 'gone')");

$GLOBALS['database_sessions']["$database_hostname:$database_port:$database_default"] = $conn;

if (($argv[1] ?? 'cleanup') === 'no_tables') {
	$conn->exec('DROP TABLE data_template_data');
}

// Statement coverage of the upgrade alone, unless a prepended collector already measures this
// process: covering the whole unit bootstrap would exhaust the memory limit
$coverage = getenv('CACTI_COVERAGE_FILE');
$measured = $coverage !== false && $coverage !== '' && function_exists('xdebug_start_code_coverage') && !xdebug_code_coverage_started();

if ($measured) {
	xdebug_start_code_coverage();
}

ob_start();
upgrade_input_data_1_3_0();
ob_end_clean();

if ($measured) {
	$files = array_flip([realpath(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php'), realpath(CACTI_PATH_BASE . '/install/functions.php')]);
	$lines = array_intersect_key(xdebug_get_code_coverage(), $files);

	xdebug_stop_code_coverage();

	file_put_contents($coverage, json_encode(array_map(function ($hits) {
		return ['lines' => $hits];
	}, $lines), JSON_THROW_ON_ERROR));
}

print json_encode([
	'kept' => $conn->query('SELECT data_template_data_id || ":" || data_input_field_id FROM data_input_data ORDER BY data_template_data_id, data_input_field_id')->fetchAll(PDO::FETCH_COLUMN),
]);
