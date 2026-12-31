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
 * A real deadlock between two sessions on MariaDB or MySQL.  The statement
 * InnoDB picks as the victim runs through db_execute(), which retries it.
 *
 * CACTI_TEST_DB_HOST, _PORT, _USER and _PASS select a disposable server.  The
 * account needs CREATE DATABASE; each test creates and drops its own database.
 * Without CACTI_TEST_DB_HOST the tests are skipped.
 */

require_once dirname(__DIR__) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/functions.php';

function db_lock_retry_server() : array {
	return [
		'host' => getenv('CACTI_TEST_DB_HOST') ?: '',
		'port' => (int) (getenv('CACTI_TEST_DB_PORT') ?: 3306),
		'user' => getenv('CACTI_TEST_DB_USER') ?: 'root',
		'pass' => getenv('CACTI_TEST_DB_PASS') ?: '',
	];
}

function db_lock_retry_pdo(string $database = '') : PDO {
	$server = db_lock_retry_server();
	$dsn    = "mysql:host={$server['host']};port={$server['port']};charset=utf8mb4" . ($database != '' ? ";dbname=$database" : '');

	return new PDO($dsn, $server['user'], $server['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (getenv('CACTI_TEST_DB_HOST') === false || !extension_loaded('pdo_mysql')) {
		return;
	}

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];

	$this->database = 'cacti_db_lock_retry_' . getmypid();
	$this->admin    = db_lock_retry_pdo();
	$this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");
	$this->admin->exec("CREATE DATABASE `{$this->database}`");

	$server = db_lock_retry_server();
	$conn   = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database, 'mysql', $server['port'], 1);

	expect($conn)->toBeInstanceOf(PDO::class);

	$database_hostname = $server['host'];
	$database_port     = $server['port'];
	$database_default  = $this->database;

	$this->conn  = $conn;
	$this->other = db_lock_retry_pdo($this->database);

	$this->other->exec('CREATE TABLE lock_rows (id INT PRIMARY KEY, hits INT NOT NULL DEFAULT 0) ENGINE=InnoDB');
	$this->other->exec('CREATE TABLE lock_weight (id INT PRIMARY KEY) ENGINE=InnoDB');
	$this->other->exec('INSERT INTO lock_rows (id) VALUES (1), (2)');

	// A failed statement is logged; give cacti_log() a base path.
	$this->base_path     = $config['base_path'] ?? null;
	$config['base_path'] = sys_get_temp_dir() . '/cacti_db_lock_retry_log_' . getmypid();

	if (!is_dir($config['base_path'] . '/log')) {
		mkdir($config['base_path'] . '/log', 0700, true);
	}

	$this->flag = sys_get_temp_dir() . '/cacti_db_lock_retry_' . getmypid();

	if (file_exists($this->flag)) {
		unlink($this->flag);
	}
})->skip(fn () => getenv('CACTI_TEST_DB_HOST') === false || !extension_loaded('pdo_mysql'), 'Set CACTI_TEST_DB_HOST to a disposable MariaDB or MySQL server to run this test.');

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!isset($this->database)) {
		return;
	}

	if (file_exists($this->flag)) {
		unlink($this->flag);
	}

	$config['base_path'] = $this->base_path;

	db_close($this->conn);
	$this->other = null;
	$this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
});

test('the deadlock victim statement is retried and succeeds', function () {
	/*
	 * A second session writes many rows, so InnoDB picks this session's
	 * single statement as the victim.  It locks row 1, waits until this
	 * session holds row 2 and waits on row 1, then asks for row 2.  After the
	 * deadlock it commits, which lets the retried statement through.  It
	 * reads the server from the CACTI_TEST_DB_* environment it inherits.
	 */
	$child = <<<'PHP'
		[$database, $flag] = array_slice($argv, 1);
		$b = new PDO('mysql:host=' . getenv('CACTI_TEST_DB_HOST') . ';port=' . (getenv('CACTI_TEST_DB_PORT') ?: 3306) . ";dbname=$database", getenv('CACTI_TEST_DB_USER') ?: 'root', getenv('CACTI_TEST_DB_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$b->beginTransaction();
		$b->exec('INSERT INTO lock_weight VALUES ' . implode(',', array_map(fn ($i) => "($i)", range(1, 100))));
		$b->exec('UPDATE lock_rows SET hits = hits + 10 WHERE id = 1');
		touch($flag);
		sleep(1);
		$b->exec('UPDATE lock_rows SET hits = hits + 10 WHERE id = 2');
		usleep(500000);
		$b->commit();
		PHP;

	$proc = proc_open([PHP_BINARY, '-r', $child, '--', $this->database, $this->flag], [], $pipes);

	for ($wait = 0; $wait < 100 && !file_exists($this->flag); $wait++) {
		usleep(100000);
	}

	expect($this->flag)->toBeFile();

	// InnoDB's deadlock counter shows that a deadlock happened.  It is on by default; MariaDB reports ENABLED, MySQL STATUS.
	$metric  = fn () => $this->other->query("SELECT * FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'")->fetch(PDO::FETCH_ASSOC);
	$enabled = fn ($row) => is_array($row) && (($row['ENABLED'] ?? 0) == 1 || ($row['STATUS'] ?? '') == 'enabled');

	if (!$enabled($metric())) {
		try {
			$this->other->exec("SET GLOBAL innodb_monitor_enable = 'lock_deadlocks'");
		} catch (PDOException $e) {
		}

		if (!$enabled($metric())) {
			proc_close($proc);
			// Known only after asking the server for the metric.
			test()->markTestSkipped('The InnoDB lock_deadlocks metric is not available on this server.');
		}
	}

	$deadlocks = fn () => (int) $metric()['COUNT'];
	$before    = $deadlocks();

	// Descending, this locks row 2 and then waits on row 1.
	$result = db_execute('UPDATE lock_rows SET hits = hits + 1 WHERE id IN (1, 2) ORDER BY id DESC');

	$status = proc_close($proc);

	// The deadlock happened, and the other session, which exits non-zero when it is the victim, was not its victim.
	expect($deadlocks())->toBeGreaterThan($before)
		->and($status)->toBe(0)
		->and($result)->toBeTrue()
		->and($this->other->query('SELECT id, hits FROM lock_rows ORDER BY id')->fetchAll(PDO::FETCH_NUM))->toBe([[1, 11], [2, 11]]);
});
