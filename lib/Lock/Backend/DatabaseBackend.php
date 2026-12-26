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

use Cacti\Clock\SystemClock;
use Cacti\Lock\Capabilities;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Key;
use Cacti\Lock\Lease;
use Cacti\Lock\LockBackend;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use PDO;
use PDOException;
use PDOStatement;
use Psr\Clock\ClockInterface;

/**
 * Locks kept as rows of a database table, so every process and host using
 * the database sees them. Each lock has a lease; a claimant that dies keeps
 * others out only until its lease ends.
 *
 * A row holds the SHA-256 of the lock name (key_id), the claimant's token
 * (key_token, up to 44 characters, so rows written by the earlier lock
 * implementation are honoured) and the end of the lease as Unix time
 * (key_expiration), one second longer than asked so that the server's whole
 * seconds never end a lease early. This is the layout of Cacti's
 * process_locks table. The table is created on first use when it is
 * missing, unless the caller has a transaction open.
 */
final class DatabaseBackend implements LockBackend {
	private readonly SqlDialect $dialect;

	/**
	 * @param string $table           The table, a plain SQL identifier.
	 * @param float  $defaultLifetime The lease in seconds when a claim asks for none.
	 */
	public function __construct(
		private readonly PDO $pdo,
		private readonly string $table = 'cacti_locks',
		private readonly float $defaultLifetime = 300.0,
		private readonly ClockInterface $clock = new SystemClock(),
	) {
		if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
			throw new LockMisuse(sprintf('The lock table name "%s" is not a plain SQL identifier.', $table));
		}

		if ($defaultLifetime < 1.0) {
			throw new LockMisuse('The default lock lifetime must be at least one second.');
		}

		$this->dialect = SqlDialect::forDriver($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
	}

	#[\Override]
	public function capabilities() : Capabilities {
		return new Capabilities(expiring: true);
	}

	#[\Override]
	public function claim(Key $key, Mode $mode, Wait $wait, ?float $lifetime) : ?Lease {
		$lifetime ??= $this->defaultLifetime;

		return StrictErrors::during($this->pdo, function () use ($key, $lifetime) : ?Lease {
			$claim  = $this->dialect->claim($this->table);
			$values = $this->dialect->claimValues(self::id($key), $key->token, self::serverSeconds($lifetime));

			try {
				$this->run($claim, $values);
			} catch (PDOException $e) {
				if (!$this->dialect->isMissingTable($e)) {
					throw $e;
				}

				if ($this->pdo->inTransaction()) {
					throw new LockBackendFailure(sprintf('The lock table "%s" is missing and cannot be created inside an open transaction.', $this->table), 0, $e);
				}

				$this->createTable();
				$this->run($claim, $values);
			}

			return $this->isOwner($key) ? Lease::after($lifetime, $this->clock) : null;
		});
	}

	#[\Override]
	public function renew(Key $key, float $lifetime) : ?Lease {
		return StrictErrors::during($this->pdo, function () use ($key, $lifetime) : ?Lease {
			$now = $this->dialect->now();
			$this->run(
				"UPDATE {$this->table} SET key_expiration = $now + ? WHERE key_id = ? AND key_token = ? AND key_expiration > $now",
				[self::serverSeconds($lifetime), self::id($key), $key->token],
			);

			return $this->isOwner($key) ? Lease::after($lifetime, $this->clock) : null;
		});
	}

	#[\Override]
	public function release(Key $key) : bool {
		return StrictErrors::during($this->pdo, fn () : bool => $this->run(
			"DELETE FROM {$this->table} WHERE key_id = ? AND key_token = ?",
			[self::id($key), $key->token],
		)->rowCount() > 0);
	}

	#[\Override]
	public function holds(Key $key) : bool {
		return StrictErrors::during($this->pdo, fn () : bool => $this->isOwner($key));
	}

	/**
	 * Creates the lock table when it does not exist.
	 */
	public function createTable() : void {
		StrictErrors::during($this->pdo, fn () => $this->pdo->exec($this->dialect->createTable($this->table)));
	}

	private function isOwner(Key $key) : bool {
		$now  = $this->dialect->now();
		$rows = $this->run(
			"SELECT COUNT(*) AS owned FROM {$this->table} WHERE key_id = ? AND key_token = ? AND key_expiration > $now",
			[self::id($key), $key->token],
		)->fetchAll(PDO::FETCH_ASSOC);

		return array_map(intval(...), array_column($rows, 'owned')) === [1];
	}

	/**
	 * @param list<int|string> $values
	 */
	private function run(string $sql, array $values) : PDOStatement {
		$statement = $this->pdo->prepare($sql);
		$statement->execute($values);

		return $statement;
	}

	private static function id(Key $key) : string {
		return hash('sha256', $key->name);
	}

	private static function serverSeconds(float $lifetime) : int {
		return (int) ceil($lifetime) + 1;
	}
}
