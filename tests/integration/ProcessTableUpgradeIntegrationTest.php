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
 * converts it to InnoDB with a unique task key, register_process() then
 * refuses a second row for a held task, and cacti_process_registry_prune()
 * clears rows left behind by processes that are gone.
 *
 * These run against a real server because the behaviour under test is the
 * engine's: whether the key builds, which duplicate survives, and whether
 * INSERT IGNORE reports the refused row.
 *
 * Requires a MySQL/MariaDB instance; see BoostArchiveHandoffIntegrationTest.php
 * for the same env vars.  Skips (does not fail) if unreachable.
 */

require_once __DIR__ . '/../Helpers/UnitStubs.php';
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

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];

	$dsn  = getenv('CACTI_TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=33061;dbname=cacti_test';
	$user = getenv('CACTI_TEST_MYSQL_USER') ?: 'root';
	$pass = getenv('CACTI_TEST_MYSQL_PASS') ?: 'root';

	try {
		$this->pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, PDO::ATTR_TIMEOUT => 3]);
	} catch (\PDOException $e) {
		$this->pdo = null;
		test()->markTestSkipped('No MySQL/MariaDB test instance reachable at ' . $dsn . ': ' . $e->getMessage());

		return;
	}

	// Defined only once the DB is in play so collection-time loading does not
	// leak install mode into the shared-process unit suite; it also makes the
	// schema probes bypass their cache while each case recreates the table.
	if (!defined('IN_CACTI_INSTALL')) {
		define('IN_CACTI_INSTALL', 1);
	}

	$database_hostname = 'unit-test-host';
	$database_port     = 3306;
	$database_default  = 'cacti_process_upgrade_test';

	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->pdo;

	// db_install_add_cache() stamps install_updated on every statement.
	$this->pdo->exec('CREATE TABLE IF NOT EXISTS settings (
		name varchar(50) NOT NULL default \'\',
		value varchar(2048) NOT NULL default \'\',
		PRIMARY KEY (name))');

	$this->pdo->exec('DROP TABLE IF EXISTS processes');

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
});

afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	if (isset($this->pdo) && $this->pdo instanceof PDO) {
		$this->pdo->exec('DROP TABLE IF EXISTS processes');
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

	expect($engine)->toBe('InnoDB')
		->and((int) $key)->toBe(3)
		->and($this->pdo->query("SELECT pid FROM processes WHERE taskname = 'duplicated'")->fetchAll(PDO::FETCH_COLUMN))->toBe([102])
		->and(processTableCount($this->pdo, 'other'))->toBe(1);
});

test('a second row for a held task is refused once the table is upgraded', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	expect(register_process('test', 'held', 3, getmypid(), 300))->toBeTrue()
		->and(register_process('test', 'held', 3, getmypid() + 1, 300))->toBeFalse()
		->and(processTableCount($this->pdo, 'held'))->toBe(1);
});

test('prune removes rows for exited processes and keeps running ones', function () {
	if (!isset($this->pdo) || !$this->pdo instanceof PDO) {
		return;
	}

	upgrade_processes_table();

	$gone = processTableExitedPid();

	$this->pdo->exec("INSERT INTO processes (tasktype, taskname, taskid, pid) VALUES
		('test', 'gone', 1, $gone),
		('test', 'running', 2, " . getmypid() . ')');

	expect(cacti_process_registry_prune())->toBe(1)
		->and(processTableCount($this->pdo, 'gone'))->toBe(0)
		->and(processTableCount($this->pdo, 'running'))->toBe(1);
});

test('a fresh install creates the processes table as InnoDB with the task key', function () {
	$schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');

	expect(preg_match('/CREATE TABLE `processes` \(.*?;\n/s', $schema, $match))->toBe(1)
		->and($match[0])->toContain('UNIQUE KEY `task` (`tasktype`,`taskname`,`taskid`)')
		->and($match[0])->toContain('ENGINE=InnoDB');
});
