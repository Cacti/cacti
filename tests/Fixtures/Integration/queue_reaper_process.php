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
 * Runs one lease reaper pass for QueueDatabaseTransportIntegrationTest and
 * prints what it released and dead-lettered. The test slows the reaper's
 * updates with a trigger so its row locks stay held while it acknowledges
 * other deliveries. Usage: php queue_reaper_process.php
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';

defined('IN_CACTI_INSTALL') || define('IN_CACTI_INSTALL', true);

require_once dirname(__DIR__, 3) . '/lib/functions.php';

defined('POLLER_VERBOSITY_DEBUG') || define('POLLER_VERBOSITY_DEBUG', 5);

require_once dirname(__DIR__, 3) . '/lib/database.php';
require_once dirname(__DIR__, 3) . '/lib/plugins.php';
require_once dirname(__DIR__, 3) . '/lib/api_queue.php';

$dsn    = (string) getenv('CACTI_QUEUE_TEST_DSN');

preg_match('/host=([^;]+)/', $dsn, $host_match);
preg_match('/port=([^;]+)/', $dsn, $port_match);
preg_match('/dbname=([^;]+)/', $dsn, $database_match);

$host     = $host_match[1] ?? '127.0.0.1';
$port     = $port_match[1] ?? '3306';
$database = $database_match[1] ?? 'cacti_queue_test';
$db       = new PDO($dsn, (string) (getenv('CACTI_QUEUE_TEST_USER') ?: 'root'), (string) (getenv('CACTI_QUEUE_TEST_PASSWORD') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$GLOBALS['database_hostname']                          = $host;
$GLOBALS['database_port']                              = $port;
$GLOBALS['database_default']                           = $database;
$GLOBALS['database_sessions']["$host:$port:$database"] = $db;
$GLOBALS['config']                                     = ['DEBUG_SQL_CONNECT' => false, 'DEBUG_SQL_CMD' => false];
$GLOBALS['database_total_queries']                     = 0;
$GLOBALS['database_log']                               = false;
$GLOBALS['error_logged']                               = [];
$GLOBALS['affected_rows']                              = [];
$GLOBALS['database_details']                           = [];
$GLOBALS['cacti_queue_config_reader']                  = static fn (string $name) : string => '';
$GLOBALS['cacti_queue_test_log']                       = [];
$GLOBALS['cacti_queue_log_writer']                     = static function (string $message) : void {
	$GLOBALS['cacti_queue_test_log'][] = $message;
};

print json_encode((new CactiDatabaseQueueTransport('reports', 60))->reapExpired()) . PHP_EOL;
