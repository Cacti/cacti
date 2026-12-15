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

namespace Cacti\Lock;

use Cacti\Lock\Exception\LockMisuse;

/**
 * Hands out lock handles that share one backend.
 *
 *     $locker = new Locker(new Backend\FileBackend(CACTI_PATH_CACHE . '/locks'));
 *     $handle = $locker->lock('poller.1', null);
 *
 *     if ($handle->take() === TakeOutcome::Taken) { ...; $handle->release(); }
 */
final readonly class Locker {
	/**
	 * @param ?\Closure(int): void $pause Sleeps for the given microseconds; usleep() by default.
	 */
	public function __construct(
		private LockBackend $backend,
		private Backoff $backoff = new Backoff(),
		private Clock $clock = new SystemClock(),
		private ?\Closure $pause = null,
	) {
	}

	/**
	 * A handle on the lock called $name. Nothing is taken until take().
	 *
	 * @param ?float $lifetime            Seconds a taken lock lasts on an expiring backend; null for no limit.
	 * @param bool   $giveBackWhenDropped Give the lock back when the handle is destroyed while still holding it.
	 */
	public function lock(string $name, ?float $lifetime, bool $giveBackWhenDropped = true) : LockHandle {
		if ($lifetime !== null && $lifetime <= 0.0) {
			throw new LockMisuse('A lock lifetime must be greater than zero seconds.');
		}

		return new LockHandle(Key::named($name), $this->backend, $this->backoff, $this->clock, $this->pause ?? usleep(...), $lifetime, $giveBackWhenDropped);
	}
}
