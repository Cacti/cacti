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
 * Tests for db_commit_transaction() and db_rollback_transaction() in lib/database.php.
 *
 * The in-transaction check once asked the default pooled connection instead
 * of the connection that was passed in, so a transaction on another connection
 * was left open. It also asked through a variable that only MariaDB has, so
 * MySQL never committed. The state now comes from the connection itself.
 *
 * FakeDbCommitConn stands in for PDO, so the test can tell which connection
 * was asked and committed.
 */

require_once dirname(__DIR__, 3) . '/lib/database.php';

class FakeDbCommitConn {
	public $active;
	public $asked         = 0;
	public $prepared      = array();
	public $commit_called = false;
	public $rolled_back   = false;

	public function __construct($active) {
		$this->active = $active;
	}

	public function prepare($sql) {
		$this->prepared[] = $sql;

		return false;
	}

	public function inTransaction() {
		$this->asked++;

		return $this->active;
	}

	public function commit() {
		$this->commit_called = true;

		return true;
	}

	// PDO throws here when no transaction is active
	public function rollBack() {
		if (!$this->active) {
			throw new PDOException('There is no active transaction');
		}

		$this->rolled_back = true;

		return true;
	}
}

beforeEach(function () {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	// later test files in the same process use these as well
	$this->previous = array($database_hostname, $database_port, $database_default, $database_sessions);

	$database_hostname = 'default-host';
	$database_port     = '3306';
	$database_default  = 'cacti';

	// The pooled default connection: no active transaction,
	// so it must never be committed by this test.
	$this->default_conn = new FakeDbCommitConn(false);
	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->default_conn;

	// The connection explicitly passed to db_commit_transaction(): has an
	// active transaction and must be the one queried/committed.
	$this->passed_conn = new FakeDbCommitConn(true);
});

afterEach(function () {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	list($database_hostname, $database_port, $database_default, $database_sessions) = $this->previous;
});

test('db_commit_transaction queries the passed connection, not the default one', function () {
	db_commit_transaction($this->passed_conn);

	expect($this->passed_conn->asked)->toBe(1);
	expect($this->passed_conn->prepared)->toBe(array());
	expect($this->default_conn->asked)->toBe(0);
	expect($this->default_conn->prepared)->toBe(array());
});

test('db_commit_transaction commits the passed connection when it has an active transaction', function () {
	expect(db_commit_transaction($this->passed_conn))->toBeTrue();

	expect($this->passed_conn->commit_called)->toBeTrue();
	expect($this->default_conn->commit_called)->toBeFalse();
});

test('db_commit_transaction does not commit when the passed connection has no active transaction', function () {
	$idle_conn = new FakeDbCommitConn(false);

	expect(db_commit_transaction($idle_conn))->toBeFalse();

	expect($idle_conn->asked)->toBe(1);
	expect($idle_conn->commit_called)->toBeFalse();
});

test('db_rollback_transaction rolls back the passed connection', function () {
	expect(db_rollback_transaction($this->passed_conn))->toBeTrue();
	expect($this->passed_conn->rolled_back)->toBeTrue();
});

test('db_rollback_transaction returns false when the server already ended the transaction', function () {
	expect(db_rollback_transaction(new FakeDbCommitConn(false)))->toBeFalse();
});
