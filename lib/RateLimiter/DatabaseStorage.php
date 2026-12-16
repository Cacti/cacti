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

namespace Cacti\RateLimiter;

use Cacti\RateLimiter\Exception\InvalidConfigurationException;
use Cacti\RateLimiter\Exception\StorageContentionException;
use Cacti\RateLimiter\Exception\StorageException;
use PDO;
use PDOException;

/**
 * Limiter state in the rate_limiter_state table, shared by every web node
 * that uses the same database.
 *
 * withLock() runs inside a transaction that first upserts the key's row:
 * InnoDB then holds an exclusive lock on that row until commit, so
 * concurrent requests for one key take turns while other keys proceed.
 * While it waits for that lock the session's innodb_lock_wait_timeout is
 * lowered to $lockWaitSeconds, so a stuck holder delays a request by at
 * most that long; the previous value is put back afterwards. A transaction
 * that loses a deadlock is run again, up to three times in all. A lock wait
 * timeout, or a deadlock that outlasts the retries, is reported as
 * StorageContentionException, so callers refuse the attempt instead of
 * letting it through uncounted; it stays so even if the lock wait setting
 * cannot be put back afterwards. The operation also runs in strict SQL mode,
 * and save() refuses state longer than the column, so stored state is never
 * silently cut short. Any other database failure is reported as
 * StorageException (see LockFailure). When the caller has already opened a
 * transaction, the lock joins it and lasts until the caller commits.
 *
 * Rows are found by an HMAC-SHA256 of the limiter key under the site's
 * $keySecret, so client addresses and account names never appear in the
 * table and the stored values cannot be matched to them without the secret.
 */
final class DatabaseStorage implements Storage {
	public const string TABLE = 'rate_limiter_state';

	/** Size of the state column; longer state is refused, never cut short. */
	public const int STATE_BYTES = 2048;

	/** Largest expires_at the unsigned int column holds (early 2106). */
	private const int LATEST_EXPIRY = 4_294_967_295;

	private const int ATTEMPTS = 3;

	/** SQLSTATE of a transaction that InnoDB rolled back to break a deadlock. */
	private const string DEADLOCK = '40001';

	/**
	 * @param PDO    $connection      The database connection.
	 * @param string $keySecret       Secret that row keys are derived with; the same for every node of a site.
	 * @param int    $lockWaitSeconds The longest wait for another request's row lock; InnoDB accepts no less than one second.
	 *
	 * @throws InvalidConfigurationException When $lockWaitSeconds is below one.
	 */
	public function __construct(
		private readonly PDO $connection,
		#[\SensitiveParameter]
		private readonly string $keySecret,
		private readonly int $lockWaitSeconds = 2,
	) {
		if ($lockWaitSeconds < 1) {
			throw new InvalidConfigurationException(sprintf('The lock wait must last at least one second, not %d.', $lockWaitSeconds));
		}
	}

	/**
	 * @param string $key A limiter key.
	 *
	 * @return string The row key that stands for it.
	 */
	public function rowKey(string $key) : string {
		return hash_hmac('sha256', $key, $this->keySecret);
	}

	#[\Override]
	public function fetch(string $key) : ?LimiterState {
		$payload = $this->guarded(function () use ($key) : mixed {
			$statement = $this->connection->prepare('SELECT state FROM ' . self::TABLE . ' WHERE limiter_key = ? FOR UPDATE');
			$statement->execute([$this->rowKey($key)]);

			return $statement->fetchColumn();
		});

		return is_string($payload) ? StateCodec::decode($key, $payload) : null;
	}

	#[\Override]
	public function save(LimiterState $state) : void {
		$encoded = StateCodec::encode($state);

		if (strlen($encoded) > self::STATE_BYTES) {
			throw new StorageContentionException(sprintf('The limiter state of this key is too large to store: %d bytes, at most %d.', strlen($encoded), self::STATE_BYTES));
		}

		$this->guarded(function () use ($state, $encoded) : void {
			$this->connection->prepare('INSERT INTO ' . self::TABLE . ' (limiter_key, state, expires_at) VALUES (?, ?, ?)
				ON DUPLICATE KEY UPDATE state = VALUES(state), expires_at = VALUES(expires_at)')
				->execute([$this->rowKey($state->key()), $encoded, min(ceil($state->expiresAt()), self::LATEST_EXPIRY)]);
		});
	}

	#[\Override]
	public function delete(string $key) : void {
		$this->guarded(function () use ($key) : void {
			$this->connection->prepare('DELETE FROM ' . self::TABLE . ' WHERE limiter_key = ?')->execute([$this->rowKey($key)]);
		});
	}

	#[\Override]
	public function withLock(string $key, \Closure $operation) : mixed {
		return $this->guarded(function () use ($key, $operation) : mixed {
			$current = $this->connection->prepare('SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.sql_mode');
			$current->execute();
			/** @var array{0: mixed, 1: mixed} $session One row always comes back. */
			$session           = $current->fetch(PDO::FETCH_NUM);
			[$previous, $mode] = $session;
			$this->setSession($this->lockWaitSeconds, $mode, true);

			$failure = null;

			try {
				if ($this->connection->inTransaction()) {
					$this->lockRow($key);

					return $operation();
				}

				return $this->inTransaction($key, $operation);
			} catch (StorageContentionException $e) {
				$failure = $e;

				throw $e;
			} catch (PDOException|StorageException $e) {
				$failure = LockFailure::classify($e);

				throw $failure;
			} finally {
				try {
					$this->setSession($previous, $mode, false);
				} catch (PDOException $restore) {
					// A refusal for contention stands even when the setting
					// cannot be put back; anything else reports the restore.
					if (!$failure instanceof StorageContentionException) {
						throw $restore;
					}
				}
			}
		});
	}

	#[\Override]
	public function purgeExpired(float $now) : int {
		return $this->guarded(function () use ($now) : int {
			$statement = $this->connection->prepare('DELETE FROM ' . self::TABLE . ' WHERE expires_at <= ?');
			$statement->execute([floor($now)]);

			return $statement->rowCount();
		});
	}

	/**
	 * Run $operation in a transaction of its own that holds the row lock,
	 * starting again when InnoDB rolled it back to break a deadlock.
	 *
	 * @template T
	 *
	 * @param \Closure(): T $operation
	 *
	 * @return T
	 */
	private function inTransaction(string $key, \Closure $operation, int $attempt = 1) : mixed {
		$this->connection->beginTransaction();

		try {
			$this->lockRow($key);
			$result = $operation();
			$this->connection->commit();

			return $result;
		} catch (\Throwable $e) {
			if ($this->connection->inTransaction()) {
				$this->connection->rollBack();
			}

			if ($attempt < self::ATTEMPTS && self::lostDeadlock($e)) {
				return $this->inTransaction($key, $operation, $attempt + 1);
			}

			throw $e;
		}
	}

	/**
	 * Take the row lock for $key, creating an empty row when there is none.
	 * An upsert that finds the row locks it exclusively, as an insert does.
	 */
	private function lockRow(string $key) : void {
		$this->connection->prepare('INSERT INTO ' . self::TABLE . " (limiter_key, state, expires_at) VALUES (?, '', 0)
			ON DUPLICATE KEY UPDATE limiter_key = limiter_key")
			->execute([$this->rowKey($key)]);
	}

	/**
	 * Set the session's lock wait and SQL mode; $strict adds STRICT_ALL_TABLES,
	 * so a value too long for its column fails instead of being cut short.
	 */
	private function setSession(mixed $seconds, mixed $mode, bool $strict) : void {
		$this->connection->prepare('SET SESSION innodb_lock_wait_timeout = CAST(? AS UNSIGNED), sql_mode = ' . ($strict ? "CONCAT_WS(',', ?, 'STRICT_ALL_TABLES')" : '?'))
			->execute([$seconds, $mode]);
	}

	/**
	 * Whether $e, or the database error a limiter exception wraps, is InnoDB
	 * breaking a deadlock. PDO reports the SQLSTATE as the exception code.
	 */
	private static function lostDeadlock(\Throwable $e) : bool {
		$cause = $e instanceof PDOException ? $e : $e->getPrevious();

		return $cause?->getCode() === self::DEADLOCK;
	}

	/**
	 * Run $operation with PDO errors raised as exceptions, whatever error
	 * mode the shared connection normally uses, and report them as
	 * StorageException. Other exceptions pass through unchanged.
	 *
	 * @template T
	 *
	 * @param \Closure(): T $operation
	 *
	 * @return T
	 */
	private function guarded(\Closure $operation) : mixed {
		$mode = $this->connection->getAttribute(PDO::ATTR_ERRMODE);
		$this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		try {
			return $operation();
		} catch (PDOException $e) {
			throw new StorageException('Limiter storage failed: ' . $e->getMessage(), previous: $e);
		} finally {
			$this->connection->setAttribute(PDO::ATTR_ERRMODE, $mode);
		}
	}
}
