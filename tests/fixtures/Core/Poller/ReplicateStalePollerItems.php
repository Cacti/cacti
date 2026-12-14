<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs replicate_out_stale_poller_items() against a disposable MariaDB server and prints the
 * poller items that stay on the data collector as JSON. */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 4);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';

function read_config_option($name, $force = false) { return ''; }
function cacti_log($message, $output = false, $facility = 'SYSTEM', $level = 2) {
	$GLOBALS['replicate_stale_log'][] = $message;
}

function cacti_debug_backtrace($entry = '', $html = false, $record = true, $limit = 0, $skip = 0) { return ''; }

foreach (array('cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey', 'cacti_has_control_chars') as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

cacti_fixture_source_function($root . '/lib/poller.php', 'replicate_out_stale_poller_items', '');

$config                 = array('is_web' => false);
$database_hostname      = getenv('PROCESS_DB_HOST');
$database_port          = getenv('PROCESS_DB_PORT') ?: '3306';
$database_default       = 'cacti_replicate_collector';
$database_total_queries = 0;

$pdo = new PDO("mysql:host=$database_hostname;port=$database_port;charset=utf8mb4", getenv('PROCESS_DB_USER') ?: 'root', getenv('PROCESS_DB_PASSWORD') ?: '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

/* the databases have fixed names, so one run waits for another one and replaces what a stopped run left */
if ($pdo->query("SELECT GET_LOCK('cacti_replicate_stale', 60)")->fetchColumn() != 1) {
	throw new RuntimeException('Another run uses the test databases.');
}

$pdo->exec('DROP DATABASE IF EXISTS cacti_replicate_collector');
$pdo->exec('DROP DATABASE IF EXISTS cacti_replicate_main');
$pdo->exec('CREATE DATABASE cacti_replicate_collector');
$pdo->exec('CREATE DATABASE cacti_replicate_main');

try {
	$table = "CREATE TABLE poller_item (local_data_id int unsigned NOT NULL, poller_id int unsigned NOT NULL DEFAULT 2, rrd_name varchar(19) NOT NULL DEFAULT '', last_updated timestamp NOT NULL DEFAULT current_timestamp(), PRIMARY KEY (local_data_id, rrd_name))";

	/* the default connection is the main server, $pdo is the collector */
	$main = new PDO("mysql:host=$database_hostname;port=$database_port;dbname=cacti_replicate_main;charset=utf8mb4", getenv('PROCESS_DB_USER') ?: 'root', getenv('PROCESS_DB_PASSWORD') ?: '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
	$main->exec($table);
	$main->exec("INSERT INTO poller_item (local_data_id, rrd_name) VALUES (1, 'in'), (2, 'value'), (4, '')");

	$database_sessions = array("$database_hostname:$database_port:$database_default" => $main);

	$pdo->exec('USE cacti_replicate_collector');
	$pdo->exec($table);
	$pdo->exec("INSERT INTO poller_item (local_data_id, rrd_name, last_updated) VALUES (1, 'in', '2026-01-01'), (1, 'out', '2026-01-01'), (2, 'Value', '2026-01-02'), (3, 'value', NOW()), (4, '', '2026-01-01')");
	$pdo->exec("INSERT INTO poller_item (local_data_id, rrd_name) SELECT 1000 + seq, 'old' FROM seq_1_to_1200");

	$results = array();
	$read    = $main->query('SELECT * FROM poller_item')->fetchAll(PDO::FETCH_ASSOC);

	/* saved on both servers after the items were read for the replication, and moved to another collector */
	foreach (array($main, $pdo) as $server) {
		$server->exec("INSERT INTO poller_item (local_data_id, rrd_name) VALUES (1, 'new'), (5, 'in'), (1600, 'Saved')");
	}

	$main->exec("INSERT INTO poller_item (local_data_id, poller_id, rrd_name) VALUES (3, 3, 'value')");

	foreach (array('failed read', 'failed check', 'kept') as $case) {
		$GLOBALS['replicate_stale_log'] = array();

		if ($case == 'failed check') {
			$main->exec('RENAME TABLE poller_item TO hidden');
		}

		replicate_out_stale_poller_items($pdo, $case == 'failed read' ? false : $read, 2);

		if ($case == 'failed check') {
			$main->exec('RENAME TABLE hidden TO poller_item');
		}

		$results[$case] = array(
			(int) $pdo->query('SELECT COUNT(*) FROM poller_item')->fetchColumn(),
			$pdo->query("SELECT GROUP_CONCAT(local_data_id, ':', rrd_name ORDER BY local_data_id, rrd_name) FROM poller_item WHERE local_data_id < 1000 OR rrd_name = 'Saved'")->fetchColumn(),
			cacti_sizeof($GLOBALS['replicate_stale_log']) > 0,
		);
	}

	print json_encode($results) . PHP_EOL;
} finally {
	$pdo->exec('DROP DATABASE cacti_replicate_collector');
	$pdo->exec('DROP DATABASE cacti_replicate_main');
}
