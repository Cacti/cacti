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

use Cacti\Lock\Backend\DatabaseBackend;
use Cacti\Lock\Backend\SqlDialect;
use Cacti\Lock\Backend\StrictErrors;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Key;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use Cacti\Tests\Helpers\Lock\ManualClock;
use Cacti\Tests\Helpers\Lock\UnsupportedDriverPdo;

require_once dirname(__DIR__, 3) . '/Helpers/Lock/Autoload.php';

mutates(DatabaseBackend::class, SqlDialect::class, StrictErrors::class);

/**
 * @return array{key_token: string, key_expiration: int}|false
 */
function database_row(PDO $pdo, string $name, string $table = 'cacti_locks') : array|false {
	$row = $pdo->query("SELECT key_token, key_expiration FROM $table WHERE key_id = '" . hash('sha256', $name) . "'")->fetch(PDO::FETCH_ASSOC);

	return $row === false ? false : ['key_token' => (string) $row['key_token'], 'key_expiration' => (int) $row['key_expiration']];
}

function database_claim(DatabaseBackend $backend, Key $key, ?float $lifetime = null) : ?Cacti\Lock\Lease {
	return $backend->claim($key, Mode::Exclusive, Wait::no(), $lifetime);
}

test('the database backend expires but neither shares nor waits', function () {
	$capabilities = (new DatabaseBackend(new PDO('sqlite::memory:')))->capabilities();

	expect([$capabilities->shared, $capabilities->blocking, $capabilities->expiring])->toBe([false, false, true]);
});

test('the backend refuses settings it cannot use', function (Closure $build, string $message) {
	expect($build)->toThrow(LockMisuse::class, $message);
})->with([
	'unsafe table'       => [fn () => new DatabaseBackend(new PDO('sqlite::memory:'), 'locks; DROP'), 'The lock table name "locks; DROP" is not a plain SQL identifier.'],
	'leading digit'      => [fn () => new DatabaseBackend(new PDO('sqlite::memory:'), '9locks'), 'The lock table name "9locks" is not a plain SQL identifier.'],
	'short lifetime'     => [fn () => new DatabaseBackend(new PDO('sqlite::memory:'), 'locks', 0.5), 'The default lock lifetime must be at least one second.'],
	'unsupported driver' => [fn () => new DatabaseBackend(new UnsupportedDriverPdo()), 'Database locks support MySQL, MariaDB and SQLite, not "oci".'],
]);

test('a claim creates the table on first use and records the owner with one spare second', function () {
	$pdo     = new PDO('sqlite::memory:');
	$clock   = new ManualClock();
	$backend = new DatabaseBackend($pdo, clock: $clock);
	$key     = Key::named('poller.1');
	$before  = time();

	$lease = database_claim($backend, $key);
	$row   = database_row($pdo, 'poller.1');

	expect($lease?->expiresAt)->toBe(5300.0)
		->and($row['key_token'])->toBe($key->token)
		->and($row['key_expiration'])->toBeGreaterThanOrEqual($before + 301)
		->and($row['key_expiration'])->toBeLessThanOrEqual(time() + 301)
		->and($backend->holds($key))->toBeTrue();
});

test('a claimed lifetime is rounded up to whole seconds on the server', function () {
	$pdo     = new PDO('sqlite::memory:');
	$backend = new DatabaseBackend($pdo, 'locks', 1.0, new ManualClock());
	$key     = Key::named('poller.1');
	$before  = time();

	expect(database_claim($backend, $key, 2.2)?->expiresAt)->toBe(5002.2)
		->and(database_row($pdo, 'poller.1', 'locks')['key_expiration'])->toBeGreaterThanOrEqual($before + 4)
		->and(database_row($pdo, 'poller.1', 'locks')['key_expiration'])->toBeLessThanOrEqual(time() + 4);

	$second = Key::named('poller.2');
	database_claim($backend, $second);

	expect(database_row($pdo, 'poller.2', 'locks')['key_expiration'])->toBeLessThanOrEqual(time() + 2);
});

test('a held row refuses another owner and is renewed for its own', function () {
	$pdo     = new PDO('sqlite::memory:');
	$backend = new DatabaseBackend($pdo);
	$a       = Key::named('poller.1');
	$b       = Key::named('poller.1');

	database_claim($backend, $a, 30.0);
	$pdo->exec('UPDATE cacti_locks SET key_expiration = ' . (time() + 1));

	expect(database_claim($backend, $a, 30.0))->not->toBeNull()
		->and(database_row($pdo, 'poller.1')['key_expiration'])->toBeGreaterThanOrEqual(time() + 30)
		->and(database_claim($backend, $b, 30.0))->toBeNull()
		->and($backend->holds($b))->toBeFalse()
		->and(database_row($pdo, 'poller.1')['key_token'])->toBe($a->token);
});

test('a lapsed row goes to the next claimant', function () {
	$pdo     = new PDO('sqlite::memory:');
	$backend = new DatabaseBackend($pdo);
	$a       = Key::named('poller.1');
	$b       = Key::named('poller.1');

	database_claim($backend, $a);
	$pdo->exec('UPDATE cacti_locks SET key_expiration = ' . time());

	expect($backend->holds($a))->toBeFalse()
		->and(database_claim($backend, $b))->not->toBeNull()
		->and(database_row($pdo, 'poller.1')['key_token'])->toBe($b->token);
});

test('a row written by the earlier lock implementation is honoured until it lapses', function () {
	$pdo     = new PDO('sqlite::memory:');
	$backend = new DatabaseBackend($pdo, 'process_locks');
	$key     = Key::named('poller.1');
	$backend->createTable();
	$insert = $pdo->prepare('INSERT INTO process_locks VALUES (?, ?, ?)');
	$insert->execute([hash('sha256', 'poller.1'), base64_encode(random_bytes(32)), time() + 60]);

	expect(database_claim($backend, $key))->toBeNull();

	$pdo->exec('UPDATE process_locks SET key_expiration = ' . time());

	expect(database_claim($backend, $key))->not->toBeNull();
});

test('release deletes only the caller\'s own row and says whether it did', function () {
	$pdo     = new PDO('sqlite::memory:');
	$backend = new DatabaseBackend($pdo);
	$a       = Key::named('poller.1');
	$b       = Key::named('poller.1');

	database_claim($backend, $a);

	expect($backend->release($b))->toBeFalse()
		->and($backend->holds($a))->toBeTrue()
		->and($backend->release($a))->toBeTrue()
		->and(database_row($pdo, 'poller.1'))->toBeFalse()
		->and($backend->release($a))->toBeFalse();
});

test('renew extends a live row of the same owner and never takes one', function () {
	$pdo     = new PDO('sqlite::memory:');
	$clock   = new ManualClock();
	$backend = new DatabaseBackend($pdo, clock: $clock);
	$a       = Key::named('poller.1');
	$b       = Key::named('poller.1');
	$backend->createTable();

	expect($backend->renew($a, 5.0))->toBeNull()
		->and(database_row($pdo, 'poller.1'))->toBeFalse();

	database_claim($backend, $a, 5.0);

	expect($backend->renew($a, 600.4)?->expiresAt)->toBe(5600.4)
		->and(database_row($pdo, 'poller.1')['key_expiration'])->toBeGreaterThanOrEqual(time() + 602)
		->and($backend->renew($b, 5.0))->toBeNull();

	$pdo->exec('UPDATE cacti_locks SET key_expiration = ' . time());

	expect($backend->renew($a, 5.0))->toBeNull();
});

test('the table is not created inside a caller\'s transaction', function () {
	$pdo = new PDO('sqlite::memory:');
	$pdo->beginTransaction();

	try {
		database_claim(new DatabaseBackend($pdo), Key::named('poller.1'));
		$this->fail('claim() should have thrown');
	} catch (LockBackendFailure $e) {
		expect($e->getMessage())->toBe('The lock table "cacti_locks" is missing and cannot be created inside an open transaction.')
			->and($e->getCode())->toBe(0)
			->and($e->getPrevious())->toBeInstanceOf(PDOException::class);
	}

	$pdo->rollBack();

	expect($pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'cacti_locks'")->fetchColumn())->toBe(0);
});

test('other database errors are raised even on a silent connection, whose mode is kept', function () {
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
	$pdo->exec('CREATE TABLE cacti_locks (key_id VARCHAR(64) PRIMARY KEY)');

	expect(fn () => database_claim(new DatabaseBackend($pdo), Key::named('poller.1')))->toThrow(PDOException::class)
		->and($pdo->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT);
});

test('every operation restores the connection error mode', function (int $mode) {
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);
	$backend = new DatabaseBackend($pdo);
	$key     = Key::named('poller.1');

	database_claim($backend, $key);
	$backend->holds($key);
	$backend->renew($key, 5.0);
	$backend->release($key);

	expect($pdo->getAttribute(PDO::ATTR_ERRMODE))->toBe($mode);
})->with([PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING, PDO::ERRMODE_EXCEPTION]);

test('the sqlite table has the columns of the MySQL one', function () {
	$pdo = new PDO('sqlite::memory:');
	(new DatabaseBackend($pdo))->createTable();
	$columns = $pdo->query('PRAGMA table_info(cacti_locks)')->fetchAll(PDO::FETCH_ASSOC);

	expect(array_column($columns, 'type', 'name'))->toBe(['key_id' => 'VARCHAR(64)', 'key_token' => 'VARCHAR(44)', 'key_expiration' => 'INTEGER'])
		->and(array_column($columns, 'notnull', 'name'))->toBe(['key_id' => 1, 'key_token' => 1, 'key_expiration' => 1])
		->and(array_column($columns, 'pk', 'name'))->toBe(['key_id' => 1, 'key_token' => 0, 'key_expiration' => 0]);
});

test('each dialect spells the clock, the claim and the table its own way', function () {
	expect(SqlDialect::forDriver('mysql'))->toBe(SqlDialect::MySql)
		->and(SqlDialect::forDriver('sqlite'))->toBe(SqlDialect::Sqlite)
		->and(SqlDialect::MySql->now())->toBe('UNIX_TIMESTAMP()')
		->and(SqlDialect::Sqlite->now())->toBe("CAST(strftime('%s', 'now') AS INTEGER)")
		->and(SqlDialect::MySql->claim('locks'))->toBe('INSERT INTO locks (key_id, key_token, key_expiration) VALUES (?, ?, UNIX_TIMESTAMP() + ?)'
			. ' ON DUPLICATE KEY UPDATE'
			. ' key_token = IF(key_token = ? OR key_expiration <= UNIX_TIMESTAMP(), ?, key_token),'
			. ' key_expiration = IF(key_token = ? OR key_expiration <= UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + ?, key_expiration)')
		->and(SqlDialect::MySql->claimValues('id', 'token', 31))->toBe(['id', 'token', 31, 'token', 'token', 'token', 31])
		->and(SqlDialect::Sqlite->claimValues('id', 'token', 31))->toBe(['id', 'token', 31])
		->and(SqlDialect::Sqlite->claim('locks'))->toBe("INSERT INTO locks (key_id, key_token, key_expiration) VALUES (?, ?, CAST(strftime('%s', 'now') AS INTEGER) + ?)"
			. ' ON CONFLICT (key_id) DO UPDATE SET key_token = excluded.key_token, key_expiration = excluded.key_expiration'
			. " WHERE locks.key_token = excluded.key_token OR locks.key_expiration <= CAST(strftime('%s', 'now') AS INTEGER)")
		->and(SqlDialect::MySql->createTable('locks'))->toBe('CREATE TABLE IF NOT EXISTS locks (key_id varchar(64) NOT NULL, key_token varchar(44) NOT NULL,'
			. " key_expiration int(10) unsigned NOT NULL, PRIMARY KEY (key_id)) ENGINE=InnoDB COMMENT='Cacti locks'")
		->and(SqlDialect::Sqlite->createTable('locks'))->toBe('CREATE TABLE IF NOT EXISTS locks (key_id VARCHAR(64) NOT NULL PRIMARY KEY, key_token VARCHAR(44) NOT NULL, key_expiration INTEGER NOT NULL)')
		->and(SqlDialect::MySql->isMissingTable(Cacti\Tests\Helpers\Lock\SqlState::error('42S02', "Table 'x' doesn't exist")))->toBeTrue()
		->and(SqlDialect::MySql->isMissingTable(Cacti\Tests\Helpers\Lock\SqlState::error('HY000', 'no such table: x')))->toBeFalse()
		->and(SqlDialect::Sqlite->isMissingTable(Cacti\Tests\Helpers\Lock\SqlState::error('HY000', 'no such table: x')))->toBeTrue()
		->and(SqlDialect::Sqlite->isMissingTable(Cacti\Tests\Helpers\Lock\SqlState::error('42S02', 'other')))->toBeFalse();
});

test('ownership is read the same when the driver returns numbers as text', function () {
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
	$backend = new DatabaseBackend($pdo);
	$key     = Key::named('poller.1');

	expect(database_claim($backend, $key))->not->toBeNull()
		->and($backend->holds($key))->toBeTrue();
});
