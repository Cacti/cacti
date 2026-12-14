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
 * db_execute_prepared() retries a deadlock, a lock wait timeout and a lost
 * connection.  On PHP 8 PDO throws by default, and a PDOException carries the
 * SQLSTATE as its code and the MySQL error number in errorInfo[1].  These
 * tests throw PDOExceptions shaped like pdo_mysql's from an SQLite connection.
 * tests/integration/DbLockRetryMariaDbTest.php creates a real deadlock.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

// pdo_mysql's shape: the SQLSTATE string as the code, the MySQL error in errorInfo.
class DbLockRetryException extends PDOException {
	public function __construct(array $info) {
		parent::__construct("SQLSTATE[{$info[0]}]: General error: {$info[1]} {$info[2]}");

		$this->code      = $info[0];
		$this->errorInfo = $info;
	}
}

class DbLockRetryStatement extends PDOStatement {
	/** @var array<int, array{0: string, 1: int, 2: string}> errorInfo of each failure to throw, in order */
	public static array $failures = [];

	public static int $executions = 0;

	protected function __construct() {
	}

	public function execute(?array $params = null): bool {
		self::$executions++;

		if (cacti_sizeof(self::$failures)) {
			throw new DbLockRetryException(array_shift(self::$failures));
		}

		return parent::execute($params);
	}
}

beforeEach(function () {
	$this->conn = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$this->conn->exec('CREATE TABLE lock_rows (id INTEGER PRIMARY KEY)');
	$this->conn->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DbLockRetryStatement::class]);

	DbLockRetryStatement::$failures   = [];
	DbLockRetryStatement::$executions = 0;
});

function db_lock_retry_count(PDO $conn) : int {
	DbLockRetryStatement::$failures = [];

	return (int) $conn->query('SELECT COUNT(*) FROM lock_rows')->fetchColumn();
}

test('a deadlock is retried and the statement succeeds on the second try', function () {
	DbLockRetryStatement::$failures = [['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction']];

	expect(db_execute_prepared('INSERT INTO lock_rows (id) VALUES (?)', [1], true, $this->conn))->toBeTrue()
		->and(DbLockRetryStatement::$executions)->toBe(2)
		->and(db_lock_retry_count($this->conn))->toBe(1);
});

test('a lock wait timeout is retried as well', function () {
	DbLockRetryStatement::$failures = [['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction']];

	expect(db_fetch_cell_prepared('SELECT COUNT(*) FROM lock_rows WHERE id > ?', [0], '', true, $this->conn))->toBe(0)
		->and(DbLockRetryStatement::$executions)->toBe(2);
});

test('an error that is not a lock error is not retried', function () {
	global $database_last_error;

	DbLockRetryStatement::$failures = [['23000', 1062, "Duplicate entry '1' for key 'PRIMARY'"]];

	expect(db_execute_prepared('INSERT INTO lock_rows (id) VALUES (?)', [1], false, $this->conn))->toBeFalse()
		->and(DbLockRetryStatement::$executions)->toBe(1)
		->and($database_last_error)->toStartWith('DB Exec Failed!, Error 1062: ')
		->and(db_lock_retry_count($this->conn))->toBe(0);
});

test('a deadlock inside a transaction is left to the caller', function () {
	DbLockRetryStatement::$failures = [['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction']];

	// As with pdo_mysql, the connection still reports the transaction the server rolled back.
	$this->conn->beginTransaction();

	expect(db_execute_prepared('INSERT INTO lock_rows (id) VALUES (?)', [1], false, $this->conn))->toBeFalse()
		->and(DbLockRetryStatement::$executions)->toBe(1);

	$this->conn->rollBack();

	expect(db_lock_retry_count($this->conn))->toBe(0);
});

test('a lock wait timeout inside a transaction is left to the caller', function () {
	DbLockRetryStatement::$failures = [['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction']];

	$this->conn->beginTransaction();

	expect(db_execute_prepared('INSERT INTO lock_rows (id) VALUES (?)', [1], false, $this->conn))->toBeFalse()
		->and(DbLockRetryStatement::$executions)->toBe(1);

	$this->conn->rollBack();
});

test('a lost connection inside a transaction is logged and not retried on a new connection', function () {
	global $config, $database_last_error;

	DbLockRetryStatement::$failures = [['HY000', 2006, 'MySQL server has gone away']];

	// Send cacti_log() to a temp file, with every option it reads from the CLI option cache.
	$logfile = tempnam(sys_get_temp_dir(), 'db-lock-retry-');
	$options = $config[OPTIONS_CLI] ?? null;

	$config[OPTIONS_CLI]['path_cactilog']          = $logfile;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;

	$this->conn->beginTransaction();

	try {
		$start  = microtime(true);
		$result = db_execute_prepared('INSERT INTO lock_rows (id) VALUES (?)', [1], true, $this->conn);
		$took   = microtime(true) - $start;
		$logged = file_get_contents($logfile);
	} finally {
		$config[OPTIONS_CLI] = $options;
		unlink($logfile);
	}

	expect($result)->toBeFalse()
		->and(DbLockRetryStatement::$executions)->toBe(1)
		->and($took)->toBeLessThan(5.0)
		->and($database_last_error)->toStartWith('DB Exec Failed!, Error 2006: ')
		->and($logged)->toContain('A DB Exec Failed!, Error: SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');

	$this->conn->rollBack();
});
