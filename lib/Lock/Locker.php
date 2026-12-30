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

use Cacti\Clock\ClockInterface;
use Cacti\Clock\SystemClock;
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
	 * @param ClockInterface $clock Tells when a lease ends, and pauses between attempts.
	 */
	public function __construct(
		private LockBackend $backend,
		private Backoff $backoff = new Backoff(),
		private ClockInterface $clock = new SystemClock(),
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

		return new LockHandle(Key::named($name), $this->backend, $this->backoff, $this->clock, $lifetime, $giveBackWhenDropped);
	}
}
