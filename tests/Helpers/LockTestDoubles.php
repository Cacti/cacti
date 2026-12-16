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

namespace Cacti\Tests\Lock;

use Cacti\Clock\ClockInterface;
use Cacti\Clock\MockClock;
use Cacti\Lock\Capabilities;
use Cacti\Lock\Key;
use Cacti\Lock\Lease;
use Cacti\Lock\LockBackend;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use PDO;

/**
 * A clock the test moves by hand, which records the pauses asked of it.
 */
final class ManualClock implements ClockInterface {
	/** @var list<float|int> seconds, in the order they were asked for */
	public array $pauses = [];

	private MockClock $clock;

	public function __construct(float $time = 5000.0) {
		$this->clock = new MockClock(sprintf('@%.6F', $time));
	}

	#[\Override]
	public function now() : \DateTimeImmutable {
		return $this->clock->now();
	}

	#[\Override]
	public function sleep(float|int $seconds) : void {
		$this->pauses[] = $seconds;
		$this->advance($seconds);
	}

	#[\Override]
	public function withTimeZone(\DateTimeZone|string $timezone) : static {
		throw new \LogicException('The lock code does not use time zones.');
	}

	public function advance(float $seconds) : void {
		$this->clock->sleep($seconds);
	}
}

/**
 * A backend whose answers the test sets, recording every call.
 */
final class ScriptedBackend implements LockBackend {
	/** @var list<string> */
	public array $calls = [];

	/** @var list<Lease|\Throwable|null> answers for successive claim() calls; null means held elsewhere */
	public array $claims = [];

	public Lease|\Throwable|null $renewal = null;

	public bool|\Throwable $released = true;

	public bool|\Throwable $holding = true;

	public ?float $claimTakes = null;

	public function __construct(private readonly Capabilities $capabilities, private readonly ?ManualClock $clock = null) {
	}

	public function capabilities() : Capabilities {
		return $this->capabilities;
	}

	public function claim(Key $key, Mode $mode, Wait $wait, ?float $lifetime) : ?Lease {
		$this->calls[] = sprintf('claim:%s:%s:%s', $mode->value, $wait->blocks ? 'wait' : 'no', $lifetime ?? 'none');

		if ($this->claimTakes !== null) {
			$this->clock?->advance($this->claimTakes);
		}

		$answer = array_shift($this->claims);

		if ($answer instanceof \Throwable) {
			throw $answer;
		}

		return $answer;
	}

	public function renew(Key $key, float $lifetime) : ?Lease {
		$this->calls[] = 'renew:' . $lifetime;

		if ($this->renewal instanceof \Throwable) {
			throw $this->renewal;
		}

		return $this->renewal;
	}

	public function release(Key $key) : bool {
		$this->calls[] = 'release';

		if ($this->released instanceof \Throwable) {
			throw $this->released;
		}

		return $this->released;
	}

	public function holds(Key $key) : bool {
		$this->calls[] = 'holds';

		if ($this->holding instanceof \Throwable) {
			throw $this->holding;
		}

		return $this->holding;
	}
}

/**
 * A sqlite connection that reports itself as MySQL and answers the named
 * lock functions, so the named lock backend runs in unit tests. The lock
 * table is shared by every instance, which lets two instances stand in for
 * two server connections.
 */
// PHP 8.4 added Pdo\Sqlite::createFunction() and PHP 8.5 deprecates
// PDO::sqliteCreateFunction(), so extend the SQLite subclass from PHP 8.4 on.
// Check the version, not the class: a polyfill defines Pdo\Sqlite on PHP 8.3.
if (!class_exists(NamedLockServerConnection::class, false)) {
	class_alias(PHP_VERSION_ID >= 80400 ? \Pdo\Sqlite::class : PDO::class, NamedLockServerConnection::class);
}

final class NamedLockServer extends NamedLockServerConnection {
	/** @var array<string, int> lock name => owning connection */
	public static array $owners = [];

	private static int $connections = 0;

	public readonly int $connection;

	/** @var list<array{string, int}> GET_LOCK calls as [name, timeout] */
	public array $requests = [];

	/** @var list<string> */
	public array $statements = [];

	public ?int $forcedAnswer = null;

	public bool $answersNull = false;

	public ?string $schema = 'cacti_main';

	public function __construct() {
		parent::__construct('sqlite::memory:');

		$this->connection = ++self::$connections;
		// MySQL with emulated prepares returns every value as a string.
		$this->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
		$define = PHP_VERSION_ID >= 80400 ? $this->createFunction(...) : $this->sqliteCreateFunction(...);
		$define('CONNECTION_ID', fn () : int => $this->connection, 0);
		$define('DATABASE', fn () : ?string => $this->schema, 0);
		$define('GET_LOCK', $this->getLock(...), 2);
		$define('RELEASE_LOCK', $this->releaseLock(...), 1);
		$define('IS_USED_LOCK', static fn (string $name) : ?int => self::$owners[$name] ?? null, 1);
	}

	#[\Override]
	public function getAttribute(int $attribute) : mixed {
		return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
	}

	#[\Override]
	public function prepare(string $query, array $options = []) : \PDOStatement|false {
		$this->statements[] = $query;

		return parent::prepare($query, $options);
	}

	public function getLock(string $name, int $timeout) : ?int {
		$this->requests[] = [$name, $timeout];

		if ($this->answersNull) {
			return null;
		}

		if ($this->forcedAnswer !== null) {
			return $this->forcedAnswer;
		}

		if ((self::$owners[$name] ?? $this->connection) !== $this->connection) {
			return 0;
		}

		self::$owners[$name] = $this->connection;

		return 1;
	}

	public function releaseLock(string $name) : ?int {
		if ((self::$owners[$name] ?? null) !== $this->connection) {
			return 0;
		}

		unset(self::$owners[$name]);

		return 1;
	}
}

/**
 * A sqlite connection that claims a driver the database backend does not
 * support.
 */
final class UnsupportedDriverPdo extends PDO {
	public function __construct() {
		parent::__construct('sqlite::memory:');
	}

	#[\Override]
	public function getAttribute(int $attribute) : mixed {
		return $attribute === PDO::ATTR_DRIVER_NAME ? 'oci' : parent::getAttribute($attribute);
	}
}

/**
 * Builds a PDOException with a given SQLSTATE, as a driver raises it.
 */
function sqlstate_error(string $sqlstate, string $message) : \PDOException {
	$error = new \PDOException($message);
	(new \ReflectionProperty(\Exception::class, 'code'))->setValue($error, $sqlstate);

	return $error;
}
