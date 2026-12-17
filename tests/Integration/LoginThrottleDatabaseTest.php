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
 * The Sign-in Throttling helpers of lib/auth.php against real MariaDB
 * databases reached through Cacti's own db_* connection globals: account
 * names compared by the user_auth collation, keyed row digests that stay
 * the same from request to request, the bound on waiting for a held row,
 * and the database a collector uses when it is online or on its own.
 * Without CACTI_RATELIMIT_DB_* (see TestDatabase) every case is skipped.
 */

declare(strict_types = 1);

use Cacti\RateLimiter\DatabaseStorage;
use Cacti\Tests\Helpers\RateLimiter\TestDatabase;

require_once dirname(__DIR__) . '/Helpers/RateLimiter/TestDatabase.php';

/**
 * Point Cacti's default db_* connection at a cacti_ratelimit_ database with
 * the tables throttling uses, and start a fresh request-level option cache.
 */
function lt_use_database(string $name, string $collation = '', bool $withTable = true) : PDO {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$name = TestDatabase::scoped($name);
	$pdo  = TestDatabase::connectTo($name, $collation);

	TestDatabase::createCactiTable($pdo, 'settings');
	TestDatabase::createCactiTable($pdo, 'user_auth');

	$withTable ? TestDatabase::createTable($pdo) : $pdo->exec('DROP TABLE IF EXISTS rate_limiter_state');

	$database_hostname = 'ratelimit-test';
	$database_port     = 3306;
	$database_default  = $name;

	$database_sessions["$database_hostname:$database_port:$database_default"] = $pdo;

	lt_settings(['auth_throttle_address_limit' => 200, 'auth_throttle_account_limit' => 2, 'auth_throttle_2fa_limit' => 20, 'auth_throttle_interval' => 600]);

	return $pdo;
}

/** A new request: forget the cached options, then set the given ones. */
function lt_settings(array $values) : void {
	global $config;

	$config[OPTIONS_CLI] = $values;
}

function lt_rows(PDO $pdo) : int {
	return (int) $pdo->query("SELECT COUNT(*) FROM rate_limiter_state WHERE state <> ''")->fetchColumn();
}

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (!TestDatabase::configured()) {
		return;
	}

	$this->saved              = [$config[OPTIONS_CLI] ?? [], $database_sessions, $database_hostname, $database_port, $database_default, $_SERVER['REMOTE_ADDR'] ?? null];
	$_SERVER['REMOTE_ADDR']   = '198.51.100.20';
})->skip(fn () => !TestDatabase::configured(), 'Set CACTI_RATELIMIT_DB_HOST to run the rate limiter database tests.');

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (isset($this->saved)) {
		[$config[OPTIONS_CLI], $database_sessions, $database_hostname, $database_port, $database_default, $_SERVER['REMOTE_ADDR']] = $this->saved;
	}
});

describe('account names', function () {
	it('share one count for every spelling that matches the same user_auth row', function (string $stored, string $typed) {
		$pdo = lt_use_database('cacti_ratelimit_unicode', 'utf8mb4_unicode_ci');
		$pdo->prepare("INSERT INTO user_auth (id, username, password, realm) VALUES (1, ?, '', 0)")->execute([$stored]);

		$match = $pdo->prepare('SELECT COUNT(*) FROM user_auth WHERE username = ?');
		$match->execute([$typed]);

		expect((int) $match->fetchColumn())->toBe(1)
			->and(auth_throttle_account_key($typed))->toBe(auth_throttle_account_key($stored))
			->and(auth_throttle_account_key($typed))->toStartWith('w');
	})->with([
		'sharp s'           => ['strasse', 'straße'],
		'zero-width space'  => ['admin', "admin\u{200B}"],
		'ligature'          => ['oeuvre', 'œuvre'],
		'case and accents'  => ['admin', 'ÁDMIN'],
		'trailing spaces'   => ['admin', 'admin  '],
	]);

	it('keep apart spellings that the collation keeps apart', function () {
		lt_use_database('cacti_ratelimit_binary', 'utf8mb4_bin');

		expect(auth_throttle_account_key('Alice'))->not->toBe(auth_throttle_account_key('alice'))
			->and(auth_throttle_account_key('alice'))->toBe(auth_throttle_account_key('alice'));
	});

	it('count respellings of one account against the same per-account limit', function () {
		lt_use_database('cacti_ratelimit_unicode', 'utf8mb4_unicode_ci');

		expect(auth_throttle_attempt('login', 'strasse', 'local'))->toBeNull()
			->and(auth_throttle_attempt('login', "STRA\u{200B}SSE", 'local'))->toBeNull()
			->and(auth_throttle_attempt('login', 'straße', 'local'))->not->toBeNull();
	});

	it('fall back to a fixed form when the database cannot say how it compares names', function () {
		$pdo = lt_use_database('cacti_ratelimit_nousers');
		$pdo->exec('DROP TABLE user_auth');

		expect(auth_throttle_account_key(' Ádmin '))->toBe('tadmin');
	});
});

describe('row keys', function () {
	it('stay the same from request to request', function () {
		$pdo = lt_use_database(TestDatabase::name());

		$first = auth_throttle_storage()?->rowKey('auth_login_address:198.51.100.20');
		auth_throttle_attempt('login', 'alice', 'local');

		lt_settings(['auth_throttle_address_limit' => 200, 'auth_throttle_account_limit' => 2, 'auth_throttle_interval' => 600]);

		$second = auth_throttle_storage()?->rowKey('auth_login_address:198.51.100.20');
		$stored = $pdo->query('SELECT limiter_key FROM rate_limiter_state')->fetchAll(PDO::FETCH_COLUMN);

		expect($second)->toBe($first)
			->and($stored)->toContain($first)
			->and($first)->not->toBe(hash('sha256', 'auth_login_address:198.51.100.20'))
			->and((string) $pdo->query("SELECT value FROM settings WHERE name = 'secret_encryption_key'")->fetchColumn())->not->toBe('');
	});
});

describe('waiting for a held row', function () {
	it('refuses the attempt within the lock bound instead of holding the request or letting it through', function () {
		lt_use_database(TestDatabase::name());

		$secret = hash_hmac('sha256', 'Cacti sign-in throttling keys', cacti_secret_key(), true);
		$holder = TestDatabase::connect();
		$holder->beginTransaction();
		(new DatabaseStorage($holder, $secret))->withLock('auth_login_address:198.51.100.20', static fn () : null => null);

		$started = microtime(true);

		try {
			$decision = auth_throttle_attempt('login', 'alice', 'local');
			$elapsed  = microtime(true) - $started;
		} finally {
			$holder->rollBack();
		}

		expect($decision?->allowed())->toBeFalse()
			->and($decision?->retryAfterSeconds())->toBe(2)
			->and($elapsed)->toBeGreaterThan(1.8)
			->and($elapsed)->toBeLessThan(3.0);
	});
});

describe('a database that refuses writes', function () {
	it('lets sign-in proceed instead of refusing it as contention', function () {
		$pdo = lt_use_database(TestDatabase::name());

		// The installation's key exists before the database turns read-only.
		cacti_secret_key();
		$pdo->exec('SET SESSION TRANSACTION READ ONLY');

		try {
			$decisions = [auth_throttle_attempt('login', 'alice', 'local'), auth_throttle_attempt('login', 'alice', 'local'), auth_throttle_attempt('login', 'alice', 'local')];
		} finally {
			$pdo->exec('SET SESSION TRANSACTION READ WRITE');
		}

		expect($decisions)->toBe([null, null, null]);
	});
});

describe('a database the upgrade has not reached', function () {
	it('lets sign-in proceed when the throttling table is missing', function () {
		lt_use_database(TestDatabase::name(), withTable: false);

		expect(auth_throttle_attempt('login', 'alice', 'local'))->toBeNull()
			->and(auth_throttle_attempt('login', 'alice', 'local'))->toBeNull()
			->and(auth_throttle_attempt('login', 'alice', 'local'))->toBeNull();
	});
});

describe('remote data collectors', function () {
	it('count in the main database while online and in their own while it is unreachable', function () {
		$main  = lt_use_database('cacti_ratelimit_main');
		auth_throttle_attempt('login', 'alice', 'local');

		$local = lt_use_database('cacti_ratelimit_local');
		auth_throttle_attempt('login', 'alice', 'local');
		auth_throttle_attempt('login', 'alice', 'local');

		expect(lt_rows($main))->toBe(2)
			->and(lt_rows($local))->toBe(2)
			->and(auth_throttle_attempt('login', 'alice', 'local'))->not->toBeNull();

		lt_use_database('cacti_ratelimit_main', withTable: false);

		expect(auth_throttle_attempt('login', 'alice', 'local'))->toBeNull()
			->and(lt_rows($local))->toBe(2);
	});
});

describe('parallel wrong passwords for one account', function () {
	it('reach the credential check exactly as often as the account count allows', function () {
		TestDatabase::createTable(TestDatabase::connect());

		// 24 sign-ins at once from one address, each under its own spelling of
		// alice, all with a wrong password. The per-account limit is 10.
		$running = [];

		for ($attempt = 1; $attempt <= 24; $attempt++) {
			$process   = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/Fixtures/LoginThrottleProbe.php', 'login-wrong', '192.0.2.90', 'wrong', 'database', 'alice-' . $attempt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			$running[] = [$process, $pipes];
		}

		$checks = 0;

		foreach ($running as [$process, $pipes]) {
			$verdict = json_decode((string) stream_get_contents($pipes[1]), true, 8, JSON_THROW_ON_ERROR);
			fclose($pipes[1]);
			fclose($pipes[2]);
			proc_close($process);

			$checks += $verdict['credential_checks'];
		}

		expect($checks)->toBe(10);
	});
});

describe('a long run of refused sign-ins for one account', function () {
	it('keeps the refusal period within two windows and the stored state small', function () {
		$pdo = lt_use_database(TestDatabase::name());
		TestDatabase::createCactiTable($pdo, 'user_log');
		$pdo->exec("INSERT INTO user_auth (id, username, password, realm) VALUES (7, 'alice', '', 0)");
		$pdo->exec("SET SESSION sql_mode = 'ALLOW_INVALID_DATES,NO_ENGINE_SUBSTITUTION'");

		$refused = 0;

		// The sign-in flow: charge the account, and on refusal withhold the attempt.
		// The per-account limit here is 2. An empty password skips the hash check.
		for ($attempt = 1; $attempt <= 10_000; $attempt++) {
			$charge = auth_throttle_resolved_charge('login', 'alice', 0);

			if ($charge['refused']) {
				$refused++;
				auth_login_withhold('alice', '', 0, 0);
			}
		}

		$storage = auth_throttle_storage();
		$key     = 'auth_login_resolved:198.51.100.20' . "\0id:7";
		$row     = (string) $pdo->query('SELECT state FROM rate_limiter_state WHERE limiter_key = ' . $pdo->quote($storage->rowKey($key)))->fetchColumn();
		$state   = $storage->fetch($key);

		expect($refused)->toBe(9_998)
			->and(strlen($row))->toBeLessThan(2_048)
			->and($state?->expiresAt())->toBeLessThanOrEqual(microtime(true) + 2 * 600);
	});
});
