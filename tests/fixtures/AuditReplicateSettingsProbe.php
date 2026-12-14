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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Prints the names of the settings replicate_out() would push to a Remote
 * Data Collector, read from an in-memory settings table, for
 * AuditReplicationTest.  It runs in a process of its own so the suite keeps
 * its database connection.
 *
 * Usage: php AuditReplicateSettingsProbe.php <setting name>...
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 2);
// Credits replicate_out_settings() to the changed-line coverage gates when they run this probe
require_once $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_LIBRARY . '/poller.php';

$conn = new FakeMySQLPDO();
$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

$insert = $conn->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');

foreach (array_slice($argv, 1) as $name) {
	$insert->execute([$name, '1']);
}

$GLOBALS['database_sessions']["$database_hostname:$database_port:$database_default"] = $conn;

print json_encode(array_column(replicate_out_settings(), 'name'));
