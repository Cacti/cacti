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
 * The plugin operation lock of issue#9954 against a real MariaDB or MySQL
 * server.  A plugin's install page ends with bottom_footer(), whose db_close()
 * kills the shared connection; the lock must still release afterwards.
 *
 * CACTI_TEST_DB_HOST, _PORT, _USER and _PASS (or the CACTI_DQ_DB_* settings of
 * the changed-PHP workflow) select a disposable server.  The account needs
 * CREATE DATABASE; each test creates and drops its own database.  Without
 * either host the tests are skipped.
 */

require_once dirname(__DIR__) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/functions.php';
require_once dirname(__DIR__, 2) . '/lib/plugins.php';

// The changed-PHP workflow provisions its disposable MariaDB for the data query tests (CACTI_DQ_DB_*).
function plugin_lock_server() : array {
	$dq = !getenv('CACTI_TEST_DB_HOST');

	return [
		'host' => (string) getenv($dq ? 'CACTI_DQ_DB_HOST' : 'CACTI_TEST_DB_HOST'),
		'port' => (int) (getenv($dq ? 'CACTI_DQ_DB_PORT' : 'CACTI_TEST_DB_PORT') ?: 3306),
		'user' => getenv($dq ? 'CACTI_DQ_DB_USER' : 'CACTI_TEST_DB_USER') ?: 'root',
		'pass' => getenv($dq ? 'CACTI_DQ_DB_PASSWORD' : 'CACTI_TEST_DB_PASS') ?: '',
	];
}

function plugin_lock_pdo(string $database = '') : PDO {
	$server = plugin_lock_server();
	$dsn    = "mysql:host={$server['host']};port={$server['port']};charset=utf8mb4" . ($database != '' ? ";dbname=$database" : '');

	return new PDO($dsn, $server['user'], $server['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function plugin_lock_rows(PDO $pdo) : int {
	return (int) $pdo->query('SELECT COUNT(*) FROM process_locks')->fetchColumn();
}

$plugin_lock_globals = ['database_sessions', 'database_details', 'database_total_queries', 'database_hostname', 'database_username',
	'database_password', 'database_default', 'database_type', 'database_port', 'database_retries', 'database_ssl', 'database_ssl_key', 'database_ssl_cert', 'database_ssl_ca', 'database_ssl_capath',
	'database_ssl_verify_server_cert', 'database_persist'];

beforeEach(function () use ($plugin_lock_globals) {
	if (plugin_lock_server()['host'] === '' || !extension_loaded('pdo_mysql')) {
		test()->markTestSkipped('Set CACTI_TEST_DB_HOST (or CACTI_DQ_DB_HOST) to a disposable MariaDB server to run this test.');
	}

	$this->saved = [];

	foreach ($plugin_lock_globals as $name) {
		$this->saved[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
	}

	$server         = plugin_lock_server();
	$this->database = 'cacti_plugin_lock_' . getmypid();
	$this->admin    = plugin_lock_pdo();
	$this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");
	$this->admin->exec("CREATE DATABASE `{$this->database}`");
	$this->check = plugin_lock_pdo($this->database);

	// The lock table as cacti.sql creates it.
	$this->check->exec('CREATE TABLE `' . CactiProcessLock::TABLE . '` (
		`key_id` varchar(64) NOT NULL,
		`key_token` varchar(44) NOT NULL,
		`key_expiration` int(10) unsigned NOT NULL,
		PRIMARY KEY (`key_id`)
	) ENGINE=InnoDB');

	$GLOBALS['database_sessions']               = [];
	$GLOBALS['database_details']                = [];
	$GLOBALS['database_hostname']               = $server['host'];
	$GLOBALS['database_username']               = $server['user'];
	$GLOBALS['database_password']               = $server['pass'];
	$GLOBALS['database_default']                = $this->database;
	$GLOBALS['database_type']                   = 'mysql';
	$GLOBALS['database_port']                   = $server['port'];
	$GLOBALS['database_retries']                = 1;
	$GLOBALS['database_ssl']                    = false;
	$GLOBALS['database_ssl_key']                = '';
	$GLOBALS['database_ssl_cert']               = '';
	$GLOBALS['database_ssl_ca']                 = '';
	$GLOBALS['database_ssl_capath']             = '';
	$GLOBALS['database_ssl_verify_server_cert'] = true;
	$GLOBALS['database_persist']                = false;

	$this->shared = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database, 'mysql', $server['port'], 1);

	expect($this->shared)->toBeInstanceOf(PDO::class);

	$GLOBALS['database_total_queries'] = 7;
});

afterEach(function () {
	if (!isset($this->database)) {
		return;
	}

	$this->check                  = null;
	$this->shared                 = null;
	$this->lock                   = null;
	$this->second                 = null;
	$GLOBALS['database_sessions'] = [];
	$GLOBALS['database_details']  = [];
	$this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");

	foreach ($this->saved as $name => [$existed, $value]) {
		if ($existed) {
			$GLOBALS[$name] = $value;
		} else {
			unset($GLOBALS[$name]);
		}
	}
});

test('the plugin lock releases after a plugin page closes the shared database connection', function () {
	global $database_sessions;

	$key        = "{$GLOBALS['database_hostname']}:{$GLOBALS['database_port']}:{$GLOBALS['database_default']}";
	$this->lock = plugin_operation_lock('x');

	expect($this->lock)->toBeInstanceOf(CactiProcessLock::class)
		->and($this->lock->acquire())->toBeTrue()
		->and(plugin_lock_rows($this->check))->toBe(1)
		// the shared connection stays registered for the rest of the request
		->and($database_sessions[$key])->toBe($this->shared)
		->and($GLOBALS['database_total_queries'])->toBe(7)
		->and($GLOBALS['database_details'])->toHaveCount(1);

	// bottom_footer() ends here in a plugin's install or uninstall advisor
	db_close();

	expect($database_sessions[$key])->toBeNull();

	// the shutdown function of PluginInstaller::locked() releases next
	$this->lock->release();

	expect(plugin_lock_rows($this->check))->toBe(0);

	// a later operation in the same process connects again
	$GLOBALS['database_sessions'][$key] = $this->shared = db_connect_real($GLOBALS['database_hostname'], $GLOBALS['database_username'], $GLOBALS['database_password'], $GLOBALS['database_default'], 'mysql', $GLOBALS['database_port'], 1);
	$this->second                       = plugin_operation_lock('x');

	expect($this->second->acquire())->toBeTrue();

	$this->second->release();
});

test('a held plugin lock still refuses a second operation on its own connection', function () {
	$this->lock   = plugin_operation_lock('x');
	$this->second = plugin_operation_lock('x');

	expect($this->lock->acquire())->toBeTrue()
		->and($this->second->acquire())->toBeFalse();

	$this->lock->release();

	expect($this->second->acquire())->toBeTrue();

	$this->second->release();
});

test('the plugin lock is refused when its own connection cannot be opened', function () {
	global $database_sessions;

	$key                          = "{$GLOBALS['database_hostname']}:{$GLOBALS['database_port']}:{$GLOBALS['database_default']}";
	$GLOBALS['database_password'] = 'not-the-password';

	expect(plugin_operation_lock('x'))->toBeFalse()
		// the shared connection and the query count are left as they were
		->and($database_sessions[$key])->toBe($this->shared)
		->and($GLOBALS['database_details'])->toHaveCount(1);
});

test('the plugin lock is refused without a shared database connection', function () {
	$GLOBALS['database_sessions'] = [];

	expect(plugin_operation_lock('x'))->toBeFalse();
});

test('the plugin lock is refused when its connection settings are unusable', function () {
	global $database_sessions;

	$GLOBALS['database_port']                                                                       = 'not-a-port';
	$database_sessions["{$GLOBALS['database_hostname']}:not-a-port:{$GLOBALS['database_default']}"] = $this->shared;

	expect(plugin_operation_lock('x'))->toBeFalse();
});
