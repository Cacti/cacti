<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Issue #9155: the processes table shipped as a MEMORY table keyed on the pid,
 * so two processes could both register one task.  upgrade_processes_table()
 * converts it to InnoDB with a unique task key and a hostname column,
 * register_process_start() then refuses a second holder, and
 * cacti_process_registry_prune() clears rows this host left behind without
 * touching another host's registrations.
 *
 * These run against a real server because the behaviour under test is the
 * engine's: whether the key builds, which duplicate survives, and whether
 * INSERT IGNORE reports the refused row.
 *
 * CACTI_PROCESS_TEST_DSN (falling back to CACTI_TEST_MYSQL_DSN) names a
 * disposable server; the account needs CREATE DATABASE, and each test creates
 * and drops its own database.  Skips (does not fail) if unreachable.
 */

require_once __DIR__ . '/../Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/install/functions.php';
require_once dirname(__DIR__, 2) . '/install/upgrades/1_3_0.php';

foreach ([
	'CACTI_WEB'      => false,
	'POLLER_ID'      => 1,
	'CACTI_PATH_LOG' => sys_get_temp_dir(),
] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

require_once dirname(__DIR__, 2) . '/lib/poller.php';
require_once dirname(__DIR__, 2) . '/lib/dsstats.php';
require_once dirname(__DIR__, 2) . '/lib/rrdcheck.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

// poller_boost.php is an entry point; load only the functions under test.
foreach (['boost_kill_running_processes', 'boost_processes_running'] as $function) {
	if (!function_exists($function)) {
		cacti_fixture_source_function(dirname(__DIR__, 2) . '/poller_boost.php', $function, '');
	}
}

function processTableServer() : array {
	return [
		'dsn'  => getenv('CACTI_PROCESS_TEST_DSN') ?: (getenv('CACTI_TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=33061'),
		'user' => getenv('CACTI_TEST_MYSQL_USER') ?: 'root',
		'pass' => getenv('CACTI_TEST_MYSQL_PASS') ?: 'root',
	];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('type');
});

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];

	$server = processTableServer();

	try {
		$this->pdo = new PDO($server['dsn'], $server['user'], $server['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, PDO::ATTR_TIMEOUT => 3]);
	} catch (\PDOException $e) {
		$this->pdo = null;
		// Known only after connecting to the database.
		test()->markTestSkipped('No MySQL/MariaDB test instance reachable at ' . $server['dsn'] . ': ' . $e->getMessage());

		return;
	}

	// Defined only once the DB is in play so collection-time loading does not
	// leak install mode into the shared-process unit suite; it also makes the
	// schema probes bypass their cache while each case recreates the table.
	if (!defined('IN_CACTI_INSTALL')) {
		define('IN_CACTI_INSTALL', 1);
	}

	$this->database = 'cacti_process_registry_' . getmypid();
	$this->pdo->exec("DROP DATABASE IF EXISTS `{$this->database}`");
	$this->pdo->exec("CREATE DATABASE `{$this->database}`");
	$this->pdo->exec("USE `{$this->database}`");

	$database_hostname = 'unit-test-host';
	$database_port     = 3306;
	$database_default  = $this->database;

	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->pdo;

	// db_install_add_cache() stamps install_updated on every statement.
	$this->pdo->exec('CREATE TABLE settings (
		name varchar(50) NOT NULL default \'\',
		value varchar(2048) NOT NULL default \'\',
		PRIMARY KEY (name))');

	// The table as every existing install has it: in memory, keyed on the pid.
	$this->pdo->exec("CREATE TABLE processes (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		pid int(10) unsigned NOT NULL default 0,
		tasktype varchar(20) NOT NULL default '',
		taskname varchar(40) NOT NULL default '',
		taskid int(10) unsigned NOT NULL default 0,
		timeout int(10) unsigned default 300,
		started timestamp NOT NULL default current_timestamp(),
		last_update timestamp NOT NULL default '0000-00-00 00:00:00',
		PRIMARY KEY (pid, tasktype, taskname, taskid),
		KEY tasktype (tasktype),
		KEY id (id)
	) ENGINE=MEMORY");

	$this->children = [];
});

afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	foreach ($this->children ?? [] as $child) {
		proc_terminate($child);
		proc_close($child);
	}

	if (isset($this->pdo) && $this->pdo instanceof PDO) {
		$this->pdo->exec("DROP DATABASE IF EXISTS `{$this->database}`");
	}

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
});

function processTableExitedPid() : int {
	$process = proc_open([PHP_BINARY, '-r', 'exit(0);'], [], $pipes);
	$pid     = proc_get_status($process)['pid'];
	proc_close($process);

	return $pid;
}

function processTableCount(PDO $pdo, string $taskname) : int {
	$query = $pdo->prepare('SELECT COUNT(*) FROM processes WHERE taskname = ?');
	$query->execute([$taskname]);

	return (int) $query->fetchColumn();
}

function processTableInsert(PDO $pdo, string $taskname, int $pid, string $hostname, int $age = 0, string $tasktype = 'test', int $taskid = 1) : void {
	$query = $pdo->prepare('INSERT INTO processes (tasktype, taskname, taskid, pid, hostname, timeout, started, last_update)
		VALUES (?, ?, ?, ?, ?, 300, NOW() - INTERVAL ? SECOND, NOW())');
	$query->execute([$tasktype, $taskname, $taskid, $pid, $hostname, $age]);
}

function processTableTaskCount(PDO $pdo, string $tasktype) : int {
	$query = $pdo->prepare('SELECT COUNT(*) FROM processes WHERE tasktype = ?');
	$query->execute([$tasktype]);

	return (int) $query->fetchColumn();
}

test('the upgrade converts the legacy table and keeps the newest duplicate', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	// Two rows for one task, which the old key allowed, and one unrelated row.
	$this->pdo->exec("INSERT INTO processes (tasktype, taskname, taskid, pid) VALUES
		('test', 'duplicated', 1, 101),
		('test', 'duplicated', 1, 102),
		('test', 'other', 2, 101)");

	upgrade_processes_table();

	$engine = $this->pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'processes'")->fetchColumn();
	$key    = $this->pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'processes' AND INDEX_NAME = 'task' AND NON_UNIQUE = 0")->fetchColumn();
	$column = $this->pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'processes' AND COLUMN_NAME = 'hostname'")->fetchColumn();

	expect($engine)->toBe('InnoDB')
		->and((int) $key)->toBe(3)
		->and((int) $column)->toBe(1)
		->and($this->pdo->query("SELECT pid FROM processes WHERE taskname = 'duplicated'")->fetchAll(PDO::FETCH_COLUMN))->toBe([102])
		->and(processTableCount($this->pdo, 'other'))->toBe(1);
});

test('a registration records the host that made it', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	expect(register_process_start('test', 'mine', 1, 300))->toBeTrue()
		->and($this->pdo->query("SELECT hostname FROM processes WHERE taskname = 'mine'")->fetchColumn())->toBe(cacti_process_registry_hostname());
});

test('a registration that loses the insert to another node is refused', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	// Another node inserts the same task inside a transaction this connection
	// cannot see yet, so the lookup finds no row and the insert has to wait on
	// the unique key until that node commits.
	$server = processTableServer();
	$script = 'list($dsn, $user, $pass, $db) = array_slice($argv, 1);'
		. '$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
		. '$pdo->exec("USE `$db`");'
		. '$pdo->beginTransaction();'
		. '$pdo->exec("INSERT INTO processes (tasktype, taskname, taskid, pid, hostname, timeout, started, last_update) VALUES (\'test\', \'contested\', 1, 1, \'other-node\', 300, NOW(), NOW())");'
		. 'echo "ready\n"; flush(); sleep(1); $pdo->commit();';

	$child = proc_open([PHP_BINARY, '-r', $script, $server['dsn'], $server['user'], $server['pass'], $this->database], [1 => ['pipe', 'w']], $pipes);

	$this->children[] = $child;

	expect(trim((string) fgets($pipes[1])))->toBe('ready')
		->and(register_process_start('test', 'contested', 1, 300))->toBeFalse()
		->and($this->pdo->query("SELECT hostname FROM processes WHERE taskname = 'contested'")->fetchAll(PDO::FETCH_COLUMN))->toBe(['other-node']);
});

test('a live registration on another host blocks a start even when its pid is absent here', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	processTableInsert($this->pdo, 'remote', processTableExitedPid(), 'other-node');

	expect(register_process_start('test', 'remote', 1, 300))->toBeFalse()
		->and(is_process_running('test', 'remote', 1))->toBeTrue()
		->and($this->pdo->query("SELECT hostname FROM processes WHERE taskname = 'remote'")->fetchColumn())->toBe('other-node');
});

test('a timed-out registration on another host is replaced without signalling its pid here', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	// A live local process that happens to carry the remote row's pid.
	$bystander         = proc_open([PHP_BINARY, '-r', 'sleep(30);'], [], $pipes);
	$this->children[]  = $bystander;
	$pid               = proc_get_status($bystander)['pid'];

	processTableInsert($this->pdo, 'stale', $pid, 'other-node', 600);

	expect(register_process_start('test', 'stale', 1, 300))->toBeTrue()
		->and(proc_get_status($bystander)['running'])->toBeTrue()
		->and($this->pdo->query("SELECT hostname FROM processes WHERE taskname = 'stale'")->fetchColumn())->toBe(cacti_process_registry_hostname());

	processTableInsert($this->pdo, 'swept', $pid, 'other-node', 600);

	expect(timeout_kill_registered_processes('test', 'swept'))->toBeTrue()
		->and(proc_get_status($bystander)['running'])->toBeTrue()
		->and(processTableCount($this->pdo, 'swept'))->toBe(0);
});

test('a worker left on the old host cannot release the registration that replaced it', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	// The replacement was made on the poller's new host; this host is the old one.
	processTableInsert($this->pdo, 'moved', 4242, 'other-node');

	unregister_process('test', 'moved', 1);
	unregister_process('test', 'moved', 1, 4242);

	expect(processTableCount($this->pdo, 'moved'))->toBe(1);

	// This host's own and legacy registrations are still released as before.
	processTableInsert($this->pdo, 'own', 4243, cacti_process_registry_hostname());
	processTableInsert($this->pdo, 'legacy', 4244, '');

	unregister_process('test', 'own', 1);
	unregister_process('test', 'legacy', 1, 4244);

	expect(processTableCount($this->pdo, 'own'))->toBe(0)
		->and(processTableCount($this->pdo, 'legacy'))->toBe(0);
});

test('cleanup loops leave another host\'s rows unsignalled and retire them once timed out', function () {
	global $type;

	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	// A live local process that happens to carry the remote rows' pid.
	$bystander        = proc_open([PHP_BINARY, '-r', 'sleep(30);'], [], $pipes);
	$this->children[] = $bystander;
	$pid              = proc_get_status($bystander)['pid'];
	$host             = cacti_process_registry_hostname();
	$type             = 'child';

	foreach (['dsstats', 'rrdcheck', 'boost'] as $tasktype) {
		processTableInsert($this->pdo, 'child', $pid, 'other-node', 0, $tasktype, 1);
		processTableInsert($this->pdo, 'child', $pid, 'other-node', 600, $tasktype, 2);
		processTableInsert($this->pdo, 'child', processTableExitedPid(), $host, 0, $tasktype, 3);
	}

	dsstats_kill_running_processes();
	rrdcheck_kill_running_processes();
	boost_kill_running_processes();

	expect(proc_get_status($bystander)['running'])->toBeTrue();

	foreach (['dsstats', 'rrdcheck', 'boost'] as $tasktype) {
		$taskids = $this->pdo->query("SELECT taskid FROM processes WHERE tasktype = '$tasktype' ORDER BY taskid")->fetchAll(PDO::FETCH_COLUMN);

		// the live remote row stays, the timed-out remote and dead local rows go
		expect(array_map('intval', $taskids))->toBe([1]);
	}
});

test('a boost drain is not held open by an old child of the host the poller moved from', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	// The new host restarted boost with fewer children; the old host's extra
	// child died with it and its registration has since timed out.
	processTableInsert($this->pdo, 'child', 4242, 'other-node', 600, 'boost', 4);
	processTableInsert($this->pdo, 'child', getmypid(), cacti_process_registry_hostname(), 0, 'boost', 1);

	expect(boost_processes_running())->toBe(1)
		->and(processTableTaskCount($this->pdo, 'boost'))->toBe(1);

	// A remote child still inside its timeout is still counted.
	processTableInsert($this->pdo, 'child', 4243, 'other-node', 0, 'boost', 5);

	expect(boost_processes_running())->toBe(2);
});

test('a dsstats or rrdcheck drain stops counting an old remote child once it times out mid-drain', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	foreach (['dsstats' => 'dsstats_processes_running', 'rrdcheck' => 'rrdcheck_processes_running'] as $tasktype => $counter) {
		// One local child, and one the old host left behind that is still inside its timeout.
		processTableInsert($this->pdo, 'child', getmypid(), cacti_process_registry_hostname(), 0, $tasktype, 1);
		processTableInsert($this->pdo, 'child', 4242, 'other-node', 0, $tasktype, 2);

		expect($counter('master'))->toBe(2);

		// The old child's timeout passes while the parent is still draining.
		$this->pdo->exec("UPDATE processes SET started = NOW() - INTERVAL 600 SECOND WHERE tasktype = '$tasktype' AND hostname = 'other-node'");

		expect($counter('master'))->toBe(1)
			->and(processTableTaskCount($this->pdo, $tasktype))->toBe(1);
	}
});

test('a filtered pushout key is stored whole, and a key too long for the table is refused', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	$width = $this->pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'processes' AND COLUMN_NAME = 'tasktype'")->fetchColumn();

	// the widest key rebuild_poller_cache.php builds, and one differing only past 20 characters
	$widest  = 'pushout:hi:4294967295,ht:4294967295,dt:4294967295';
	$sibling = 'pushout:hi:4294967295,ht:1,dt:1';

	expect((int) $width)->toBe(64)
		->and(register_process_start($widest, 'rmaster', 0, 300))->toBeTrue()
		->and(register_process_start($sibling, 'rmaster', 0, 300))->toBeTrue()
		->and($this->pdo->query("SELECT tasktype FROM processes WHERE taskname = 'rmaster' ORDER BY tasktype")->fetchAll(PDO::FETCH_COLUMN))->toBe([$sibling, $widest]);

	unregister_process($widest, 'rmaster', 0);

	expect(processTableCount($this->pdo, 'rmaster'))->toBe(1)
		->and(register_process_start(str_repeat('t', 65), 'master', 0, 300))->toBeFalse()
		->and(register_process_start('test', str_repeat('n', 41), 0, 300))->toBeFalse()
		->and(processTableTaskCount($this->pdo, str_repeat('t', 65)))->toBe(0)
		->and(processTableTaskCount($this->pdo, substr(str_repeat('t', 65), 0, 64)))->toBe(0);
});

test('prune and the upgrade leave an install without the columns they need alone', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	// The legacy table has no hostname column yet, so prune cannot tell whose rows are whose.
	$this->pdo->exec("INSERT INTO processes (tasktype, taskname, taskid, pid) VALUES ('test', 'legacy', 1, " . processTableExitedPid() . ')');

	expect(cacti_process_registry_prune())->toBe(0)
		->and(cacti_process_registry_retire_expired_foreign('boost', 'child'))->toBe(0)
		->and(processTableCount($this->pdo, 'legacy'))->toBe(1);

	$this->pdo->exec('DROP TABLE processes');

	upgrade_processes_table();

	expect($this->pdo->query("SHOW TABLES LIKE 'processes'")->fetchAll())->toBe([]);
});

test('prune removes only this host\'s rows for exited processes', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	$gone = processTableExitedPid();
	$host = cacti_process_registry_hostname();

	processTableInsert($this->pdo, 'gone', $gone, $host);
	processTableInsert($this->pdo, 'running', getmypid(), $host);
	processTableInsert($this->pdo, 'remote', $gone, 'other-node');
	processTableInsert($this->pdo, 'legacy', $gone, '');

	expect(cacti_process_registry_prune())->toBe(1)
		->and(processTableCount($this->pdo, 'gone'))->toBe(0)
		->and(processTableCount($this->pdo, 'running'))->toBe(1)
		->and(processTableCount($this->pdo, 'remote'))->toBe(1)
		->and(processTableCount($this->pdo, 'legacy'))->toBe(1);
});

test('a fresh install creates the processes table as InnoDB with the task key and host', function () {
	$schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');

	expect(preg_match('/CREATE TABLE `processes` \(.*?;\n/s', $schema, $match))->toBe(1)
		->and($match[0])->toContain('UNIQUE KEY `task` (`tasktype`,`taskname`,`taskid`)')
		->and($match[0])->toContain('`hostname` varchar(100) NOT NULL default \'\'')
		->and($match[0])->toContain('ENGINE=InnoDB');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
