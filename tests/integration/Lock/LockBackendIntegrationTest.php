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

declare(strict_types = 1);

/*
 * Two real PHP processes contend for each lock store. The flock store uses
 * CACTI_LOCK_FLOCK_DIR (a shared volume in the Docker run) or a temporary
 * directory; the database stores need the disposable MariaDB database named
 * by CACTI_LOCK_DB_DSN and are skipped without it. Run through
 * tests/tools/run_lock_integration.sh.
 */

use Cacti\Lock\Backend\DatabaseBackend;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Key;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use Cacti\Tests\Helpers\Lock\LockProcess;
use Cacti\Tests\Helpers\Lock\TestDatabase;

require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/CactiProcessLock.php';
require_once dirname(__DIR__, 2) . '/Helpers/Lock/Autoload.php';

function lock_integration_env() : array {
	static $dir = null;

	$dir ??= getenv('CACTI_LOCK_FLOCK_DIR') ?: sys_get_temp_dir() . '/cacti-lock-it-' . getmypid();

	return ['CACTI_LOCK_FLOCK_DIR' => $dir];
}

function lock_integration_resource() : string {
	return 'cacti.it.' . bin2hex(random_bytes(6));
}

/**
 * Skips the dataset run of a store that needs the test database when there
 * is none. Pest's ->skip() cannot see the dataset value, so this stays in
 * the test body; the tests of the database store alone use ->skip().
 */
function lock_integration_requires(string $store) : void {
	if (in_array($store, ['database', 'named'], true) && TestDatabase::settings() === null) {
		test()->markTestSkipped('No lock test database (CACTI_LOCK_DB_DSN)');
	}
}

dataset('process stores', ['file', 'database', 'named']);

afterEach(function () {
	LockProcess::stopAll();
});

test('a second process is refused while the first holds the lock', function (string $store) {
	lock_integration_requires($store);
	$resource = lock_integration_resource();

	$holder = LockProcess::holder($store, $resource, 'try', 30, env: lock_integration_env());
	expect($holder->waitFor('ACQUIRED'))->toBeTrue($holder->output());

	$second = LockProcess::holder($store, $resource, 'try', 0, env: lock_integration_env());

	expect($second->wait())->toBe(3)
		->and($second->output())->toContain('BUSY');
})->with('process stores');

test('a blocking process takes the lock as soon as the holder releases it', function (string $store) {
	lock_integration_requires($store);
	$resource = lock_integration_resource();

	$holder = LockProcess::holder($store, $resource, 'try', 1.5, env: lock_integration_env());
	expect($holder->waitFor('ACQUIRED'))->toBeTrue($holder->output());

	$waiter = LockProcess::holder($store, $resource, 'wait', 0, env: lock_integration_env());

	expect($waiter->waitFor('ACQUIRED'))->toBeTrue($waiter->output())
		->and($holder->output())->toContain('RELEASED')
		->and($waiter->wait())->toBe(0);
})->with('process stores');

test('a holder killed with SIGKILL frees the lock at once', function (string $store) {
	lock_integration_requires($store);
	$resource = lock_integration_resource();

	$holder = LockProcess::holder($store, $resource, 'try', 60, env: lock_integration_env());
	expect($holder->waitFor('ACQUIRED'))->toBeTrue($holder->output());

	$holder->kill();

	$next = LockProcess::holder($store, $resource, 'try', 0, env: lock_integration_env());

	expect($next->wait())->toBe(0)
		->and($next->output())->toContain('ACQUIRED');
})->with(['file', 'named'])->skipOnWindows();

describe('the database store', function () {
	test('a database lock left by a killed holder is free once its lifetime ends', function () {
		$resource = lock_integration_resource();

		$holder = LockProcess::holder('database', $resource, 'try', 60, 5.0, lock_integration_env());
		expect($holder->waitFor('ACQUIRED'))->toBeTrue($holder->output());

		$holder->kill();

		$early = LockProcess::holder('database', $resource, 'try', 0, env: lock_integration_env());
		expect($early->wait())->toBe(3);

		sleep(7);

		$late = LockProcess::holder('database', $resource, 'try', 0, env: lock_integration_env());
		expect($late->wait())->toBe(0);
	})->skipOnWindows();

	test('refreshing keeps a database lock past its first lifetime', function () {
		$resource = lock_integration_resource();

		$holder = LockProcess::holder('database', $resource, 'extend', 5, 2.0, lock_integration_env());
		expect($holder->waitFor('ACQUIRED'))->toBeTrue($holder->output());

		sleep(4);

		$contender = LockProcess::holder('database', $resource, 'try', 0, env: lock_integration_env());

		expect($contender->wait())->toBe(3)
			->and($holder->wait())->toBe(0)
			->and($holder->output())->toContain('RELEASED');
	});

	test('the process lock table created by the installer works with the native store', function () {
		$pdo = TestDatabase::connect();
		$pdo->exec('DROP TABLE IF EXISTS process_locks');

		$schema = (string) file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');
		preg_match('/CREATE TABLE `process_locks` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $ddl);
		$pdo->exec($ddl[0]);

		$first  = CactiProcessLock::fromPdo($pdo, 'poller', 'master', 1);
		$second = CactiProcessLock::fromPdo(TestDatabase::connect(), 'poller', 'master', 1);

		expect($first->acquire())->toBeTrue()
			->and($second->acquire())->toBeFalse();

		$first->release();

		expect($second->acquire())->toBeTrue();

		$second->release();
	});

	test('a row left by the previous lock implementation is honoured until it expires, then taken over', function () {
		$pdo     = TestDatabase::connect();
		$backend = new DatabaseBackend($pdo, 'process_locks', 30.0);
		$key     = Key::named(CactiProcessLock::key('poller', 'master', 2));

		$pdo->exec('CREATE TABLE IF NOT EXISTS process_locks (key_id varchar(64) NOT NULL, key_token varchar(44) NOT NULL, key_expiration int(10) unsigned NOT NULL, PRIMARY KEY (key_id)) ENGINE=InnoDB');
		$insert = $pdo->prepare('REPLACE INTO process_locks (key_id, key_token, key_expiration) VALUES (?, ?, UNIX_TIMESTAMP() + 2)');
		$insert->execute([hash('sha256', $key->name), base64_encode(random_bytes(32))]);

		expect($backend->claim($key, Mode::Exclusive, Wait::no(), null))->toBeNull();

		sleep(3);

		expect($backend->claim($key, Mode::Exclusive, Wait::no(), null))->not->toBeNull()
			->and($backend->holds($key))->toBeTrue()
			->and($backend->release($key))->toBeTrue();
	});

	test('one claim statement takes a free row, keeps a held one and takes over a lapsed one', function (string $assignment) {
		$pdo     = TestDatabase::connect();

		if ($assignment === 'simultaneous') {
			// SIMULTANEOUS_ASSIGNMENT is a MariaDB sql_mode; MySQL rejects it.
			if (!str_contains(strtolower((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION)), 'mariadb')) {
				test()->markTestSkipped('SIMULTANEOUS_ASSIGNMENT is MariaDB only');
			}

			$pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',SIMULTANEOUS_ASSIGNMENT')");
		}

		$pdo->exec('DROP TABLE IF EXISTS cacti_locks_claim');
		$backend = new DatabaseBackend($pdo, 'cacti_locks_claim');
		$name    = lock_integration_resource();
		$first   = Key::named($name);
		$second  = Key::named($name);

		expect($backend->claim($first, Mode::Exclusive, Wait::no(), 30.0))->not->toBeNull()
			->and($backend->claim($first, Mode::Exclusive, Wait::no(), 60.0))->not->toBeNull()
			->and((int) $pdo->query('SELECT key_expiration - UNIX_TIMESTAMP() FROM cacti_locks_claim')->fetchColumn())->toBeGreaterThanOrEqual(60)
			->and($backend->claim($second, Mode::Exclusive, Wait::no(), 30.0))->toBeNull()
			->and($pdo->query('SELECT key_token FROM cacti_locks_claim')->fetchColumn())->toBe($first->token);

		$pdo->exec('UPDATE cacti_locks_claim SET key_expiration = UNIX_TIMESTAMP()');

		expect($backend->claim($second, Mode::Exclusive, Wait::no(), 30.0))->not->toBeNull()
			->and($pdo->query('SELECT key_token FROM cacti_locks_claim')->fetchColumn())->toBe($second->token)
			->and($backend->renew($first, 30.0))->toBeNull()
			->and($backend->release($second))->toBeTrue();

		$pdo->exec('DROP TABLE cacti_locks_claim');
	})->with(['in order', 'simultaneous']);

	test('the database backend creates its table on a real server, but not inside a transaction', function () {
		$pdo     = TestDatabase::connect();
		$pdo->exec('DROP TABLE IF EXISTS cacti_locks_it');
		$backend = new DatabaseBackend($pdo, 'cacti_locks_it');
		$key     = Key::named(lock_integration_resource());

		$pdo->beginTransaction();

		expect(fn () => $backend->claim($key, Mode::Exclusive, Wait::no(), null))->toThrow(LockBackendFailure::class);

		$pdo->rollBack();

		expect($backend->claim($key, Mode::Exclusive, Wait::no(), null))->not->toBeNull()
			->and($backend->holds($key))->toBeTrue()
			// MySQL 8.0.19 and later report integer types without a display width.
			->and($pdo->query('SHOW CREATE TABLE cacti_locks_it')->fetchColumn(1))->toMatch('/`key_expiration` int(\(10\))? unsigned NOT NULL/');

		$backend->release($key);
		$pdo->exec('DROP TABLE cacti_locks_it');
	});
})->skip(fn () : bool => TestDatabase::settings() === null, 'No lock test database (CACTI_LOCK_DB_DSN)');
