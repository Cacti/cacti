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
use Cacti\RateLimiter\Exception\WaitTooLongException;

/**
 * The token bucket policy: up to "capacity" tokens at once, topped up by
 * the refill at the end of every period.
 */
final class TokenBucketLimiter implements Limiter {
	/** Bookings reach at most this many refill periods ahead, which bounds the debt. */
	public const int HORIZON = 64;

	/**
	 * @param string  $key      Storage key of this limiter.
	 * @param int     $capacity The most tokens the bucket holds.
	 * @param Refill  $refill   How the bucket fills.
	 * @param Storage $storage  Where the bucket is kept.
	 * @param Clock   $clock    The time source.
	 */
	public function __construct(
		private readonly string $key,
		private readonly int $capacity,
		private readonly Refill $refill,
		private readonly Storage $storage,
		private readonly Clock $clock = new SystemClock(),
	) {
	}

	#[\Override]
	public function attempt(int $tokens = 1) : Decision {
		TokenCount::check($tokens, $this->capacity);

		return $this->storage->withLock($this->key, fn () : Decision => $this->decide($tokens));
	}

	#[\Override]
	public function book(int $tokens = 1, ?float $maxWait = null) : Booking {
		TokenCount::check($tokens, $this->capacity);

		return $this->storage->withLock($this->key, fn () : Booking => $this->settle($tokens, $maxWait));
	}

	#[\Override]
	public function refund(int $tokens = 1) : void {
		TokenCount::check($tokens, $this->capacity);

		$this->storage->withLock($this->key, function () use ($tokens) : void {
			$state = $this->standing()[0];

			$this->storage->save($state->withTokens(min($this->capacity, $state->tokens + $tokens)));
		});
	}

	#[\Override]
	public function clear() : void {
		$this->storage->delete($this->key);
	}

	private function decide(int $tokens) : Decision {
		[$state, $now] = $this->standing();

		if ($tokens === 0) {
			return $this->decision(true, $state, $this->freeAt($state, 1, $now));
		}

		$at = $this->freeAt($state, $tokens, $now);

		if ($at > $now) {
			return $this->decision(false, $state, $at);
		}

		return $this->take($state, $tokens, $now);
	}

	private function settle(int $tokens, ?float $maxWait) : Booking {
		[$state, $now] = $this->standing();

		if ($tokens === 0) {
			$at = $this->freeAt($state, 1, $now);

			return new Booking($at, $this->decision(true, $state, $at), $this->clock);
		}

		$at = $this->freeAt($state, $tokens, $now);

		// Nothing compares as longer than NAN, so it would accept any wait.
		if ($maxWait !== null && is_nan($maxWait)) {
			throw new InvalidConfigurationException('The longest wait for a booking must be a number of seconds.');
		}

		$longest = min($maxWait ?? INF, self::HORIZON * $this->refill->everySeconds);

		if ($at - $now > $longest) {
			throw new WaitTooLongException($at - $now, $longest, $this->decision(false, $state, $at));
		}

		if ($at > $now) {
			$state = $state->withTokens($state->tokens - $tokens);
			$this->storage->save($state);

			return new Booking($at, $this->decision(false, $state, $at), $this->clock);
		}

		return new Booking($now, $this->take($state, $tokens, $now), $this->clock);
	}

	/**
	 * The stored bucket topped up to now, and the time to decide at. A node
	 * whose clock lags the node that last topped the bucket up decides as of
	 * that top-up.
	 *
	 * @return array{0: BucketState, 1: float}
	 */
	private function standing() : array {
		$now    = $this->clock->now();
		$stored = $this->storage->fetch($this->key);
		$state  = $stored instanceof BucketState && $stored->capacity === $this->capacity && $stored->refill == $this->refill
			? $stored->topUp($now)
			: BucketState::fresh($this->key, $this->capacity, $this->refill, $now);

		return [$state, max($now, $state->refilledAt)];
	}

	private function take(BucketState $state, int $tokens, float $now) : Decision {
		$state = $state->withTokens($state->tokens - $tokens);
		$this->storage->save($state);

		return $this->decision(true, $state, $this->freeAt($state, 1, $now));
	}

	/**
	 * When the bucket will hold $tokens: now if it already does, otherwise at
	 * the end of the period that brings the last missing token.
	 */
	private function freeAt(BucketState $state, int $tokens, float $now) : float {
		return max($now, $state->refilledAt + $this->refill->secondsUntil($tokens - $state->tokens));
	}

	private function decision(bool $allowed, BucketState $state, float $retry) : Decision {
		return new Decision($allowed, max(0, $state->tokens), Time::toDateTime($retry), $this->capacity);
	}
}
