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

namespace Cacti\Lock\Backend;

use Cacti\Lock\Capabilities;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Key;
use Cacti\Lock\Lease;
use Cacti\Lock\LockBackend;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use PDO;

/**
 * Locks kept as MySQL/MariaDB named locks (GET_LOCK()), which belong to one
 * database connection and end with it, so a claimant that dies lets go at
 * once. They have no lease.
 *
 * The server lets a connection take a name it already has, so the backend
 * also notes which key holds each name on each connection: two keys on one
 * connection exclude each other as two connections do. A note is only
 * trusted while the server agrees (RELEASE_ALL_LOCKS() or a reconnect can
 * end a lock behind the backend).
 *
 * Named locks are server-wide, so the backend puts the current database
 * (schema) in front of every name: Cacti installs sharing a database server
 * never block each other. A resulting name longer than the server's 64
 * characters is replaced by a hash of it.
 */
final class NamedLockBackend implements LockBackend {
	/** @var ?\WeakMap<PDO, array<string, string>> per connection: server name => token of the key holding it */
	private static ?\WeakMap $byConnection = null;

	/** @var \WeakMap<Key, string> key => server name, for what this backend took */
	private readonly \WeakMap $taken;

	private readonly int $longestWait;

	private readonly string $scope;

	/**
	 * @param ?int $longestWait Seconds a waiting claim lets the server wait; a
	 *                          year by default, because MariaDB rejects the
	 *                          negative value MySQL takes as "forever".
	 */
	public function __construct(private readonly PDO $pdo, ?int $longestWait = null) {
		$driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

		if ($driver !== 'mysql') {
			throw new LockMisuse(sprintf('Named locks need a MySQL or MariaDB connection, not "%s".', $driver));
		}

		if ($longestWait !== null && $longestWait < 0) {
			throw new LockMisuse('The longest named lock wait cannot be negative.');
		}

		// A year: how long GET_LOCK() waits when asked to wait with no limit.
		$this->longestWait = $longestWait ?? 31_536_000;
		$this->taken       = new \WeakMap();
		$this->scope       = StrictErrors::during($pdo, static function () use ($pdo) : string {
			$statement = $pdo->prepare('SELECT DATABASE()');
			$statement->execute();

			return (string) $statement->fetchColumn();
		});
	}

	#[\Override]
	public function capabilities() : Capabilities {
		return new Capabilities(blocking: true);
	}

	/**
	 * The name used on the server for $key: the database, a dot and the lock
	 * name, hashed when that is longer than 64 characters.
	 */
	public function serverName(Key $key) : string {
		$name = $this->scope . '.' . $key->name;

		return strlen($name) <= 64 ? $name : 'cacti.lock.' . substr(hash('sha256', $name), 0, 53);
	}

	#[\Override]
	public function claim(Key $key, Mode $mode, Wait $wait, ?float $lifetime) : ?Lease {
		$name  = $this->serverName($key);
		$owner = $this->notes()[$name] ?? null;

		if ($owner !== null && !$this->serverHolds($name)) {
			$this->unnote($name);
			$owner = null;
		}

		if ($owner !== null) {
			return $owner === $key->token ? Lease::forever() : null;
		}

		$answer = $this->scalar('SELECT GET_LOCK(?, ?)', [$name, $wait->blocks ? $this->longestWait : 0]);

		if ($answer === null) {
			throw new LockBackendFailure(sprintf('The database server could not take the named lock "%s".', $name));
		}

		if ($answer === 0) {
			return null;
		}

		self::connections()[$this->pdo]  = [$name => $key->token] + $this->notes();
		$this->taken[$key]               = $name;

		return Lease::forever();
	}

	#[\Override]
	public function renew(Key $key, float $lifetime) : ?Lease {
		return $this->holds($key) ? Lease::forever() : null;
	}

	#[\Override]
	public function release(Key $key) : bool {
		$name = $this->taken[$key] ?? null;

		if ($name === null || ($this->notes()[$name] ?? null) !== $key->token) {
			return false;
		}

		$this->scalar('SELECT RELEASE_LOCK(?)', [$name]);
		$this->unnote($name);
		unset($this->taken[$key]);

		return true;
	}

	#[\Override]
	public function holds(Key $key) : bool {
		$name = $this->taken[$key] ?? null;

		return $name !== null && ($this->notes()[$name] ?? null) === $key->token && $this->serverHolds($name);
	}

	private function serverHolds(string $name) : bool {
		return $this->scalar('SELECT IS_USED_LOCK(?) = CONNECTION_ID()', [$name]) === 1;
	}

	/**
	 * @return array<string, string> server name => token, for this connection
	 */
	private function notes() : array {
		return self::connections()[$this->pdo] ?? [];
	}

	private function unnote(string $name) : void {
		$notes = $this->notes();
		unset($notes[$name]);
		self::connections()[$this->pdo] = $notes;
	}

	/**
	 * @return \WeakMap<PDO, array<string, string>>
	 */
	private static function connections() : \WeakMap {
		return self::$byConnection ??= new \WeakMap();
	}

	/**
	 * @param list<int|string> $values
	 */
	private function scalar(string $sql, array $values) : ?int {
		return StrictErrors::during($this->pdo, function () use ($sql, $values) : ?int {
			$statement = $this->pdo->prepare($sql);
			$statement->execute($values);
			$value = $statement->fetchColumn();

			return $value === null ? null : (int) $value;
		});
	}
}
