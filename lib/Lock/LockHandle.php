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

use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockError;
use Cacti\Lock\Exception\LockExtendFailed;
use Cacti\Lock\Exception\LockLapsed;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Exception\LockReleaseFailed;

/**
 * One claimant's handle on a named lock, created by Locker::lock().
 *
 * The handle remembers the lease of what it took. take() asks the backend,
 * waiting if told to: natively when the backend can and there is no time
 * limit, otherwise by retrying with the Locker's back-off. A busy lock is
 * the TakeOutcome::HeldElsewhere result, not an error.
 */
final class LockHandle {
	private ?Lease $lease = null;

	/**
	 * @param \Closure(int): void $pause
	 */
	public function __construct(
		private readonly Key $key,
		private readonly LockBackend $backend,
		private readonly Backoff $backoff,
		private readonly Clock $clock,
		private readonly \Closure $pause,
		private readonly ?float $lifetime,
		private readonly bool $giveBackWhenDropped,
	) {
	}

	public function __destruct() {
		if ($this->giveBackWhenDropped && $this->lease !== null) {
			$this->letGoQuietly();
		}
	}

	public function name() : string {
		return $this->key->name;
	}

	/**
	 * Takes the lock. A shared request on a backend that cannot share takes
	 * the lock exclusively.
	 *
	 * @throws LockBackendFailure when the backend fails
	 * @throws LockLapsed         when the lease ended before take() returned
	 */
	public function take(Mode $mode = Mode::Exclusive, ?Wait $wait = null) : TakeOutcome {
		$wait ??= Wait::no();
		$caps   = $this->backend->capabilities();
		$mode   = $caps->shared ? $mode : Mode::Exclusive;
		$lease  = $wait->blocks && $caps->blocking && $wait->maxSeconds === null
			? $this->ask(fn () : ?Lease => $this->backend->claim($this->key, $mode, $wait, $this->lifetime), 'take')
			: $this->poll($mode, $wait);

		if ($lease === null) {
			return TakeOutcome::HeldElsewhere;
		}

		$this->lease = $lease;
		$this->refuseLapsed($lease);

		return TakeOutcome::Taken;
	}

	/**
	 * Gives the held lock a new lifetime: $lifetime seconds, or the lifetime
	 * the lock was created with.
	 *
	 * @throws LockMisuse       when there is no lifetime, or it is not positive
	 * @throws LockExtendFailed when the lock is not held, was lost, or the backend fails
	 * @throws LockLapsed       when the new lease has already ended
	 */
	public function extend(?float $lifetime = null) : void {
		$lifetime ??= $this->lifetime ?? throw new LockMisuse(sprintf('The lock "%s" has no lifetime to extend.', $this->key->name));

		if ($lifetime <= 0.0) {
			throw new LockMisuse('A lock lifetime must be greater than zero seconds.');
		}

		if ($this->lease === null) {
			throw new LockExtendFailed(sprintf('The lock "%s" is not held, so it cannot be extended.', $this->key->name));
		}

		try {
			$renewed = $this->backend->renew($this->key, $lifetime);
		} catch (\Throwable $e) {
			throw new LockExtendFailed(sprintf('The backend could not extend the lock "%s": %s', $this->key->name, $e->getMessage()), 0, $e);
		}

		if ($renewed === null) {
			$this->lease = null;

			throw new LockExtendFailed(sprintf('The lock "%s" was lost before it could be extended.', $this->key->name));
		}

		$this->lease = $renewed;
		$this->refuseLapsed($renewed);
	}

	/**
	 * Whether the backend still counts this handle as holding the lock.
	 */
	public function isHeld() : bool {
		return $this->lease !== null && $this->ask(fn () : bool => $this->backend->holds($this->key), 'check');
	}

	/**
	 * Whether the lease of the held lock has ended.
	 */
	public function hasLapsed() : bool {
		return $this->lease?->hasLapsed($this->clock) ?? false;
	}

	/**
	 * Seconds left on the lease, or null when nothing is held or it never ends.
	 */
	public function secondsLeft() : ?float {
		return $this->lease?->secondsLeft($this->clock);
	}

	/**
	 * Gives the lock back.
	 *
	 * @throws LockReleaseFailed when the backend fails; the handle then still counts the lock as held
	 *
	 * @return bool True when the backend still had the lock for this handle.
	 */
	public function release() : bool {
		if ($this->lease === null) {
			return false;
		}

		try {
			$released = $this->backend->release($this->key);
		} catch (\Throwable $e) {
			throw new LockReleaseFailed(sprintf('The backend could not release the lock "%s": %s', $this->key->name, $e->getMessage()), 0, $e);
		}

		$this->lease = null;

		return $released;
	}

	/**
	 * Claims without native waiting, retrying with back-off while $wait allows.
	 */
	private function poll(Mode $mode, Wait $wait) : ?Lease {
		$once     = Wait::no();
		$limitMs  = $wait->maxSeconds === null ? null : $wait->maxSeconds * 1000;
		$waitedMs = 0;
		$round    = 0;
		$lease    = $this->ask(fn () : ?Lease => $this->backend->claim($this->key, $mode, $once, $this->lifetime), 'take');

		while ($lease === null && $wait->blocks) {
			$pauseMs = $this->backoff->pauseMs($round++);

			if ($limitMs !== null && $waitedMs + $pauseMs > $limitMs) {
				break;
			}

			($this->pause)($pauseMs * 1000);
			$waitedMs += $pauseMs;
			$lease = $this->ask(fn () : ?Lease => $this->backend->claim($this->key, $mode, $once, $this->lifetime), 'take');
		}

		return $lease;
	}

	/**
	 * Runs a backend call, turning foreign errors into LockBackendFailure.
	 *
	 * @template T
	 *
	 * @param \Closure(): T $call
	 *
	 * @return T
	 */
	private function ask(\Closure $call, string $doing) : mixed {
		try {
			return $call();
		} catch (LockError $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new LockBackendFailure(sprintf('The backend could not %s the lock "%s": %s', $doing, $this->key->name, $e->getMessage()), 0, $e);
		}
	}

	private function refuseLapsed(Lease $lease) : void {
		if (!$lease->hasLapsed($this->clock)) {
			return;
		}

		$this->letGoQuietly();

		throw new LockLapsed(sprintf('The lock "%s" lapsed before it could be used.', $this->key->name));
	}

	/**
	 * Gives the lock back where nobody can be told about a failure.
	 */
	private function letGoQuietly() : void {
		try {
			$this->backend->release($this->key);
		} catch (\Throwable) {
			// An expiring backend drops the lock when its lease ends; the others
			// when the process or the database connection ends.
		}

		$this->lease = null;
	}
}
