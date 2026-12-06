<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* timeout_kill_registered_processes() against a real processes table: the row age comes from
 * the registered_age column the sweep computes in SQL. Needs Linux procfs and a disposable
 * MariaDB or MySQL server with permission to create databases. */
if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 4);
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';
require $root . '/lib/poller.php';

/* lib/functions.php defines these when pcntl is missing */
defined('SIGTERM') || define('SIGTERM', 15);

/* only what the sweep and lib/database.php reach, from lib/functions.php or as stand-ins */
foreach (['cacti_sizeof', 'cacti_count', 'clean_up_lines', 'cacti_object_hash'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

function read_config_option($name, $force = false) {
	return '';
}

function cacti_log($message, $output = false, $facility = 'SYSTEM', $level = 2) {
	$GLOBALS['log'][] = $message;
}

function cacti_debug_backtrace($message, $output = false, $log = true, $level = 0, $skip = 0) {
	throw new RuntimeException('Unexpected SQL failure: ' . $message);
}

/** Count a passed check, or stop the fixture with $message. */
function check($condition, $message) {
	$condition || throw new RuntimeException($message);

	$GLOBALS['passed']++;
}

/** Start a PHP child that sleeps, and give it time to exec. */
function start_child($seconds) {
	$child = proc_open([PHP_BINARY, '-r', 'sleep(30);'], [], $pipes);
	$pid   = proc_get_status($child)['pid'];

	usleep((int) ($seconds * 1000000));

	return [$child, $pid];
}

/** Whether the child ended by SIGTERM within two seconds; the child is stopped either way. */
function child_terminated($child) {
	$terminated = false;

	for ($i = 0; $i < 40; $i++) {
		$status = proc_get_status($child);

		if (!$status['running']) {
			$terminated = $status['signaled'] && $status['termsig'] === SIGTERM;

			break;
		}

		usleep(50000);
	}

	proc_terminate($child, 9);
	proc_close($child);

	return $terminated;
}

$passed = 0;
$log    = [];
$config = ['is_web' => false];

$database_hostname = getenv('PROCESS_DB_HOST') ?: '127.0.0.1';
$database_port     = getenv('PROCESS_DB_PORT') ?: '3306';
$database_default  = 'cacti_process_age_' . bin2hex(random_bytes(8));
$database_total_queries = 0;

$dsn = "mysql:host=$database_hostname;port=$database_port;charset=utf8mb4";
$pdo = new PDO($dsn, getenv('PROCESS_DB_USER') ?: 'root', getenv('PROCESS_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

db_execute_prepared("CREATE DATABASE `$database_default`", [], true, $pdo);
db_execute_prepared("USE `$database_default`", [], true, $pdo);
$database_sessions = ["$database_hostname:$database_port:$database_default" => $pdo];
$children          = [];

try {
	$schema = file_get_contents($root . '/cacti.sql');
	check((bool) preg_match('/CREATE TABLE `?processes`? \(.*?;\n/s', $schema, $match), 'Missing fresh-install DDL');
	$pdo->exec("SET SESSION sql_mode = ''");
	$pdo->exec($match[0]);

	$register = $pdo->prepare("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started)
		VALUES (?, 'test', ?, 1, ?, NOW() - INTERVAL ? SECOND)");
	$remaining = $pdo->prepare("SELECT COUNT(*) FROM processes WHERE taskname = ?");

	/* a PHP task that registered a second after it started, and whose timeout has passed */
	[$child, $pid] = start_child(2.5);
	$children[]    = $child;
	$register->execute([$pid, 'registrant', 0, 1]);
	timeout_kill_registered_processes('test', 'registrant');
	check(child_terminated($child), 'The registering task was not ended');
	$remaining->execute(['registrant']);
	check((int) $remaining->fetchColumn() === 0, 'The registrant row was not retired');

	/* a row written an hour ago whose pid now names a PHP process that started a moment ago */
	[$child, $pid] = start_child(0.3);
	$children[]    = $child;
	$register->execute([$pid, 'reused', 300, 3600]);
	timeout_kill_registered_processes('test', 'reused');
	check(!child_terminated($child), 'A process younger than its row was ended');
	$remaining->execute(['reused']);
	check((int) $remaining->fetchColumn() === 0, 'The row of a reused pid was not retired');

	/* a row whose timeout has not passed is left alone */
	[$child, $pid] = start_child(0.3);
	$children[]    = $child;
	$register->execute([$pid, 'current', 300, 10]);
	timeout_kill_registered_processes('test', 'current');
	check(!child_terminated($child), 'A task within its timeout was ended');
	$remaining->execute(['current']);
	check((int) $remaining->fetchColumn() === 1, 'A row within its timeout was retired');
} finally {
	foreach ($children as $child) {
		if (is_resource($child)) {
			proc_terminate($child, 9);
			proc_close($child);
		}
	}

	db_execute_prepared("DROP DATABASE `$database_default`");
}

echo json_encode(['passed' => $passed]), "\n";
