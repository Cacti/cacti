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
 * An install or upgrade process loads include/global.php, which asks whether
 * the Audit Log schema exists, before the upgrade creates audit_log.  Runs
 * that sequence against an in-memory database for Upgrade130AuditTest, in a
 * process of its own because db_table_exists() keeps its answers for the
 * process.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';

$conn = new FakeMySQLPDO();
$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

$GLOBALS['database_sessions']["$database_hostname:$database_port:$database_default"] = $conn;

// What the installer process sees as include/global.php loads
$before = audit_event_schema_ready();

// The upgrade then creates the table
$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, request_status TEXT, syslog_status TEXT)');

print json_encode([
	'before' => $before,
	'core'   => db_table_exists('audit_log'),
	'after'  => audit_event_schema_ready(),
]);
