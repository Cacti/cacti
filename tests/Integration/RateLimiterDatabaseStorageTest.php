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
 * DatabaseStorage against a real MariaDB server: row locking under
 * concurrent clients, deadlock retry, expiry and the schema that cacti.sql
 * and the 1.3.0 upgrade create. The server is located through the
 * CACTI_RATELIMIT_DB_* variables described in TestDatabase; without them
 * every case is skipped.
 */

declare(strict_types = 1);

use Cacti\RateLimiter\BucketState;
use Cacti\RateLimiter\DatabaseStorage;
use Cacti\RateLimiter\Exception\WaitTooLongException;
use Cacti\RateLimiter\Exception\StorageContentionException;
use Cacti\RateLimiter\Exception\StorageException;
use Cacti\RateLimiter\LimiterFactory;
use Cacti\RateLimiter\Refill;
use Cacti\RateLimiter\StateCodec;
use Cacti\RateLimiter\Decision;
use Cacti\RateLimiter\Time;
use Cacti\RateLimiter\WindowLimiter;
use Cacti\RateLimiter\WindowState;
use Cacti\Tests\Helpers\RateLimiter\ManualClock;
use Cacti\Tests\Helpers\RateLimiter\TestDatabase;

require_once dirname(__DIR__) . '/Helpers/RateLimiter/ManualClock.php';
require_once dirname(__DIR__) . '/Helpers/RateLimiter/TestDatabase.php';

mutates(DatabaseStorage::class);

beforeEach(function () {
	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (!TestDatabase::configured()) {
		return;
	}

	$this->pdo = TestDatabase::connect();
	TestDatabase::createTable($this->pdo);
	$this->storage = new DatabaseStorage($this->pdo, TestDatabase::SECRET);
})->skip(fn () => !TestDatabase::configured(), 'Set CACTI_RATELIMIT_DB_HOST to run the rate limiter database tests.');

/**
 * @param list<list<string>> $commands Worker argument lists.
 *
 * @return list<array<string, mixed>> Each worker's verdict, in order.
 */
function rl_workers(array $commands) : array {
	$running = [];

	foreach ($commands as $arguments) {
		$process = proc_open(array_merge([PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/Fixtures/Integration/rate_limiter_worker.php'], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

		if (!is_resource($process)) {
			throw new RuntimeException('Could not start a worker.');
		}

		$running[] = [$process, $pipes];
	}

	$verdicts = [];

	foreach ($running as [$process, $pipes]) {
		$out = (string) stream_get_contents($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		if (proc_close($process) !== 0 || $err !== '') {
			throw new RuntimeException('Worker failed: ' . $err . $out);
		}

		$verdicts[] = json_decode($out, true, 4, JSON_THROW_ON_ERROR);
	}

	return $verdicts;
}

/** A PDOException as PDO raises it when InnoDB breaks a deadlock: the SQLSTATE is the code. */
function rl_deadlock(string $message) : PDOException {
	$deadlock            = new PDOException($message);
	$deadlock->errorInfo = ['40001', 1213, $message];
	(new ReflectionProperty(Exception::class, 'code'))->setValue($deadlock, '40001');

	return $deadlock;
}

function rl_row_count(PDO $pdo) : int {
	return (int) $pdo->query('SELECT COUNT(*) FROM rate_limiter_state')->fetchColumn();
}

describe('concurrent clients', function () {
	it('admit exactly the limit when many processes consume one key at the same moment', function (string $policy) {
		$start    = (string) (microtime(true) + 1.5);
		$commands = array_fill(0, 24, ['attempt', $policy, '7', '600', 'shared', $start]);

		$accepted = array_sum(array_map(static fn (array $verdict) : int => (int) $verdict['accepted'], rl_workers($commands)));

		expect($accepted)->toBe(7)
			->and(rl_row_count($this->pdo))->toBe(1);
	})->with(['fixed_window', 'sliding_window', 'token_bucket']);

	it('keep separate budgets for separate keys', function () {
		$start    = (string) (microtime(true) + 1.5);
		$commands = [];

		foreach (['a', 'b', 'c'] as $key) {
			for ($i = 0; $i < 5; $i++) {
				$commands[] = ['attempt', 'fixed_window', '2', '600', $key, $start];
			}
		}

		$accepted = array_sum(array_map(static fn (array $verdict) : int => (int) $verdict['accepted'], rl_workers($commands)));

		expect($accepted)->toBe(6);
	});

	it('retry the transaction that loses a deadlock so both finish', function () {
		$verdicts = rl_workers([
			['cross', 'left', 'right', '0.6'],
			['cross', 'right', 'left', '0.6'],
		]);

		expect(array_sum(array_column($verdicts, 'attempts')))->toBe(3);
	});
});

describe('DatabaseStorage', function () {
	it('stores, reads and deletes state under a keyed digest of the key', function () {
		$state = WindowState::fresh('login:203.0.113.9', 60, 1_000.25)->withHits(0, 2);

		$this->storage->save($state);

		$row = $this->pdo->query('SELECT limiter_key, state, expires_at FROM rate_limiter_state')->fetch(PDO::FETCH_ASSOC);

		expect($row['limiter_key'])->toBe(hash_hmac('sha256', 'login:203.0.113.9', TestDatabase::SECRET))
			->and($this->storage->rowKey('login:203.0.113.9'))->toBe($row['limiter_key'])
			->and((new DatabaseStorage(TestDatabase::connect(), TestDatabase::SECRET))->rowKey('login:203.0.113.9'))->toBe($row['limiter_key'])
			->and((new DatabaseStorage($this->pdo, 'another site'))->rowKey('login:203.0.113.9'))->not->toBe($row['limiter_key'])
			->and((new DatabaseStorage($this->pdo, 'another site'))->fetch('login:203.0.113.9'))->toBeNull()
			->and($row['state'])->not->toContain('203.0.113.9')
			->and((int) $row['expires_at'])->toBe(1_121)
			->and($this->storage->fetch('login:203.0.113.9'))->toEqual($state);

		$this->storage->save($state->withHits(0, 1));

		expect($this->storage->fetch('login:203.0.113.9')?->toArray()['counts'])->toBe([0 => 3])
			->and(rl_row_count($this->pdo))->toBe(1);

		$this->storage->delete('login:203.0.113.9');

		expect($this->storage->fetch('login:203.0.113.9'))->toBeNull()
			->and(rl_row_count($this->pdo))->toBe(0);
	});

	it('reads an empty or damaged row as no state', function () {
		$this->pdo->prepare('INSERT INTO rate_limiter_state VALUES (?, ?, 0), (?, ?, 0)')
			->execute([$this->storage->rowKey('empty'), '', $this->storage->rowKey('bad'), '{"type":"window"']);

		expect($this->storage->fetch('empty'))->toBeNull()
			->and($this->storage->fetch('bad'))->toBeNull()
			->and($this->storage->fetch('missing'))->toBeNull();
	});

	it('purges rows that have expired, including lock placeholders', function () {
		$this->storage->save(WindowState::fresh('old', 60, 100.0));
		$this->storage->save(WindowState::fresh('edge', 60, 140.0));
		$this->storage->save(WindowState::fresh('next', 60, 141.0));
		$this->storage->save(BucketState::fresh('new', 5, new Refill(60), 300.0)->withTokens(0));
		$this->storage->withLock('placeholder', static fn () : null => null);

		expect(rl_row_count($this->pdo))->toBe(5)
			->and($this->storage->purgeExpired(200.9))->toBe(3)
			->and($this->storage->fetch('new'))->not->toBeNull()
			->and($this->storage->fetch('next'))->not->toBeNull()
			->and($this->storage->purgeExpired(200.9))->toBe(0);
	});

	it('lets an expired limiter start afresh', function () {
		$clock   = new ManualClock(1_000.0);
		$limiter = LimiterFactory::fromArray(['name' => 'x', 'policy' => 'fixed_window', 'max' => 1, 'window' => 10], $this->storage, $clock)->forKey('k');

		expect($limiter->attempt()->allowed())->toBeTrue()
			->and($limiter->attempt()->allowed())->toBeFalse();

		$clock->advance(30.0);

		expect($this->storage->purgeExpired($clock->now()))->toBe(1)
			->and($limiter->attempt()->allowed())->toBeTrue();
	});

	it('commits the work of a locked operation and returns its result', function () {
		$result = $this->storage->withLock('k', function () : string {
			$this->storage->save(WindowState::fresh('k', 60, 1.0)->withHits(0, 1));

			return 'saved';
		});

		$other = TestDatabase::connect();

		expect($result)->toBe('saved')
			->and((new DatabaseStorage($other, TestDatabase::SECRET))->fetch('k'))->not->toBeNull()
			->and($this->pdo->inTransaction())->toBeFalse();
	});

	it('rolls back and rethrows when the operation fails', function () {
		$limit = new Decision(false, 0, Time::toDateTime(0.0), 1);

		expect(fn () => $this->storage->withLock('k', function () use ($limit) : never {
			$this->storage->save(WindowState::fresh('k', 60, 1.0));

			throw new WaitTooLongException(5.0, 0.0, $limit);
		}))->toThrow(WaitTooLongException::class)
			->and($this->storage->fetch('k'))->toBeNull()
			->and($this->pdo->inTransaction())->toBeFalse();
	});

	it('retries an operation that lost a deadlock', function () {
		$calls  = 0;
		$result = $this->storage->withLock('k', function () use (&$calls) : int {
			if (++$calls === 1) {
				$deadlock = rl_deadlock('Deadlock found when trying to get lock');

				throw $deadlock;
			}

			return $calls;
		});

		expect($result)->toBe(2);
	});

	it('retries a deadlock reported by a nested storage call', function () {
		$calls  = 0;
		$result = $this->storage->withLock('k', function () use (&$calls) : int {
			if (++$calls === 1) {
				$deadlock = rl_deadlock('Deadlock');

				throw new StorageException('Limiter storage failed: Deadlock', 0, $deadlock);
			}

			return $calls;
		});

		expect($result)->toBe(2);
	});

	it('gives up after three deadlocks in a row', function () {
		$calls = 0;

		expect(function () use (&$calls) : void {
			$this->storage->withLock('k', function () use (&$calls) : never {
				$calls++;
				$deadlock = rl_deadlock('Deadlock found when trying to get lock');

				throw $deadlock;
			});
		})->toThrow(StorageContentionException::class, 'The limiter record is busy and the attempt cannot be counted: Deadlock found when trying to get lock');

		expect($calls)->toBe(3);
	});

	it('reports contention after at most the lock bound for a row another connection holds, without retrying', function () {
		$holder = TestDatabase::connect();
		$holder->beginTransaction();
		(new DatabaseStorage($holder, TestDatabase::SECRET))->withLock('busy', static fn () : null => null);

		$this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 7');
		$calls   = 0;
		$started = microtime(true);

		try {
			// A full closure, not fn (): $calls must be the variable the lock callback
			// increments, not a copy.
			expect(function () use (&$calls) {
				$this->storage->withLock('busy', function () use (&$calls) : void {
					$calls++;
				});
			})->toThrow(function (StorageContentionException $e) use (&$calls, $started) {
				expect($e->getMessage())->toStartWith('The limiter record is busy and the attempt cannot be counted: ')
					->and($e->getMessage())->toContain('Lock wait timeout exceeded')
					->and($e->getPrevious())->toBeInstanceOf(PDOException::class)
					->and($calls)->toBe(0)
					->and(microtime(true) - $started)->toBeGreaterThan(1.8)
					->and(microtime(true) - $started)->toBeLessThan(3.0);
			});
		} finally {
			$holder->rollBack();
		}

		expect((int) $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn())->toBe(7)
			->and($this->storage->withLock('busy', static fn () : string => 'free'))->toBe('free')
			->and((int) $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn())->toBe(7);
	});

	it('takes its lock bound from the constructor and keeps it while the operation runs', function () {
		$this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 9');

		$inside = (new DatabaseStorage($this->pdo, TestDatabase::SECRET, 4))->withLock('k', fn () : int => (int) $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn());

		expect($inside)->toBe(4)
			->and($this->storage->withLock('k', fn () : int => (int) $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn()))->toBe(2)
			->and((int) $this->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn())->toBe(9);
	});

	it('reports a missing table met under the lock as unusable storage, not contention, and does not retry it', function () {
		$calls = 0;

		expect(function () use (&$calls) : void {
			$this->storage->withLock('k', function () use (&$calls) : void {
				$calls++;
				$this->pdo->exec('SELECT * FROM no_such_table');
			});
		})->toThrow(StorageException::class);

		expect($calls)->toBe(1);
	});

	it('joins a transaction the caller already opened', function () {
		$this->pdo->beginTransaction();
		$this->storage->withLock('k', function () : void {
			$this->storage->save(WindowState::fresh('k', 60, 1.0));
		});

		expect($this->pdo->inTransaction())->toBeTrue();

		$this->pdo->rollBack();

		expect($this->storage->fetch('k'))->toBeNull();
	});

	it('restores the error mode of a shared connection', function () {
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

		$this->storage->save(WindowState::fresh('k', 60, 1.0));

		expect($this->pdo->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT);

		$this->pdo->exec('DROP TABLE rate_limiter_state');

		expect(fn () => $this->storage->fetch('k'))->toThrow(function (StorageException $e) {
			expect($e->getMessage())->toStartWith('Limiter storage failed: SQLSTATE[42S02]');
		});

		expect(fn () => $this->storage->fetch('k'))->toThrow(StorageException::class, "Table '" . TestDatabase::name() . ".rate_limiter_state' doesn't exist")
			->and(fn () => $this->storage->save(WindowState::fresh('k', 60, 1.0)))->toThrow(StorageException::class)
			->and(fn () => $this->storage->delete('k'))->toThrow(StorageException::class)
			->and(fn () => $this->storage->purgeExpired(1.0))->toThrow(StorageException::class)
			->and(fn () => $this->storage->withLock('k', static fn () : null => null))->toThrow(StorageException::class)
			->and($this->pdo->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT);
	});
});

describe('schema', function () {
	it('is identical whether created by cacti.sql or by the 1.3.0 upgrade', function () {
		global $database_sessions, $database_hostname, $database_port, $database_default;

		require_once dirname(__DIR__) . '/Helpers/UnitStubs.php';
		require_once dirname(__DIR__, 2) . '/lib/database.php';
		require_once dirname(__DIR__, 2) . '/install/functions.php';
		require_once dirname(__DIR__, 2) . '/install/upgrades/1_3_0.php';

		if (!defined('IN_CACTI_INSTALL')) {
			define('IN_CACTI_INSTALL', 1);
		}

		$fresh = $this->pdo->query('SHOW CREATE TABLE rate_limiter_state')->fetch(PDO::FETCH_NUM)[1];

		$saved = [$database_sessions, $database_hostname, $database_port, $database_default];

		try {
			$database_hostname = 'ratelimit-test-host';
			$database_port     = 3306;
			$database_default  = TestDatabase::name();

			$database_sessions["$database_hostname:$database_port:$database_default"] = $this->pdo;

			$this->pdo->exec("CREATE TABLE IF NOT EXISTS settings (name varchar(50) NOT NULL default '', value varchar(2048) NOT NULL default '', PRIMARY KEY (name))");
			$this->pdo->exec('DROP TABLE rate_limiter_state');

			upgrade_rate_limiter_state_table();
			$upgraded = $this->pdo->query('SHOW CREATE TABLE rate_limiter_state')->fetch(PDO::FETCH_NUM)[1];

			$this->storage->save(WindowState::fresh('kept', 60, 1.0));
			upgrade_rate_limiter_state_table();
		} finally {
			[$database_sessions, $database_hostname, $database_port, $database_default] = $saved;
		}

		expect($upgraded)->toBe($fresh)
			->and($this->storage->fetch('kept'))->not->toBeNull()
			->and(file_get_contents(dirname(__DIR__, 2) . '/install/upgrades/1_3_0.php'))->toContain("\tupgrade_rate_limiter_state_table();\n");
	});
});

/** A connection whose SET of innodb_lock_wait_timeout fails from the given call on. */
/** A window state of $key whose stored form is exactly $bytes long. */
function rl_state_of_length(string $key, int $bytes) : WindowState {
	$counts = [];

	for ($offset = 0;; $offset++) {
		$counts[$offset] = 1;
		$length          = strlen(StateCodec::encode(new WindowState($key, 60, 1_000.0, $counts)));

		if ($length + 17 >= $bytes) {
			// Widen the first count with as many digits as are missing.
			$counts[0] = (int) str_repeat('9', $bytes - $length + 1);

			return new WindowState($key, 60, 1_000.0, $counts);
		}
	}
}

final class RlFlakyRestorePdo extends PDO {
	public int $sets = 0;

	public function __construct(public int $failFrom) {
		parent::__construct(TestDatabase::serverDsn() . ';dbname=' . TestDatabase::name(), TestDatabase::username(), TestDatabase::password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}

	#[\Override]
	public function prepare(string $query, array $options = []) : PDOStatement|false {
		if (str_starts_with($query, 'SET SESSION innodb_lock_wait_timeout') && ++$this->sets >= $this->failFrom) {
			throw new PDOException('Lost connection while restoring the lock wait');
		}

		return parent::prepare($query, $options);
	}
}

describe('database faults', function () {
	it('let the attempt proceed on a read-only session instead of reporting contention', function () {
		$this->pdo->exec('SET SESSION TRANSACTION READ ONLY');

		try {
			expect(fn () => $this->storage->withLock('k', static fn () : null => null))->toThrow(function (StorageException $e) {
				expect($e)->not->toBeInstanceOf(StorageContentionException::class)
					->and($e->getMessage())->toContain('READ ONLY');
			});
		} finally {
			$this->pdo->exec('SET SESSION TRANSACTION READ WRITE');
		}
	});

	it('still refuse an attempt that met contention when restoring the lock wait then fails', function () {
		$flaky   = new RlFlakyRestorePdo(2);
		$storage = new DatabaseStorage($flaky, TestDatabase::SECRET);

		expect(fn () => $storage->withLock('k', static function () : never {
			throw rl_deadlock('Deadlock found when trying to get lock');
		}))->toThrow(StorageContentionException::class);
	});

	it('report a failed restore after a successful operation as unavailable storage', function () {
		$storage = new DatabaseStorage(new RlFlakyRestorePdo(2), TestDatabase::SECRET);

		expect(fn () => $storage->withLock('k', static fn () : string => 'done'))->toThrow(StorageException::class, 'Lost connection while restoring the lock wait');
	});
});

describe('state size under the sql_mode Cacti runs with', function () {
	beforeEach(function () {
		// the file's skip applies after the hooks run, and without a database there is no connection
		if (!TestDatabase::configured()) {
			return;
		}

		// lib/database.php drops the strict modes and adds these.
		$this->pdo->exec("SET SESSION sql_mode = 'ALLOW_INVALID_DATES,NO_ENGINE_SUBSTITUTION'");
	});

	it('keeps bookings and the stored state bounded after ten thousand requests without a wait limit', function () {
		$clock   = new ManualClock(1_000_000.0);
		$limiter = LimiterFactory::fromArray(['name' => 'auth_login_resolved', 'policy' => 'sliding_window', 'max' => 10, 'window' => 600], $this->storage, $clock)->forKey('198.51.100.1' . "\0id:7");
		$refused = 0;

		for ($attempt = 1; $attempt <= 10_000; $attempt++) {
			try {
				$limiter->book();
			} catch (WaitTooLongException) {
				$refused++;
			}
		}

		$state = (string) $this->pdo->query("SELECT state FROM rate_limiter_state WHERE state <> ''")->fetchColumn();

		expect($refused)->toBe(10_000 - 10 * WindowLimiter::HORIZON)
			->and(Time::toFloat($limiter->attempt()->retryAt()))->toBeLessThanOrEqual(1_000_000.0 + (WindowLimiter::HORIZON + 1) * 600)
			->and(strlen($state))->toBeLessThan(DatabaseStorage::STATE_BYTES)
			->and(json_validate($state))->toBeTrue();
	});

	it('stores state of exactly the column size and refuses one byte more', function () {
		$fits = rl_state_of_length('edge', DatabaseStorage::STATE_BYTES);
		$over = rl_state_of_length('edge', DatabaseStorage::STATE_BYTES + 1);

		$this->storage->save($fits);

		expect($this->storage->fetch('edge'))->toEqual($fits)
			->and(fn () => $this->storage->save($over))->toThrow(StorageContentionException::class, sprintf('%d bytes, at most %d.', DatabaseStorage::STATE_BYTES + 1, DatabaseStorage::STATE_BYTES))
			->and($this->storage->fetch('edge'))->toEqual($fits);
	});

	it('stores state whose expiry lies past the range of its column, keeping the latest expiry it can', function () {
		$state = WindowState::fresh('late', 60, 5_000_000_000.0);
		$this->storage->save($state);

		expect($this->storage->fetch('late'))->toEqual($state)
			->and((int) $this->pdo->query('SELECT expires_at FROM rate_limiter_state')->fetchColumn())->toBe(4_294_967_295);
	});

	it('refuses to store state that would not fit its column rather than let it be cut short', function () {
		$counts = array_fill_keys(range(0, 299), 2_147_483_647);
		$state  = new WindowState('oversized', 60, 1_000.0, $counts);
		$this->storage->save(WindowState::fresh('oversized', 60, 1_000.0));

		expect(fn () => $this->storage->save($state))->toThrow(StorageContentionException::class, 'The limiter state of this key is too large to store:')
			->and(fn () => $this->storage->withLock('oversized', fn () => $this->storage->save($state)))->toThrow(StorageContentionException::class, 'The limiter state of this key is too large to store:')
			->and($this->storage->fetch('oversized'))->toEqual(WindowState::fresh('oversized', 60, 1_000.0));
	});

	it('runs locked operations in strict mode and restores the session mode afterwards', function () {
		$inside = $this->storage->withLock('k', fn () : string => (string) $this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn());

		expect($inside)->toContain('STRICT_ALL_TABLES')
			->and((string) $this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn())->toBe('ALLOW_INVALID_DATES,NO_ENGINE_SUBSTITUTION');

		expect(fn () => $this->storage->withLock('k', function () : void {
			$this->pdo->prepare('UPDATE rate_limiter_state SET state = ? WHERE limiter_key = ?')->execute([str_repeat('x', 3_000), $this->storage->rowKey('k')]);
		}))->toThrow(StorageException::class, 'Data too long')
			->and((string) $this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn())->toBe('ALLOW_INVALID_DATES,NO_ENGINE_SUBSTITUTION');

		$this->pdo->exec("SET SESSION sql_mode = ''");
		$empty = $this->storage->withLock('k', fn () : string => (string) $this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn());

		expect($empty)->toBe('STRICT_ALL_TABLES')
			->and((string) $this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn())->toBe('');
	});

	it('still refuses state too large to store when restoring the session then fails', function () {
		$storage = new DatabaseStorage(new RlFlakyRestorePdo(2), TestDatabase::SECRET);
		$state   = rl_state_of_length('oversized', DatabaseStorage::STATE_BYTES + 1);

		expect(fn () => $storage->withLock('oversized', static fn () => $storage->save($state)))->toThrow(StorageContentionException::class, 'too large to store');
	});
});
