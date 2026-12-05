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

use Cacti\RateLimiter\Exception\StorageContentionException;
use Cacti\RateLimiter\Exception\StorageException;
use PDOException;

/**
 * Sorts a database failure raised while a key's row was being locked or
 * updated into one of two kinds:
 *
 * - contention: a lock wait timeout (driver error 1205) or a deadlock
 *   (1213) that persisted through the retries. Other requests for the key
 *   hold its row, which flooding one key with parallel attempts can bring
 *   about, so the attempt must be refused: StorageContentionException;
 * - anything else, such as a missing table, a read-only or full database,
 *   a lost connection or a cluster node that is not ready: the storage
 *   cannot be used, which an attacker cannot bring about, so callers may
 *   let the attempt proceed: StorageException.
 */
final class LockFailure {
	/** MariaDB/MySQL driver errors that mean another request holds the row. */
	private const array CONTENTION = [1205, 1213];

	public static function classify(PDOException|StorageException $failure) : StorageException|StorageContentionException {
		/** @var PDOException $cause A StorageException wraps the PDOException it reports; a bare one stands for itself. */
		$cause = $failure->getPrevious() ?? $failure;

		if (in_array($cause->errorInfo[1] ?? null, self::CONTENTION, true)) {
			return new StorageContentionException('The limiter record is busy and the attempt cannot be counted: ' . $cause->getMessage(), previous: $cause);
		}

		return new StorageException('Limiter storage failed: ' . $cause->getMessage(), previous: $cause);
	}
}
