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
 * The resource cache retry of issue#9243 against a real MariaDB or MySQL
 * server.  A trigger rejects one cache row update, as a transient database
 * error would, and a second trigger records every row the producer writes.
 *
 * CACTI_TEST_DB_HOST, _PORT, _USER and _PASS (or the CACTI_DQ_DB_* settings of
 * the changed-PHP workflow) select a disposable server.  The
 * account needs CREATE DATABASE and TRIGGER; each test creates and drops its
 * own database.  Without either host the tests are skipped.
 */

require_once dirname(__DIR__) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/functions.php';
require_once dirname(__DIR__, 2) . '/lib/poller.php';

// The changed-PHP workflow provisions its disposable MariaDB for the data query tests (CACTI_DQ_DB_*).
function resource_cache_retry_server() : array {
	$dq = !getenv('CACTI_TEST_DB_HOST');

	return [
		'host' => (string) getenv($dq ? 'CACTI_DQ_DB_HOST' : 'CACTI_TEST_DB_HOST'),
		'port' => (int) (getenv($dq ? 'CACTI_DQ_DB_PORT' : 'CACTI_TEST_DB_PORT') ?: 3306),
		'user' => getenv($dq ? 'CACTI_DQ_DB_USER' : 'CACTI_TEST_DB_USER') ?: 'root',
		'pass' => getenv($dq ? 'CACTI_DQ_DB_PASSWORD' : 'CACTI_TEST_DB_PASS') ?: '',
	];
}

function resource_cache_retry_pdo(string $database = '') : PDO {
	$server = resource_cache_retry_server();
	$dsn    = "mysql:host={$server['host']};port={$server['port']};charset=utf8mb4" . ($database != '' ? ";dbname=$database" : '');

	return new PDO($dsn, $server['user'], $server['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (resource_cache_retry_server()['host'] === '' || !extension_loaded('pdo_mysql')) {
		return;
	}

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];
	$this->cli_cache  = $config[OPTIONS_CLI] ?? null;

	$this->database = 'cacti_resource_retry_' . getmypid();
	$this->admin    = resource_cache_retry_pdo();
	$this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");
	$this->admin->exec("CREATE DATABASE `{$this->database}`");

	$server = resource_cache_retry_server();
	$conn   = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database, 'mysql', $server['port'], 1);

	expect($conn)->toBeInstanceOf(PDO::class);

	$database_hostname = $server['host'];
	$database_port     = $server['port'];
	$database_default  = $this->database;

	$this->conn  = $conn;
	$this->other = resource_cache_retry_pdo($this->database);

	$this->other->exec("CREATE TABLE settings (
		name VARCHAR(75) NOT NULL PRIMARY KEY,
		value VARCHAR(4096) NOT NULL DEFAULT ''
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	// As in cacti.sql.
	$this->other->exec("CREATE TABLE poller_resource_cache (
		id int(10) unsigned NOT NULL AUTO_INCREMENT,
		resource_type varchar(20) default NULL,
		md5sum varchar(32) default NULL,
		`path` varchar(191) default NULL,
		update_time timestamp NOT NULL default '2000-01-01 00:00:00',
		contents longblob,
		attributes INT unsigned default '0',
		PRIMARY KEY (id),
		UNIQUE KEY `path` (`path`)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic");

	// MyISAM keeps the log row when a failed statement is rolled back.
	$this->other->exec('CREATE TABLE resource_writes (id INT AUTO_INCREMENT PRIMARY KEY, `path` VARCHAR(191) NOT NULL) ENGINE=MyISAM');

	// BEFORE INSERT also fires for a row that ON DUPLICATE KEY UPDATE turns into an update.
	$this->other->exec('CREATE TRIGGER resource_write_log BEFORE INSERT ON poller_resource_cache
		FOR EACH ROW INSERT INTO resource_writes (`path`) VALUES (NEW.`path`)');

	$config[OPTIONS_CLI] = ['log_destination' => '0', 'log_verbosity' => '1'];

	$this->type     = 'retry_' . getmypid();
	$this->relative = 'cache/' . $this->type;
	$this->path     = CACTI_PATH_BASE . '/' . $this->relative;
	mkdir($this->path, 0700);
	file_put_contents($this->path . '/changing.txt', 'first version');
	file_put_contents($this->path . '/steady.txt', 'unchanged');
})->skip(fn () => resource_cache_retry_server()['host'] === '' || !extension_loaded('pdo_mysql'), 'Set CACTI_TEST_DB_HOST (or CACTI_DQ_DB_HOST) to a disposable MariaDB server to run this test.');

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!isset($this->database)) {
		return;
	}

	foreach (['changing.txt', 'steady.txt'] as $file) {
		if (is_file($this->path . '/' . $file)) {
			unlink($this->path . '/' . $file);
		}
	}

	if (is_dir($this->path)) {
		rmdir($this->path);
	}

	db_close($this->conn);
	$this->other = null;
	$this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
	$config[OPTIONS_CLI]                                                        = $this->cli_cache;
});

function resource_cache_retry_writes(PDO $conn) : array {
	$writes = $conn->query('SELECT `path` FROM resource_writes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
	$conn->exec('DELETE FROM resource_writes');

	return $writes;
}

function resource_cache_retry_row(PDO $conn, string $path) : array|false {
	$query = $conn->prepare('SELECT md5sum, contents FROM poller_resource_cache WHERE `path` = ?');
	$query->execute([$path]);

	return $query->fetch(PDO::FETCH_ASSOC);
}

test('a file whose save failed once is saved on the next scan without rewriting unchanged files', function () {
	$changing = $this->relative . '/changing.txt';
	$steady   = $this->relative . '/steady.txt';

	cache_in_path($this->path, $this->type);
	expect(resource_cache_retry_writes($this->other))->toEqualCanonicalizing([$changing, $steady])
		->and(resource_cache_retry_row($this->other, $changing)['md5sum'])->toBe(md5('first version'));

	// A transient error rejects the next update of one row.
	$this->other->exec("CREATE TRIGGER resource_transient_failure BEFORE UPDATE ON poller_resource_cache
		FOR EACH ROW BEGIN
			IF NEW.`path` = '$changing' THEN
				SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'transient failure';
			END IF;
		END");

	file_put_contents($this->path . '/changing.txt', 'second version');
	@cache_in_path($this->path, $this->type);
	expect(resource_cache_retry_row($this->other, $changing)['md5sum'])->toBe(md5('first version'));

	$this->other->exec('DROP TRIGGER resource_transient_failure');
	resource_cache_retry_writes($this->other);

	// Nothing else changes before the next scan.
	cache_in_path($this->path, $this->type);
	expect(resource_cache_retry_row($this->other, $changing))->toBe(['md5sum' => md5('second version'), 'contents' => base64_encode('second version')])
		->and(resource_cache_retry_writes($this->other))->toBe([$changing])
		->and(read_config_option('md5dirsum_' . $this->type, true))->toBe(md5sum_path($this->path));

	// Once everything is saved, an unchanged directory is not scanned again.
	cache_in_path($this->path, $this->type);
	expect(resource_cache_retry_writes($this->other))->toBe([]);
});

test('a save that keeps failing is retried each scan without rewriting the files already saved', function () {
	$changing = $this->relative . '/changing.txt';

	cache_in_path($this->path, $this->type);
	resource_cache_retry_writes($this->other);

	$this->other->exec("CREATE TRIGGER resource_persistent_failure BEFORE UPDATE ON poller_resource_cache
		FOR EACH ROW BEGIN
			IF NEW.`path` = '$changing' THEN
				SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'persistent failure';
			END IF;
		END");

	file_put_contents($this->path . '/changing.txt', 'second version');

	for ($scan = 1; $scan <= 3; $scan++) {
		@cache_in_path($this->path, $this->type);
		expect(resource_cache_retry_writes($this->other))->toBe([$changing]);
	}

	expect(resource_cache_retry_row($this->other, $changing)['md5sum'])->toBe(md5('first version'));
});
