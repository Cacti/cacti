<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// Requires a disposable MariaDB server and permission to create databases.
if (PHP_SAPI !== 'cli') {
	exit;
}
$root = dirname(__DIR__, 4);
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';
require $root . '/lib/poller.php';

function read_config_option($name, $force = false) { return ''; }
function cacti_log($message, $output = false, $facility = 'SYSTEM', $level = 2) {
	$GLOBALS['logged'][] = $message;
}
function cacti_debug_backtrace($message, $output = false, $log = true, $level = 0, $skip = 0) {
	throw new RuntimeException('Unexpected SQL failure');
}
foreach (['cacti_sizeof', 'cacti_count', 'clean_up_lines', 'array_rekey'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}
function check($condition, $message) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
	$GLOBALS['passed']++;
}
function table_state($pdo) {
	return [
		'engine' => $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'processes'")->fetchColumn(),
		'unique' => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'processes' AND INDEX_NAME = 'task' AND NON_UNIQUE = 0")->fetchColumn(),
	];
}
// A pid that existed a moment ago and has exited.
function exited_pid() {
	$process = proc_open([PHP_BINARY, '-r', 'exit(0);'], [], $pipes);
	$pid     = proc_get_status($process)['pid'];
	proc_close($process);

	return $pid;
}

$passed = 0;
$logged = [];
$config = ['is_web' => false];
$database_hostname = getenv('PROCESS_DB_HOST') ?: '127.0.0.1';
$database_port = getenv('PROCESS_DB_PORT') ?: '3306';
$database_total_queries = 0;
$dsn = "mysql:host=$database_hostname;port=$database_port;charset=utf8mb4";
$pdo = new PDO($dsn, getenv('PROCESS_DB_USER') ?: 'root', getenv('PROCESS_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

if (($argv[1] ?? '') === 'worker') {
	// Register one task at an agreed moment, report the outcome, and stay alive so the row
	// keeps naming a running process while the other workers try.
	// The parent reads one line from stdout; keep PHP notices off it.
	ini_set('display_errors', 'stderr');
	$database_default = $argv[2];
	$pdo->exec("USE `$database_default`");
	$database_sessions = ["$database_hostname:$database_port:$database_default" => $pdo];
	time_sleep_until((float) $argv[3]);
	echo register_process_start('test', 'together', 7, 300) ? '1' : '0', "\n";
	flush();
	fgets(STDIN);
	exit(0);
}

$database_default = 'cacti_registry_' . bin2hex(random_bytes(8));
db_execute_prepared("CREATE DATABASE `$database_default`", [], true, $pdo);
db_execute_prepared("USE `$database_default`", [], true, $pdo);
$database_sessions = ["$database_hostname:$database_port:$database_default" => $pdo];
$workers = [];

try {
	// The table as every existing install has it: in memory, keyed on the pid.
	$pdo->exec("CREATE TABLE `processes` (
		`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		`pid` int(10) unsigned NOT NULL DEFAULT 0,
		`tasktype` varchar(20) NOT NULL DEFAULT '',
		`taskname` varchar(40) NOT NULL DEFAULT '',
		`taskid` int(10) unsigned NOT NULL DEFAULT 0,
		`timeout` int(10) unsigned DEFAULT 300,
		`started` timestamp NOT NULL DEFAULT current_timestamp(),
		`last_update` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
		PRIMARY KEY (`pid`,`tasktype`,`taskname`,`taskid`),
		KEY `tasktype` (`tasktype`),
		KEY `id` (`id`)
	) ENGINE=MEMORY");

	// The legacy table has the columns this branch ships; only the engine and the keys change.
	preg_match('/CREATE TABLE `?processes`? \(.*?;\n/s', file_get_contents($root . '/cacti.sql'), $shipped);
	preg_match_all('/^\s*`(\w+)`\s/m', $shipped[0] ?? '', $shipped_columns);
	$legacy_columns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'processes' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
	check($legacy_columns === $shipped_columns[1], 'The legacy table columns differ from cacti.sql: ' . implode(', ', $legacy_columns));

	// Two rows for one task, which the old key allowed, and one unrelated row.
	$gone_first  = exited_pid();
	$gone_second = exited_pid();
	$pdo->exec("INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update) VALUES
		('test', 'duplicated', 1, $gone_first, 300, NOW(), NOW()),
		('test', 'duplicated', 1, $gone_second, 300, NOW(), NOW()),
		('test', 'other', 2, $gone_first, 300, NOW(), NOW())");

	check(register_process_start('test', 'first', 3, 300) === true, 'Registration on a legacy table failed');
	$state = table_state($pdo);
	check($state['engine'] === 'InnoDB', 'Registration did not convert the table to InnoDB');
	check($state['unique'] === 3, 'Registration did not add the unique task key');
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'duplicated'")->fetchColumn() === 1, 'Duplicate task rows were not reduced to one');
	check((int) $pdo->query("SELECT pid FROM processes WHERE taskname = 'duplicated'")->fetchColumn() === $gone_second, 'The newest duplicate was not the one kept');
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname IN ('other', 'first')")->fetchColumn() === 2, 'Conversion lost unrelated rows');

	// A second process cannot insert a row for a task that is held.
	check(register_process('test', 'first', 3, getmypid() + 1, 300) === false, 'A second row was accepted for a held task');
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'first'")->fetchColumn() === 1, 'The held task has more than one row');
	check(register_process_start('test', 'first', 3, 300) === false, 'A running holder was displaced');

	// A holder that exited without unregistering is replaced.
	check(register_process_start('test', 'duplicated', 1, 300) === true, 'An exited holder was not replaced');
	check((int) $pdo->query("SELECT pid FROM processes WHERE taskname = 'duplicated'")->fetchColumn() === getmypid(), 'The replacement row does not name this process');

	// A running process started from a different script than the one that prunes, as a Boost or
	// plugin process is when poller_maintenance.php runs.
	$other_script = tempnam(sys_get_temp_dir(), 'cacti_registry_') . '.php';
	file_put_contents($other_script, '<?php sleep(60);');
	$other = proc_open([PHP_BINARY, $other_script], [], $other_pipes);
	$other_pid = proc_get_status($other)['pid'];
	$pdo->exec("INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update) VALUES ('test', 'elsewhere', 4, $other_pid, 300, NOW(), NOW())");

	// Rows for processes that are gone are removed; rows for running processes stay.
	check(cacti_process_registry_prune() === 1, 'Prune did not remove exactly the one dead row');
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'elsewhere'")->fetchColumn() === 1, 'Prune removed the row of a running process started from another script');
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'other'")->fetchColumn() === 0, 'The dead row survived the prune');
	check((int) $pdo->query('SELECT COUNT(*) FROM processes WHERE pid = ' . getmypid())->fetchColumn() === 2, 'Prune removed a row for a running process');

	// Processes that register one task at the same instant: exactly one may start.
	$start = microtime(true) + 1.5;
	for ($i = 0; $i < 8; $i++) {
		$process = proc_open([PHP_BINARY, __FILE__, 'worker', $database_default, (string) $start], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$workers[] = [$process, $pipes];
	}
	$winners = 0;
	foreach ($workers as $worker) {
		$winners += (int) trim((string) fgets($worker[1][1]));
	}
	check($winners === 1, "Expected one of eight simultaneous registrations to succeed, got $winners");
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'together'")->fetchColumn() === 1, 'Simultaneous registration left more than one row');

	// A fresh install starts with the converted shape.
	$schema = file_get_contents($root . '/cacti.sql');
	check((bool) preg_match('/CREATE TABLE `?processes`? \(.*?;\n/s', $schema, $match), 'Missing fresh-install DDL');
	$pdo->exec('DROP TABLE processes');
	$pdo->exec($match[0]);
	$state = table_state($pdo);
	check($state['engine'] === 'InnoDB' && $state['unique'] === 3, 'Fresh install is not InnoDB with the unique task key');
} finally {
	if (isset($other) && is_resource($other)) {
		proc_terminate($other);
		proc_close($other);
	}
	if (isset($other_script)) {
		@unlink($other_script);
		@unlink(substr($other_script, 0, -4));
	}
	foreach ($workers as $worker) {
		foreach ($worker[1] as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}
		proc_terminate($worker[0]);
		proc_close($worker[0]);
	}
	db_execute_prepared("DROP DATABASE `$database_default`");
}
echo json_encode(['passed' => $passed]), "\n";
