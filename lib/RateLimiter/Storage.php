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

/**
 * Where limiters keep their state between requests.
 *
 * A limiter reads, decides and writes inside withLock(), so an
 * implementation shared between processes must make that sequence atomic
 * for the key.
 */
interface Storage {
	/**
	 * @throws StorageException When the state cannot be read.
	 */
	public function fetch(string $key) : ?LimiterState;

	/**
	 * @throws StorageException When the state cannot be written.
	 */
	public function save(LimiterState $state) : void;

	/**
	 * @throws StorageException When the state cannot be removed.
	 */
	public function delete(string $key) : void;

	/**
	 * Run $operation while no other caller can change the state of $key.
	 *
	 * @template T
	 *
	 * @param string        $key       The limiter key.
	 * @param \Closure(): T $operation The read-decide-write sequence.
	 *
	 * @throws StorageContentionException When the lock cannot be taken or held, for example
	 *                                    because other requests hold it; the attempt was not counted.
	 * @throws StorageException           When the storage cannot be used at all.
	 *
	 * @return T What $operation returned.
	 */
	public function withLock(string $key, \Closure $operation) : mixed;

	/**
	 * Remove state that expired at or before $now.
	 *
	 * @param float $now Unix time.
	 *
	 * @throws StorageException When the state cannot be removed.
	 *
	 * @return int How many entries were removed.
	 */
	public function purgeExpired(float $now) : int;
}
