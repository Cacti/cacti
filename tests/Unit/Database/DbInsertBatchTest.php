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
 * db_insert_batch() (issue#9106) against an in-memory SQLite connection that
 * records each statement it prepares.  The ON DUPLICATE KEY UPDATE and
 * affected-row semantics of MySQL are checked against a real MariaDB in
 * tests/Integration/DbPluginHelpersMariaDbTest.php.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

class DbInsertBatchRecordingPDO extends FakeMySQLPDO {
	public array $statements = [];

	public function prepare(string $query, array $options = []): PDOStatement|false {
		if (preg_match('/^(INSERT|REPLACE)\b/i', $query)) {
			$this->statements[] = $query;
		}

		return parent::prepare($query, $options);
	}
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('database_last_error');
});

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];

	$this->conn = new DbInsertBatchRecordingPDO();
	$this->conn->exec('CREATE TABLE batch_rows (id INTEGER PRIMARY KEY, name TEXT, note TEXT)');
});

afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
});

function db_insert_batch_test_rows(PDO $conn) : array {
	return $conn->query('SELECT id, name, note FROM batch_rows ORDER BY id')->fetchAll(PDO::FETCH_NUM);
}

function db_insert_batch_test_make(int $count) : array {
	$rows = [];

	for ($i = 1; $i <= $count; $i++) {
		$rows[] = [$i, "name $i", null];
	}

	return $rows;
}

test('writes every row with bound values, quotes included', function () {
	$rows = [[1, "O'Brien", 'a"b'], [2, 'x\\y', null], [3, "'); DROP TABLE batch_rows; --", '']];

	expect(db_insert_batch('batch_rows', ['id', 'name', 'note'], $rows, 200, false, [], true, $this->conn))->toBeTrue()
		->and(db_insert_batch_test_rows($this->conn))->toBe($rows)
		->and($this->conn->statements)->toBe(['INSERT INTO `batch_rows` (`id`, `name`, `note`) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?)'])
		->and(db_affected_rows($this->conn))->toBe(3);
});

test('splits the rows into statements of at most the chunk size', function (int $count, int $chunk, array $sizes) {
	expect(db_insert_batch('batch_rows', ['id', 'name', 'note'], db_insert_batch_test_make($count), $chunk, false, [], true, $this->conn))->toBeTrue();

	$written = array_map(fn ($sql) => substr_count($sql, '(?, ?, ?)'), $this->conn->statements);

	expect($written)->toBe($sizes)
		->and(count(db_insert_batch_test_rows($this->conn)))->toBe($count)
		->and(db_affected_rows($this->conn))->toBe($count);
})->with([
	'one short chunk'     => [3, 4, [3]],
	'exactly one chunk'   => [4, 4, [4]],
	'one row over'        => [5, 4, [4, 1]],
	'exact multiple'      => [8, 4, [4, 4]],
	'chunk of one'        => [3, 1, [1, 1, 1]],
	'default chunk size'  => [201, 200, [200, 1]],
]);

test('rows keyed by column name are written in column order', function () {
	$rows = [['note' => 'n1', 'id' => 1, 'name' => 'a'], ['name' => 'b', 'note' => 'n2', 'id' => 2]];

	expect(db_insert_batch('batch_rows', ['id', 'name', 'note'], $rows, 200, false, [], true, $this->conn))->toBeTrue()
		->and(db_insert_batch_test_rows($this->conn))->toBe([[1, 'a', 'n1'], [2, 'b', 'n2']]);
});

test('an empty row list succeeds without a statement', function () {
	expect(db_insert_batch('batch_rows', ['id'], [], 200, false, [], true, $this->conn))->toBeTrue()
		->and($this->conn->statements)->toBe([])
		->and(db_affected_rows($this->conn))->toBe(0);
});

test('REPLACE and ON DUPLICATE KEY UPDATE change the statement verb and suffix', function () {
	db_insert_batch('batch_rows', ['id', 'name'], [[1, 'a']], 200, true, [], true, $this->conn);
	db_insert_batch('batch_rows', ['id', 'name', 'note'], [[1, 'b', 'c']], 200, false, ['name', 'note'], true, $this->conn);

	expect($this->conn->statements)->toBe([
		'REPLACE INTO `batch_rows` (`id`, `name`) VALUES (?, ?)',
		'INSERT INTO `batch_rows` (`id`, `name`, `note`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `note` = VALUES(`note`)',
	]);
});

test('a database-qualified table is quoted per part', function () {
	$this->conn->exec("ATTACH DATABASE ':memory:' AS other");
	$this->conn->exec('CREATE TABLE other.t (id INTEGER)');

	expect(db_insert_batch('other.t', ['id'], [[1]], 200, false, [], true, $this->conn))->toBeTrue()
		->and($this->conn->statements)->toBe(['INSERT INTO `other`.`t` (`id`) VALUES (?)']);
});

test('invalid input is rejected before any statement runs', function (string $table, array $columns, array $rows, int $chunk, bool $replace, array $update) {
	global $database_last_error;

	$database_last_error = '';

	expect(db_insert_batch($table, $columns, $rows, $chunk, $replace, $update, false, $this->conn))->toBeFalse()
		->and($this->conn->statements)->toBe([])
		->and($database_last_error)->toStartWith('DB Insert Batch Failed!')
		->and(db_insert_batch_test_rows($this->conn))->toBe([]);
})->with([
	'table with a quote'        => ["batch_rows'", ['id'], [[1]], 200, false, []],
	'table with a space'        => ['batch rows', ['id'], [[1]], 200, false, []],
	'table with a backtick'     => ['batch`rows', ['id'], [[1]], 200, false, []],
	'three-part table'          => ['a.b.c', ['id'], [[1]], 200, false, []],
	'empty table'               => ['', ['id'], [[1]], 200, false, []],
	'no columns'                => ['batch_rows', [], [[1]], 200, false, []],
	'no columns and no rows'    => ['batch_rows', [], [], 200, false, []],
	'column with a backtick'    => ['batch_rows', ['id`, `x'], [[1]], 200, false, []],
	'column with a paren'       => ['batch_rows', ['id)'], [[1]], 200, false, []],
	'column expression'         => ['batch_rows', ['id', 'name = 1'], [[1, 2]], 200, false, []],
	'non-string column'         => ['batch_rows', [1], [[1]], 200, false, []],
	'repeated column'           => ['batch_rows', ['id', 'id'], [[1, 2]], 200, false, []],
	'chunk of zero'             => ['batch_rows', ['id'], [[1]], 0, false, []],
	'replace with updates'      => ['batch_rows', ['id', 'name'], [[1, 'a']], 200, true, ['name']],
	'update column not listed'  => ['batch_rows', ['id'], [[1]], 200, false, ['name']],
	'short row'                 => ['batch_rows', ['id', 'name'], [[1, 'a'], [2]], 200, false, []],
	'long row'                  => ['batch_rows', ['id'], [[1, 'a']], 200, false, []],
	'row is not an array'       => ['batch_rows', ['id'], [1], 200, false, []],
	'keyed row with wrong key'  => ['batch_rows', ['id', 'name'], [['id' => 1, 'nam' => 'a']], 200, false, []],
	'array value'               => ['batch_rows', ['id', 'name'], [[1, ['a']]], 200, false, []],
	'object value'              => ['batch_rows', ['id', 'name'], [[1, new stdClass()]], 200, false, []],
	'bad row after good rows'   => ['batch_rows', ['id', 'name'], [[1, 'a'], [2, 'b'], [3]], 1, false, []],
]);

test('a rejected batch is logged when logging is on', function () {
	global $database_last_error;

	expect(db_insert_batch('bad name', ['id'], [[1]], 200, false, [], true, $this->conn))->toBeFalse()
		->and($database_last_error)->toBe('DB Insert Batch Failed!, Error: invalid table name');
});

test('without a connection the batch fails instead of running', function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$database_hostname = 'no_such_host';
	$database_port     = '0';
	$database_default  = 'none';
	$database_sessions = [];

	expect(db_insert_batch('batch_rows', ['id'], [[1]], 200, false, [], false))->toBeFalse();
});

test('uses the default connection when none is passed', function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$database_hostname = 'unit_test_host';
	$database_port     = '0';
	$database_default  = 'unit_test_db';
	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->conn;

	expect(db_insert_batch('batch_rows', ['id', 'name', 'note'], [[1, 'a', 'b']]))->toBeTrue()
		->and(db_insert_batch_test_rows($this->conn))->toBe([[1, 'a', 'b']]);
});

test('a failing chunk stops the batch and reports the rows already written', function () {
	$rows = [[1, 'a', null], [2, 'b', null], [1, 'duplicate', null], [4, 'd', null], [5, 'e', null]];

	expect(db_insert_batch('batch_rows', ['id', 'name', 'note'], $rows, 2, false, [], false, $this->conn))->toBeFalse()
		->and(count($this->conn->statements))->toBe(2)
		->and(db_insert_batch_test_rows($this->conn))->toBe([[1, 'a', null], [2, 'b', null]])
		->and(db_affected_rows($this->conn))->toBe(2);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
