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
*/

declare(strict_types = 1);

/**
 * Parse connection parameters from CACTI_TEST_MYSQL_* environment variables
 * and open a live Cacti database connection via db_connect_real().
 */
function db_backend_test_connect() : PDO {
	global $database_sessions, $database_hostname, $database_port, $database_default;
	global $database_type, $database_username, $database_password, $database_ssl;

	$dsn  = getenv('CACTI_TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=cacti_test';
	$user = getenv('CACTI_TEST_MYSQL_USER') ?: 'cacti';
	$pass = getenv('CACTI_TEST_MYSQL_PASS') ?: 'cacti';

	$host   = '127.0.0.1';
	$port   = 3306;
	$dbname = 'cacti_test';

	if (preg_match('/host=([^;]+)/', $dsn, $m) === 1) {
		$host = $m[1];
	}

	if (preg_match('/port=([0-9]+)/', $dsn, $m) === 1) {
		$port = (int) $m[1];
	}

	if (preg_match('/dbname=([^;]+)/', $dsn, $m) === 1) {
		$dbname = $m[1];
	}

	$database_type     = 'mysql';
	$database_hostname = $host;
	$database_port     = (string) $port;
	$database_default  = $dbname;
	$database_username = $user;
	$database_password = $pass;
	$database_ssl      = false;

	$conn = db_connect_real($host, $user, $pass, $dbname, 'mysql', $port, 3);

	if (!$conn instanceof PDO) {
		throw new RuntimeException(sprintf('Unable to connect to database backend at %s:%d/%s.', $host, $port, $dbname));
	}

	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;

	return $conn;
}

/**
 * Create a disposable table for backend tests and clean it up afterward.
 */
function db_backend_test_with_table(callable $fn) : void {
	static $seq = 0;
	$seq++;

	$conn  = db_backend_test_connect();
	$table = 'cacti_db_backend_test_' . getmypid() . '_' . $seq;

	$conn->exec("DROP TABLE IF EXISTS `{$table}`");

	$schema = [
		'columns' => [
			['name' => 'id', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'auto_increment' => true],
			['name' => 'name', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''],
			['name' => 'notes', 'type' => 'text', 'NULL' => true],
			['name' => 'metric', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'],
		],
		'primary' => 'id',
		'keys'    => [
			['name' => 'idx_name', 'columns' => 'name'],
		],
		'type'    => 'InnoDB',
	];

	try {
		expect(db_table_create($table, $schema, false, $conn))->toBeTrue();
		$fn($conn, $table);
	} finally {
		$conn->exec("DROP TABLE IF EXISTS `{$table}`");
		db_close($conn);
	}
}

test('db_execute_prepared, fetch helpers, and quoting work on live MySQL/MariaDB backend', function () : void {
	db_backend_test_with_table(function (PDO $conn, string $table) : void {
		$ok = db_execute_prepared(
			"INSERT INTO `{$table}` (name, notes, metric) VALUES (?, ?, ?)",
			['alpha\'s "test"', "line1\nline2\\end", 42],
			false,
			$conn
		);
		expect($ok)->toBeTrue();

		$insertId = (int) db_fetch_insert_id($conn);
		expect($insertId)->toBeGreaterThan(0);

		$cell = db_fetch_cell_prepared("SELECT name FROM `{$table}` WHERE id = ?", [$insertId], '', false, $conn);
		expect($cell)->toBe('alpha\'s "test"');

		$row = db_fetch_row_prepared("SELECT id, name, notes, metric FROM `{$table}` WHERE id = ?", [$insertId], false, $conn);
		expect($row)->toBeArray();
		expect($row['notes'])->toBe("line1\nline2\\end");
		expect((int) $row['metric'])->toBe(42);

		$rows = db_fetch_assoc_prepared("SELECT id, name FROM `{$table}` WHERE metric >= ?", [40], false, $conn);
		expect($rows)->toBeArray()->toHaveCount(1);

		expect(db_like_escape('100%_test\\path'))->toBe('100\\%\\_test\\\\path');
		expect(db_qstr("O'Reilly", $conn))->toContain("O\\'Reilly");
	});
});

test('db_begin_transaction, commit, and rollback preserve atomicity on live backend', function () : void {
	db_backend_test_with_table(function (PDO $conn, string $table) : void {
		expect(db_begin_transaction($conn))->toBeTrue();
		expect(db_execute_prepared("INSERT INTO `{$table}` (name, metric) VALUES (?, ?)", ['committed', 1], false, $conn))->toBeTrue();
		expect(db_commit_transaction($conn))->toBeTrue();

		expect(db_begin_transaction($conn))->toBeTrue();
		expect(db_execute_prepared("INSERT INTO `{$table}` (name, metric) VALUES (?, ?)", ['rolled_back', 2], false, $conn))->toBeTrue();
		expect(db_rollback_transaction($conn))->toBeTrue();

		$names = array_column(
			db_fetch_assoc("SELECT name FROM `{$table}` ORDER BY id ASC", false, $conn),
			'name'
		);
		expect($names)->toBe(['committed']);
	});
});

test('db_add_column, db_remove_column, db_add_index, and sql_save work on live backend', function () : void {
	db_backend_test_with_table(function (PDO $conn, string $table) : void {
		$saveTable = $table . '_save';
		$conn->exec("DROP TABLE IF EXISTS `{$saveTable}`");
		$conn->exec("CREATE TABLE `{$saveTable}` (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			name VARCHAR(128) NOT NULL DEFAULT '',
			metric INT NOT NULL DEFAULT 0,
			extra_col VARCHAR(64) NOT NULL DEFAULT 'init'
		) ENGINE=InnoDB");

		try {
			expect(db_table_exists($saveTable, false, $conn))->toBeTrue();

			$savedId = sql_save(['id' => 0, 'name' => 'saved-row', 'metric' => 7, 'extra_col' => 'v1'], $saveTable, 'id', true, $conn);
			expect($savedId)->not->toBeFalse();
			expect((int) $savedId)->toBeGreaterThan(0);

			$updatedId = sql_save(['id' => (int) $savedId, 'name' => 'updated-row', 'metric' => 9], $saveTable, 'id', true, $conn);
			expect((int) $updatedId)->toBe((int) $savedId);

			$row = db_fetch_row_prepared("SELECT name, metric, extra_col FROM `{$saveTable}` WHERE id = ?", [(int) $savedId], false, $conn);
			expect($row['name'])->toBe('updated-row');
			expect((int) $row['metric'])->toBe(9);
			expect($row['extra_col'])->toBe('v1');
		} finally {
			$conn->exec("DROP TABLE IF EXISTS `{$saveTable}`");
		}

		expect(db_add_column($table, ['name' => 'extra_col', 'type' => 'varchar(64)', 'NULL' => false, 'default' => 'init'], false, $conn))->toBeTrue();
		expect(db_column_exists($table, 'extra_col', false, $conn))->toBeTrue();

		expect(db_add_index($table, 'INDEX', 'idx_metric', ['metric'], false, $conn))->toBeTrue();
		expect(db_index_exists($table, 'idx_metric', false, $conn))->toBeTrue();

		expect(db_remove_column($table, 'extra_col', false, $conn))->toBeTrue();
		$cols = array_column(db_fetch_assoc("SHOW COLUMNS FROM `{$table}`", false, $conn), 'Field');
		expect($cols)->not->toContain('extra_col');
	});
});

test('changing a column default preserves stored values and affects later inserts', function () : void {
	db_backend_test_with_table(function (PDO $conn, string $table) : void {
		$column = ['name' => 'samples', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => 7];

		$conn->exec("INSERT INTO `{$table}` (name) VALUES ('before')");
		expect(db_add_column($table, $column, false, $conn))->toBeTrue();

		$column['type']    = 'bigint';
		$column['default'] = 9;
		expect(db_change_column($table, $column, false, $conn))->toBeTrue();
		$conn->exec("INSERT INTO `{$table}` (name) VALUES ('after')");

		$values = $conn->query("SELECT samples FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
		$info   = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE 'samples'")->fetch(PDO::FETCH_ASSOC);

		expect(array_map('intval', $values))->toBe([7, 9])
			->and($info['Type'])->toContain('bigint', 'unsigned')
			->and($info['Null'])->toBe('NO');
	});
});

test('db_insert_batch, array_to_sql_or, and db_in_clause work on live backend', function () : void {
	db_backend_test_with_table(function (PDO $conn, string $table) : void {
		$inserted = db_insert_batch(
			$table,
			['name', 'metric'],
			[
				['batch-a', 10],
				['batch-b', 20],
				['batch-c', 30],
			],
			2,
			false,
			[],
			false,
			$conn
		);
		expect($inserted)->toBeTrue();

		$orClause = array_to_sql_or(['batch-a', 'batch-c'], 'name');
		$matched  = db_fetch_assoc("SELECT name FROM `{$table}` WHERE {$orClause} ORDER BY id ASC", false, $conn);
		expect(array_column($matched, 'name'))->toBe(['batch-a', 'batch-c']);

		$inClause = db_in_clause('metric', [10, 30], true);
		$inRows   = db_fetch_assoc("SELECT name FROM `{$table}` WHERE {$inClause} ORDER BY id ASC", false, $conn);
		expect(array_column($inRows, 'name'))->toBe(['batch-a', 'batch-c']);
	});
});
