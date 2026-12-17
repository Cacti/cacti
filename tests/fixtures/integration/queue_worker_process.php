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
 * One queue worker process for QueueDatabaseTransportIntegrationTest. It
 * drains the 'reports' queue with CactiQueueWorker, reaping on every poll,
 * records each handled message in queue_test_handled, and prints a JSON
 * summary. Usage: php queue_worker_process.php <worker-number>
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
$worker = (int) ($argv[1] ?? 0);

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

$handled = 0;
$record  = $db->prepare('INSERT INTO queue_test_handled (n, worker) VALUES (?, ?)');

api_queue_register_handler('reports.generate', static function (CactiQueueMessage $message) use ($record, $worker, &$handled) : void {
	$record->execute([(int) $message->payload()['n'], $worker]);
	$handled++;
});

$transport = new CactiDatabaseQueueTransport('reports', 300);
$consumer  = new CactiQueueWorker(new CactiQueueReceiver('reports', $transport), null, 0);
$remaining = $db->prepare("SELECT COUNT(*) FROM queue_messages WHERE queue_name = 'reports' AND status IN ('pending', 'reserved')");
$deadline  = time() + 120;

do {
	$consumer->run(true);
	$remaining->execute();
	$left = (int) $remaining->fetchColumn();
} while ($left > 0 && time() < $deadline);

print json_encode(['worker' => $worker, 'handled' => $handled, 'left' => $left, 'failed' => $consumer->failed(), 'log' => $GLOBALS['cacti_queue_test_log']]) . PHP_EOL;
