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
require $root . '/tests/Helpers/RequestCoverage.php';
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
// The installer's drop, without its upgrade log.
function db_install_drop_table($table) {
	return db_execute("DROP TABLE `$table`") ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
}
foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey', 'cacti_has_control_chars'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}
foreach (['upgrade_1_2_32_boost_work_table', 'upgrade_1_2_32_boost_work_table_current', 'upgrade_1_2_32_column_default'] as $function) {
	cacti_fixture_source_function($root . '/install/upgrades/1_2_32.php', $function, '');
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
		'hostname' => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'processes' AND COLUMN_NAME = 'hostname'")->fetchColumn(),
	];
}
// Run a fixed statement with its values bound, so no value is written into the SQL.
function run($pdo, $sql, $params = []) {
	$statement = $pdo->prepare($sql);
	$statement->execute($params);

	return $statement;
}
function cell($pdo, $sql, $params = []) {
	return run($pdo, $sql, $params)->fetchColumn();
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

	// Two rows for one task, which the old key allowed, and one unrelated row, all of which a
	// node of a cluster holds only in its own memory.
	$gone_first  = exited_pid();
	$gone_second = exited_pid();
	run($pdo, "INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update) VALUES
		('test', 'duplicated', 1, ?, 300, NOW(), NOW()),
		('test', 'duplicated', 1, ?, 300, NOW(), NOW()),
		('test', 'other', 2, ?, 300, NOW(), NOW())", [$gone_first, $gone_second, $gone_first]);

	// The table has no hostname column yet; the answer is read again once it does.
	check(cacti_process_registry_has_hostname() === false, 'A legacy table was read as having the hostname column');

	// A Boost run of the release upgraded from is in progress. Its master waits for its children by
	// counting their rows, and the children read the work table the master filled for them.
	$pdo->exec("CREATE TABLE `poller_output_boost_local_data_ids` (
		`local_data_id` int(10) unsigned NOT NULL DEFAULT 0,
		`process_handler` int(10) unsigned DEFAULT 0,
		PRIMARY KEY (`local_data_id`),
		KEY `process_handler` (`process_handler`)
	) ENGINE=MEMORY");
	$pdo->exec('INSERT INTO poller_output_boost_local_data_ids (local_data_id, process_handler) VALUES (1, 1), (2, 2)');
	run($pdo, "INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update) VALUES
		('boost', 'master', 1, ?, 3600, NOW(), NOW()),
		('boost', 'child', 1, ?, 3600, NOW(), NOW()),
		('boost', 'child', 2, ?, 3600, NOW(), NOW())", [$gone_first, $gone_first, $gone_first]);
	$boost_children = "SELECT COUNT(*) FROM processes WHERE tasktype = 'boost' AND taskname = 'child'";

	// The upgrade of the new release, like its first poller run, registers itself.
	check(register_process_start('install', 'master', 0, 86400) === true, 'Registration during a Boost run of the previous release failed');
	check(table_state($pdo)['engine'] === 'MEMORY', 'The registry was replaced while a Boost run of the previous release was registered');
	check((int) cell($pdo, $boost_children) === 2, 'The Boost master of the previous release no longer counts its running children');
	check((int) cell($pdo, "SELECT COUNT(*) FROM processes WHERE tasktype = 'install' AND pid = ?", [getmypid()]) === 1, 'The registration made during the Boost run is missing');
	check(in_array('NOTE: Boost is running, the process registry table is converted once its run has ended', $logged, true), 'The deferred conversion was not logged');

	// The 1.2.32 upgrade step leaves the work table to the running children.
	upgrade_1_2_32_boost_work_table();
	check((int) cell($pdo, 'SELECT COUNT(*) FROM poller_output_boost_local_data_ids') === 2, 'The upgrade rebuilt the Boost work table under the running children');
	check(in_array('NOTE: Boost is running, its next run recreates poller_output_boost_local_data_ids', $logged, true), 'The upgrade did not see the Boost run');
	unregister_process('install', 'master', 0);
	check((int) cell($pdo, "SELECT COUNT(*) FROM processes WHERE tasktype = 'install'") === 0, 'A registration made during the Boost run was not released');

	// The children end, and the master dies without unregistering. Its row would hold the conversion
	// back until it timed out, but the next Boost master takes its place, and the table is kept
	// under that master too until it unregisters.
	$pdo->exec("DELETE FROM processes WHERE tasktype = 'boost' AND taskname = 'child'");
	check(register_process_start('boost', 'master', 1, 3600) === true, 'A Boost master could not take the place of one that is gone');
	check((int) cell($pdo, "SELECT pid FROM processes WHERE tasktype = 'boost'") === getmypid(), 'The Boost registration does not name the new master');
	check(cacti_process_registry_ensure_table() === false && table_state($pdo)['engine'] === 'MEMORY', 'The registry was replaced under a registered Boost master');
	unregister_process('boost', 'master', 1, getmypid());

	// A child that died without unregistering has timed out, so its row does not hold the
	// conversion back.
	run($pdo, "INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update) VALUES
		('boost', 'child', 3, ?, 300, NOW() - INTERVAL 1000 SECOND, NOW())", [$gone_first]);
	check(register_process_start('test', 'first', 3, 300) === true, 'Registration on a legacy table failed');
	$state = table_state($pdo);
	check($state['engine'] === 'InnoDB', 'Registration did not convert the table to InnoDB');
	check($state['unique'] === 3, 'Registration did not add the unique task key');
	// On a cluster each node holds its own MEMORY rows, so the replicated table starts empty.
	check((int) $pdo->query('SELECT COUNT(*) FROM processes')->fetchColumn() === 1, 'Conversion carried MEMORY rows into the InnoDB table');
	check((int) cell($pdo, "SELECT COUNT(*) FROM processes WHERE taskname = 'first' AND pid = ?", [getmypid()]) === 1, 'The registration made after the conversion is missing');
	check((int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME IN ('processes_new', 'processes_old')")->fetchColumn() === 0, 'The conversion left a swap table behind');
	check($state['hostname'] === 1, 'Registration did not add the hostname column');
	check(cacti_process_registry_has_hostname() === true, 'The hostname column added by the conversion was not seen');
	check($pdo->query("SELECT hostname FROM processes WHERE taskname = 'first'")->fetchColumn() === cacti_process_registry_hostname(), 'The registration does not name this host');

	// Rows for processes that exited without unregistering, registered by this host.
	$local = cacti_process_registry_hostname();
	run($pdo, "INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update, hostname) VALUES
		('test', 'duplicated', 1, ?, 300, NOW(), NOW(), ?),
		('test', 'other', 2, ?, 300, NOW(), NOW(), ?)", [$gone_second, $local, $gone_first, $local]);

	// Rows registered by another host that shares the database, whose pids mean nothing here, and
	// rows from before the hostname column existed, one of which has timed out.
	run($pdo, "INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update, hostname) VALUES
		('test', 'remote', 5, ?, 300, NOW(), NOW(), 'other-host.invalid'),
		('test', 'remote_expired', 6, ?, 300, NOW() - INTERVAL 1000 SECOND, NOW(), 'other-host.invalid'),
		('test', 'legacy', 7, ?, 300, NOW(), NOW(), ''),
		('test', 'legacy_expired', 8, ?, 300, NOW() - INTERVAL 1000 SECOND, NOW(), '')", [$gone_first, $gone_first, $gone_second, $gone_second]);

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
	run($pdo, "INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update, hostname) VALUES ('test', 'elsewhere', 4, ?, 300, NOW(), NOW(), ?)", [$other_pid, $local]);

	// Rows for processes that are gone are removed, and so is the timed-out row without a host,
	// whose pid is not tested; rows for running processes stay.
	check(cacti_process_registry_prune() === 2, 'Prune did not remove exactly the dead row and the timed-out row without a host');
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'legacy_expired'")->fetchColumn() === 0, 'The timed-out row without a host survived the prune');
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'elsewhere'")->fetchColumn() === 1, 'Prune removed the row of a running process started from another script');
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'other'")->fetchColumn() === 0, 'The dead row survived the prune');
	check((int) cell($pdo, 'SELECT COUNT(*) FROM processes WHERE pid = ?', [getmypid()]) === 2, 'Prune removed a row for a running process');
	// Another host's rows, and rows without a host, are left to their timeout.
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname IN ('remote', 'remote_expired', 'legacy')")->fetchColumn() === 3, 'Prune judged a row this host did not register');

	// Another host's registration holds its task until it times out, and is not released from here.
	check(register_process_start('test', 'remote', 5, 300) === false, 'A task held by another host was taken over before its timeout');
	$remote = run($pdo, "SELECT * FROM processes WHERE taskname = 'remote'")->fetch(PDO::FETCH_ASSOC);
	check(cacti_process_registry_row_held($remote) === true, 'A registration another host still holds was not held');
	unregister_process('test', 'remote', 5);
	check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'remote' AND hostname = 'other-host.invalid'")->fetchColumn() === 1, 'This host released another host\'s registration');
	check(register_process_start('test', 'remote_expired', 6, 300) === true, 'A timed-out registration from another host was not retired');
	check($pdo->query("SELECT hostname FROM processes WHERE taskname = 'remote_expired'")->fetchColumn() === cacti_process_registry_hostname(), 'The retired foreign registration was not replaced by this host');
	// A child counter retires the timed-out children this host did not register, with or without
	// a host, and leaves this host's children and another host's running child to their owners.
	run($pdo, "INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update, hostname) VALUES
		('test', 'child', 11, ?, 300, NOW() - INTERVAL 1000 SECOND, NOW(), ''),
		('test', 'child', 12, ?, 300, NOW() - INTERVAL 1000 SECOND, NOW(), 'other-host.invalid'),
		('test', 'child', 13, ?, 300, NOW(), NOW(), 'other-host.invalid'),
		('test', 'child', 14, ?, 300, NOW() - INTERVAL 1000 SECOND, NOW(), ?)", [$gone_first, $gone_first, $gone_first, $gone_second, $local]);
	check(cacti_process_registry_retire_expired_foreign('test', 'child') === 2, 'The timed-out children registered elsewhere were not retired');
	check(run($pdo, "SELECT taskid FROM processes WHERE taskname = 'child' ORDER BY taskid")->fetchAll(PDO::FETCH_COLUMN) == [13, 14], 'A child counter retired a row it does not own');
	// A registration read earlier is no longer held once its timeout retires it.
	$expired = run($pdo, "SELECT * FROM processes WHERE taskname = 'child' AND taskid = 13")->fetch(PDO::FETCH_ASSOC);
	run($pdo, 'UPDATE processes SET started = NOW() - INTERVAL 1000 SECOND WHERE id = ?', [$expired['id']]);
	check(cacti_process_registry_row_held($expired) === false, 'A timed-out registration from another host was still held');
	// A row from before the hostname column is read as local when its task registers.
	check(register_process_start('test', 'legacy', 7, 300) === true, 'An exited legacy holder was not replaced');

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
	check($state['engine'] === 'InnoDB' && $state['unique'] === 3 && $state['hostname'] === 1, 'Fresh install is not InnoDB with the unique task key and hostname column');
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
