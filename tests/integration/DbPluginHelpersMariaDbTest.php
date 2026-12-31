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
 * The plugin database helpers of issue#9106 against a real MariaDB or MySQL
 * server: bound IN lists, batched inserts with their MySQL affected-row
 * counts, LIKE escaping, and settings state shared between connections.
 *
 * CACTI_TEST_DB_HOST, _PORT, _USER and _PASS select a disposable server.  The
 * account needs CREATE DATABASE; each test creates and drops its own database.
 * Without CACTI_TEST_DB_HOST the tests are skipped.
 */

require_once dirname(__DIR__) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/functions.php';

function db_plugin_helpers_server() : array {
	return [
		'host' => getenv('CACTI_TEST_DB_HOST') ?: '',
		'port' => (int) (getenv('CACTI_TEST_DB_PORT') ?: 3306),
		'user' => getenv('CACTI_TEST_DB_USER') ?: 'root',
		'pass' => getenv('CACTI_TEST_DB_PASS') ?: '',
	];
}

function db_plugin_helpers_pdo(string $database = '') : PDO {
	$server = db_plugin_helpers_server();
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
	$this->cli_cache  = $config[OPTIONS_CLI] ?? null;

	$this->database = 'cacti_db_helpers_' . getmypid();
	$this->admin    = db_plugin_helpers_pdo();
	$this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");
	$this->admin->exec("CREATE DATABASE `{$this->database}`");

	$server = db_plugin_helpers_server();
	$conn   = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database, 'mysql', $server['port'], 1);

	expect($conn)->toBeInstanceOf(PDO::class);

	$database_hostname = $server['host'];
	$database_port     = $server['port'];
	$database_default  = $this->database;

	$this->conn = $conn;

	// A separate session, as another process would have.
	$this->other = db_plugin_helpers_pdo($this->database);

	$this->other->exec('CREATE TABLE batch_rows (
		id INT UNSIGNED NOT NULL PRIMARY KEY,
		name VARCHAR(64) NOT NULL,
		note VARCHAR(64) NULL,
		hits INT NOT NULL DEFAULT 0
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

	$this->other->exec("CREATE TABLE settings (
		name VARCHAR(75) NOT NULL PRIMARY KEY,
		value VARCHAR(4096) NOT NULL DEFAULT ''
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	$config[OPTIONS_CLI] = [];
})->skip(fn () => getenv('CACTI_TEST_DB_HOST') === false || !extension_loaded('pdo_mysql'), 'Set CACTI_TEST_DB_HOST to a disposable MariaDB server to run this test.');

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!isset($this->database)) {
		return;
	}

	db_close($this->conn);
	$this->other = null;
	$this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
	$config[OPTIONS_CLI]                                                        = $this->cli_cache;
});

function db_plugin_helpers_rows(PDO $conn) : array {
	return $conn->query('SELECT id, name, note, hits FROM batch_rows ORDER BY id')->fetchAll(PDO::FETCH_NUM);
}

test('db_in_params binds quoted strings and filtered ids against MariaDB', function () {
	$this->other->exec("INSERT INTO batch_rows (id, name) VALUES (1, 'O''Brien'), (2, 'back\\\\slash'), (3, 'plain'), (4, '1'' OR ''1''=''1')");

	[$in, $params] = db_in_params(["O'Brien", 'back\\slash', "1' OR '1'='1"], false);

	expect(array_column(db_fetch_assoc_prepared("SELECT id FROM batch_rows WHERE name IN ($in) ORDER BY id", $params), 'id'))->toBe([1, 2, 4]);

	[$in, $params] = db_in_params(['3', '1) OR (1=1', 'abc', 3]);

	expect(array_column(db_fetch_assoc_prepared("SELECT id FROM batch_rows WHERE id IN ($in)", $params), 'id'))->toBe([3]);

	// The empty result is meant to be skipped; run unchecked it is an error, never a match.
	[$in, $params] = db_in_params(['abc']);

	expect($in)->toBe('')
		->and(db_fetch_assoc_prepared("SELECT id FROM batch_rows WHERE id NOT IN ($in)", $params, false))->toBeFalse();
});

test('db_like_escape makes wildcards match literally against MariaDB', function () {
	$this->other->exec("INSERT INTO batch_rows (id, name) VALUES (1, '100%'), (2, '1000'), (3, 'a_b'), (4, 'axb'), (5, 'c\\\\d')");

	$match = fn ($value) => array_column(db_fetch_assoc_prepared('SELECT id FROM batch_rows WHERE name LIKE ? ORDER BY id', ['%' . db_like_escape($value) . '%']), 'id');

	expect($match('0%'))->toBe([1])
		->and($match('a_b'))->toBe([3])
		->and($match('c\\d'))->toBe([5]);
});

test('db_insert_batch writes quotes, NULLs and keyed rows unchanged', function () {
	$rows = [
		[1, "O'Brien", null, 0],
		['id' => 2, 'name' => "'); DROP TABLE batch_rows; --", 'note' => 'a"b', 'hits' => 5],
		[3, 'back\\slash', 'ünïcödé', 7],
	];

	expect(db_insert_batch('batch_rows', ['id', 'name', 'note', 'hits'], $rows))->toBeTrue()
		->and(db_affected_rows())->toBe(3)
		->and(db_plugin_helpers_rows($this->other))->toBe([
			[1, "O'Brien", null, 0],
			[2, "'); DROP TABLE batch_rows; --", 'a"b', 5],
			[3, 'back\\slash', 'ünïcödé', 7],
		]);
});

test('db_insert_batch writes every row across chunk boundaries', function (int $count, int $chunk) {
	$rows = [];

	for ($i = 1; $i <= $count; $i++) {
		$rows[] = [$i, "row $i"];
	}

	expect(db_insert_batch('batch_rows', ['id', 'name'], $rows, $chunk))->toBeTrue()
		->and(db_affected_rows())->toBe($count)
		->and((int) $this->other->query('SELECT COUNT(*) FROM batch_rows')->fetchColumn())->toBe($count)
		->and((int) $this->other->query('SELECT MAX(id) FROM batch_rows')->fetchColumn())->toBe($count);
})->with([
	'one under' => [199, 200],
	'exact'     => [200, 200],
	'one over'  => [201, 200],
	'chunk 1'   => [3, 1],
	'chunk 7'   => [50, 7],
]);

test('ON DUPLICATE KEY UPDATE changes only the listed columns and counts like MySQL', function () {
	$this->other->exec("INSERT INTO batch_rows (id, name, note, hits) VALUES (1, 'one', 'keep', 1), (2, 'two', 'keep', 2)");

	$rows = [[1, 'ONE', 'drop', 10], [2, 'two', 'drop', 2], [3, 'three', 'new', 3]];

	expect(db_insert_batch('batch_rows', ['id', 'name', 'note', 'hits'], $rows, 2, false, ['name', 'hits']))->toBeTrue()
		// 2 for the changed row, 1 for the matched unchanged row (FOUND_ROWS), 1 for the insert
		->and(db_affected_rows())->toBe(4)
		->and(db_plugin_helpers_rows($this->other))->toBe([
			[1, 'ONE', 'keep', 10],
			[2, 'two', 'keep', 2],
			[3, 'three', 'new', 3],
		]);
});

test('REPLACE swaps whole rows and counts a replaced row as 2', function () {
	$this->other->exec("INSERT INTO batch_rows (id, name, note, hits) VALUES (1, 'one', 'gone', 9)");

	expect(db_insert_batch('batch_rows', ['id', 'name'], [[1, 'uno'], [2, 'dos']], 200, true))->toBeTrue()
		->and(db_affected_rows())->toBe(3)
		->and(db_plugin_helpers_rows($this->other))->toBe([[1, 'uno', null, 0], [2, 'dos', null, 0]]);
});

test('db_insert_batch rejects unsafe identifiers without touching the database', function () {
	$this->other->exec("INSERT INTO batch_rows (id, name) VALUES (1, 'kept')");

	expect(db_insert_batch('batch_rows` ; DROP TABLE batch_rows; --', ['id'], [[2]], 200, false, [], false))->toBeFalse()
		->and(db_insert_batch('batch_rows', ['id', 'name`) VALUES (9, 9); --'], [[2, 'x']], 200, false, [], false))->toBeFalse()
		->and(db_insert_batch('batch_rows', ['id', 'name'], [[2, 'x']], 200, false, ['name = 0, hits'], false))->toBeFalse()
		->and(db_plugin_helpers_rows($this->other))->toBe([[1, 'kept', null, 0]]);
});

test('a failing chunk leaves earlier chunks written unless the caller uses a transaction', function () {
	$rows = [[1, 'a'], [2, 'b'], [1, 'duplicate'], [4, 'd'], [5, 'e']];

	expect(db_insert_batch('batch_rows', ['id', 'name'], $rows, 2, false, [], false))->toBeFalse()
		->and(db_affected_rows())->toBe(2)
		->and(count(db_plugin_helpers_rows($this->other)))->toBe(2);

	$this->other->exec('DELETE FROM batch_rows');

	db_begin_transaction();
	expect(db_insert_batch('batch_rows', ['id', 'name'], $rows, 2, false, [], false))->toBeFalse();
	db_rollback_transaction();

	expect(db_plugin_helpers_rows($this->other))->toBe([]);
});

test('a deadlock inside a transaction fails the batch instead of committing the rest', function () {
	$this->other->exec('CREATE TABLE deadlock_rows (id INT PRIMARY KEY) ENGINE=InnoDB');

	$flag = sys_get_temp_dir() . '/cacti_db_helpers_deadlock_' . getmypid();

	if (file_exists($flag)) {
		unlink($flag);
	}

	/*
	 * A second session inserts many rows, so InnoDB picks this smaller
	 * transaction as the deadlock victim, then waits on a row this one holds.
	 * It reads the server from the CACTI_TEST_DB_* environment it inherits.
	 */
	$child = <<<'PHP'
		[$database, $flag] = array_slice($argv, 1);
		$b = new PDO('mysql:host=' . getenv('CACTI_TEST_DB_HOST') . ';port=' . (getenv('CACTI_TEST_DB_PORT') ?: 3306) . ";dbname=$database", getenv('CACTI_TEST_DB_USER') ?: 'root', getenv('CACTI_TEST_DB_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$b->beginTransaction();
		$b->exec('INSERT INTO deadlock_rows VALUES ' . implode(',', array_map(fn ($i) => "($i)", range(1000, 1100))));
		touch($flag);
		sleep(1);
		try {
			$b->exec('INSERT INTO deadlock_rows VALUES (1)');
		} catch (PDOException $e) {
		}
		$b->rollBack();
		PHP;

	$proc = proc_open([PHP_BINARY, '-r', $child, '--', $this->database, $flag], [], $pipes);

	for ($wait = 0; $wait < 100 && !file_exists($flag); $wait++) {
		usleep(100000);
	}

	expect($flag)->toBeFile();

	global $config;

	// db_insert_batch() logs the failed chunk; give cacti_log() a base path.
	$base_path           = $config['base_path'] ?? null;
	$config['base_path'] = sys_get_temp_dir() . '/cacti_db_helpers_log_' . getmypid();

	if (!is_dir($config['base_path'] . '/log')) {
		mkdir($config['base_path'] . '/log', 0700, true);
	}

	db_begin_transaction();
	// The first chunk writes 1 and 2; the second waits on 1050, then deadlocks.
	$result = db_insert_batch('deadlock_rows', ['id'], [[1], [2], [1050], [3]], 2);

	// The server already rolled back; MySQL's PDO then has no transaction to end.
	global $database_sessions, $database_hostname, $database_port, $database_default;

	if ($database_sessions["$database_hostname:$database_port:$database_default"]->inTransaction()) {
		db_rollback_transaction();
	}

	proc_close($proc);

	$config['base_path'] = $base_path;

	if (file_exists($flag)) {
		unlink($flag);
	}

	expect($result)->toBeFalse()
		->and((int) $this->other->query('SELECT COUNT(*) FROM deadlock_rows')->fetchColumn())->toBe(0);
});

test('a forced read sees a setting another session changed after it was cached', function () {
	$this->other->exec("INSERT INTO settings (name, value) VALUES ('helper_state', 'idle')");

	expect(read_config_option('helper_state'))->toBe('idle');

	$this->other->exec("UPDATE settings SET value = 'running' WHERE name = 'helper_state'");

	expect(read_config_option('helper_state'))->toBe('idle')
		->and(read_config_option('helper_state', true))->toBe('running');
});

test('set_config_option_if_exists updates only an existing setting', function () {
	$this->other->exec("INSERT INTO settings (name, value) VALUES ('helper_state', 'idle')");

	expect(set_config_option_if_exists('helper_state', 'running'))->toBeTrue()
		// The value is unchanged, so only FOUND_ROWS makes this row count.
		->and(set_config_option_if_exists('helper_state', 'running'))->toBeTrue()
		->and($this->other->query("SELECT value FROM settings WHERE name = 'helper_state'")->fetchColumn())->toBe('running');

	$this->other->exec("DELETE FROM settings WHERE name = 'helper_state'");

	expect(set_config_option_if_exists('helper_state', 'done'))->toBeFalse()
		->and(set_config_option_if_exists('helper_missing', 'x'))->toBeFalse()
		->and((int) $this->other->query('SELECT COUNT(*) FROM settings')->fetchColumn())->toBe(0);
});
