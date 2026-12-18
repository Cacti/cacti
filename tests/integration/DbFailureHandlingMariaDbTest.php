<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * lib/database.php against a real MariaDB or MySQL server: what the helpers
 * return when a statement fails, a deadlock inside a transaction, and helpers
 * that are asked about a connection other than the default one.
 *
 * HELPER_DB_HOST, _PORT, _USER and _PASSWORD select a disposable server.  The
 * account needs CREATE DATABASE; each test creates and drops two databases of
 * its own.  Without HELPER_DB_HOST the tests are skipped.
 */

namespace DbFailureHandlingMariaDbTest;

use PDO;

require_once dirname(__DIR__, 2) . '/lib/database.php';

function server() : array {
	return [
		'host' => getenv('HELPER_DB_HOST') ?: '',
		'port' => (int) (getenv('HELPER_DB_PORT') ?: 3306),
		'user' => getenv('HELPER_DB_USER') ?: 'root',
		'pass' => getenv('HELPER_DB_PASSWORD') ?: '',
	];
}

function admin() : PDO {
	$server = server();

	return new PDO("mysql:host={$server['host']};port={$server['port']};charset=utf8mb4", $server['user'], $server['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function connect(string $database) : mixed {
	$server = server();

	return \db_connect_real($server['host'], $server['user'], $server['pass'], $database, 'mysql', $server['port'], 1);
}

function value(string $database, int $id) : mixed {
	return admin()->query("SELECT v FROM `$database`.`counter` WHERE id = $id")->fetchColumn(); // NOSONAR the database name is made by the test
}

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (getenv('HELPER_DB_HOST') === false || !extension_loaded('pdo_mysql')) {
		test()->markTestSkipped('Set HELPER_DB_HOST to a disposable MariaDB server to run this test.');
	}

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];
	$this->cli_cache  = $config['config_options_array'] ?? null;
	$this->base_path  = $config['base_path'] ?? null;

	$this->database = 'cacti_db_failure_' . getmypid();
	$this->second   = $this->database . '_2';
	$this->admin    = admin();

	foreach ([$this->database, $this->second] as $name) {
		$this->admin->exec("DROP DATABASE IF EXISTS `$name`");
		$this->admin->exec("CREATE DATABASE `$name`");
		$this->admin->exec("CREATE TABLE `$name`.`counter` (id INT UNSIGNED NOT NULL PRIMARY KEY, v INT NOT NULL DEFAULT 0) ENGINE=InnoDB");
		$this->admin->exec("CREATE TABLE `$name`.`settings` (name VARCHAR(75) NOT NULL PRIMARY KEY, value VARCHAR(4096) NOT NULL DEFAULT '') ENGINE=InnoDB");
		$this->admin->exec("CREATE TABLE `$name`.`note` (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL DEFAULT '') ENGINE=InnoDB");
		$this->admin->exec("INSERT INTO `$name`.`counter` (id, v) VALUES (1, 0), (2, 0)");
	}

	$this->admin->exec("INSERT INTO `{$this->database}`.`note` (id, name) VALUES (1, 'default')");
	$this->admin->exec("INSERT INTO `{$this->second}`.`note` (id, name) VALUES (1, 'second')");
	$this->admin->exec("CREATE TABLE `{$this->second}`.`only_second` (id INT) ENGINE=InnoDB");

	$database_sessions = [];
	$server            = server();
	$this->conn        = connect($this->database);
	$this->other       = connect($this->second);

	expect($this->conn)->toBeInstanceOf(PDO::class)
		->and($this->other)->toBeInstanceOf(PDO::class);

	$database_hostname = $server['host'];
	$database_port     = $server['port'];
	$database_default  = $this->database;

	$config['config_options_array'] = [];
	$config['base_path']            = dirname(__DIR__, 2);

	// as a CLI script: sql_save() raises its messages without a session
	$this->no_http_headers      = $GLOBALS['no_http_headers'] ?? null;
	$GLOBALS['no_http_headers'] = true;
});

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!isset($this->database)) {
		return;
	}

	$this->conn = $this->other = null;

	foreach ([$this->database, $this->second] as $name) {
		$this->admin->exec("DROP DATABASE IF EXISTS `$name`");
	}

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
	$config['config_options_array'] = $this->cli_cache;
	$config['base_path']            = $this->base_path;
	$GLOBALS['no_http_headers']     = $this->no_http_headers;
});

describe('a deadlock inside a transaction', function () {
	it('fails the statement instead of running it again outside the transaction', function () {
		expect(\db_begin_transaction())->toBeTrue()
			->and(\db_execute('UPDATE counter SET v = v + 1 WHERE id = 1'))->toBeTrue();

		// Another session that has written more rows, so InnoDB picks this one as the victim.
		$server = server();
		$other  = <<<'PHP'
			[$host, $port, $user, $pass, $database] = array_slice($argv, 1);
			$db = new PDO("mysql:host=$host;port=$port;dbname=$database", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
			$db->beginTransaction();
			for ($i = 0; $i < 100; $i++) {
				$db->exec("INSERT INTO note (name) VALUES ('weight')");
			}
			$db->exec('UPDATE counter SET v = v + 1 WHERE id = 2');
			usleep(500000);
			$db->exec('UPDATE counter SET v = v + 1 WHERE id = 1');
			$db->rollBack();
			PHP;

		$process = proc_open([PHP_BINARY, '-r', $other, '--', $server['host'], (string) $server['port'], $server['user'], $server['pass'], $this->database], [], $pipes);

		// wait until it holds the second row, then ask for it as well
		for ($i = 0; $i < 100 && !$this->admin->query('SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_rows_modified > 100')->fetchColumn(); $i++) {
			usleep(100000);
		}

		$result = \db_execute('UPDATE counter SET v = v + 100 WHERE id = 2');
		$error  = $GLOBALS['database_last_error'];

		expect(proc_close($process))->toBe(0);

		\db_rollback_transaction();

		// The server rolled the transaction back: none of its statements may be committed.
		expect($result)->toBeFalse()
			->and($error)->toContain('1213')
			->and(value($this->database, 1))->toBe(0)
			->and(value($this->database, 2))->toBe(0);
	});
});

describe('a statement that fails', function () {
	beforeEach(function () {
		$this->admin->exec("CREATE TRIGGER `{$this->database}`.`refuse_note` BEFORE INSERT ON `{$this->database}`.`note` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
	});

	it('is not reported as a saved row by sql_save', function () {
		expect(\sql_save(['id' => 5, 'name' => 'refused'], 'note'))->toBeFalse()
			->and(\sql_save(['id' => 0, 'name' => 'refused'], 'note'))->toBeFalse();
	});

	it('is not reported as an insert id by db_replace', function () {
		// a successful insert first, whose id must not be returned for the failed one
		$this->admin->exec("CREATE TABLE `{$this->database}`.`stamp` (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB");

		expect(\db_execute('INSERT INTO stamp () VALUES ()'))->toBeTrue()
			->and(\db_fetch_insert_id())->toBe('1');

		expect(\db_replace('note', ['id' => 0, 'name' => "'refused'"], 'id'))->toBeFalse();
	});
});

describe('a table name', function () {
	it('that is not an identifier is refused by sql_save and db_replace', function (string $table) {
		$GLOBALS['database_last_error'] = '';

		// refused before any statement is sent, so the server reports no error
		expect(\db_table_exists($table))->toBeFalse()
			->and(\sql_save(['id' => 9, 'name' => 'x'], $table))->toBeFalse()
			->and(\sql_save([], $table))->toBeFalse()
			->and(\db_replace($table, ['id' => 9], 'id'))->toBeFalse()
			->and($GLOBALS['database_last_error'])->toBe('')
			->and(admin()->query("SELECT COUNT(*) FROM `{$this->database}`.`note` WHERE id = 9")->fetchColumn())->toBe(0);
	})->with([
		'with a space'       => ['note note'],
		'with a parenthesis' => ['note()'],
	]);

	it('that is a reserved word is quoted by db_replace', function () {
		$this->admin->exec("CREATE TABLE `{$this->database}`.`order` (id INT UNSIGNED NOT NULL PRIMARY KEY, name VARCHAR(20) NOT NULL DEFAULT '') ENGINE=InnoDB");

		\db_replace('order', ['id' => 4, 'name' => "'kept'"], 'id');

		expect(admin()->query("SELECT name FROM `{$this->database}`.`order` WHERE id = 4")->fetchColumn())->toBe('kept');
	});
});

describe('server variables', function () {
	it('are looked up by a name that is bound, not written into the statement', function (string $function) {
		$GLOBALS['database_last_error'] = '';

		// a quote in the name is part of the name, and finds nothing
		expect($function('version'))->toBeString()->not->toBe('')
			->and($function("version'"))->toBeFalse()
			->and($GLOBALS['database_last_error'])->toBe('');
	})->with(['db_get_global_variable', 'db_get_session_variable']);
});

describe('helpers asked about another connection', function () {
	it('cacti_fetch_by_id reads from the connection it is given', function () {
		expect(\cacti_fetch_by_id('note', 1, ['name'], 'id', $this->other))->toBe(['name' => 'second'])
			->and(\cacti_fetch_by_id('note', 1, ['name']))->toBe(['name' => 'default']);
	});

	it('db_get_default_database names the database of the connection', function () {
		expect(\db_get_default_database())->toBe($this->database)
			->and(\db_get_default_database($this->other))->toBe($this->second);
	});

	it('db_table_exists does not answer for one connection from another', function () {
		$table = 'only_second';

		expect(\db_table_exists($table, true, $this->conn))->toBeFalse()
			->and(\db_table_exists($table, true, $this->other))->toBeTrue()
			->and(\db_table_exists("{$this->second}.$table"))->toBeTrue()
			->and(\db_table_exists("{$this->database}.$table"))->toBeFalse();
	});

	it('db_column_exists does not answer for one connection from another', function () {
		$this->admin->exec("ALTER TABLE `{$this->second}`.`counter` ADD COLUMN only_second INT");

		expect(\db_column_exists('counter', 'only_second', true, $this->conn))->toBeFalse()
			->and(\db_column_exists('counter', 'only_second', true, $this->other))->toBeTrue();
	});
});

describe('schema helpers', function () {
	it('db_remove_column fails for a table that cannot be read', function () {
		expect(\db_remove_column('no_such_table', 'v', false))->toBeFalse();
	});
});

describe('statements that cannot be prepared', function () {
	it('fail in execute, as Cacti connections emulate prepares', function () {
		expect($this->conn->getAttribute(PDO::ATTR_EMULATE_PREPARES))->toBe(1)
			->and(\db_execute('SELEC broken', false))->toBeFalse()
			->and($GLOBALS['database_last_error'])->toContain('1064');
	});
});
