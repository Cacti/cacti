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
 * The fixed window and sliding window policies.
 *
 * Both allow "max" tokens per window of "windowSeconds". The sliding
 * window also counts the previous window, weighted by how much of it still
 * overlaps the last windowSeconds, so the allowance grows back gradually
 * instead of all at once at a window boundary.
 */
final class WindowLimiter implements Limiter {
	/** Bookings reach at most this many windows ahead, which bounds the stored state. */
	public const int HORIZON = 64;

	private readonly bool $sliding;

	/**
	 * @param string  $key           Storage key of this limiter.
	 * @param int     $max           Tokens per window.
	 * @param int     $windowSeconds Window length.
	 * @param Policy  $policy        FixedWindow or SlidingWindow.
	 * @param Storage $storage       Where the counts are kept.
	 * @param Clock   $clock         The time source.
	 */
	public function __construct(
		private readonly string $key,
		private readonly int $max,
		private readonly int $windowSeconds,
		Policy $policy,
		private readonly Storage $storage,
		private readonly Clock $clock = new SystemClock(),
	) {
		$this->sliding = $policy === Policy::SlidingWindow;
	}

	#[\Override]
	public function attempt(int $tokens = 1) : Decision {
		TokenCount::check($tokens, $this->max);

		return $this->storage->withLock($this->key, fn () : Decision => $this->decide($tokens));
	}

	#[\Override]
	public function book(int $tokens = 1, ?float $maxWait = null) : Booking {
		TokenCount::check($tokens, $this->max);

		return $this->storage->withLock($this->key, fn () : Booking => $this->settle($tokens, $maxWait));
	}

	#[\Override]
	public function refund(int $tokens = 1) : void {
		TokenCount::check($tokens, $this->max);

		$this->storage->withLock($this->key, function () use ($tokens) : void {
			$this->storage->save($this->standing()[0]->withoutHits(0, $tokens));
		});
	}

	#[\Override]
	public function clear() : void {
		$this->storage->delete($this->key);
	}

	private function decide(int $tokens) : Decision {
		[$state, $now] = $this->standing();

		if ($tokens === 0) {
			return $this->peek($state, $now);
		}

		[$offset, $at] = $this->firstFit($state, $tokens, $now);

		if ($at > $now) {
			return $this->decision(false, $state, $now, $at);
		}

		return $this->record($state->withHits($offset, $tokens), $now);
	}

	private function settle(int $tokens, ?float $maxWait) : Booking {
		[$state, $now] = $this->standing();

		if ($tokens === 0) {
			$peek = $this->peek($state, $now);

			return new Booking(Time::toFloat($peek->retryAt()), $peek, $this->clock);
		}

		[$offset, $at] = $this->firstFit($state, $tokens, $now);

		// Nothing compares as longer than NAN, so it would accept any wait.
		if ($maxWait !== null && is_nan($maxWait)) {
			throw new InvalidConfigurationException('The longest wait for a booking must be a number of seconds.');
		}

		$longest = min($maxWait ?? INF, self::HORIZON * $this->windowSeconds);

		if ($at - $now > $longest) {
			throw new WaitTooLongException($at - $now, $longest, $this->decision(false, $state, $now, $at));
		}

		$state = $state->withHits($offset, $tokens);

		if ($at > $now) {
			$this->storage->save($state);

			return new Booking($at, $this->decision(false, $state, $now, $at), $this->clock);
		}

		return new Booking($now, $this->record($state, $now), $this->clock);
	}

	/**
	 * The stored windows moved up to now, and the time to decide at. A node
	 * whose clock lags the node that opened the current window decides as of
	 * that window's start.
	 *
	 * @return array{0: WindowState, 1: float}
	 */
	private function standing() : array {
		$now    = $this->clock->now();
		$stored = $this->storage->fetch($this->key);
		$state  = $stored instanceof WindowState && $stored->intervalSeconds === $this->windowSeconds
			? $stored->advance($now)
			: WindowState::fresh($this->key, $this->windowSeconds, $now);

		return [$state, max($now, $state->start)];
	}

	private function record(WindowState $state, float $now) : Decision {
		$this->storage->save($state);

		return $this->peek($state, $now);
	}

	private function peek(WindowState $state, float $now) : Decision {
		return $this->decision(true, $state, $now, $this->firstFit($state, 1, $now)[1]);
	}

	private function decision(bool $allowed, WindowState $state, float $now, float $retry) : Decision {
		return new Decision($allowed, $this->remaining($state, $now), Time::toDateTime($retry), $this->max);
	}

	/**
	 * Tokens counted against the current window at $now.
	 */
	private function used(WindowState $state, float $now) : float {
		if (!$this->sliding) {
			return $state->count(0);
		}

		$overlap = 1 - ($now - $state->start) / $this->windowSeconds;

		return $state->count(-1) * $overlap + $state->count(0);
	}

	private function remaining(WindowState $state, float $now) : int {
		return max(0, (int) floor($this->max - $this->used($state, $now)));
	}

	/**
	 * The first window with room for $tokens more, and the first moment in it
	 * they fit. In a sliding window the previous window's weight falls
	 * linearly, so the moment is when it has fallen far enough.
	 *
	 * @return array{0: int, 1: float} The window offset and the Unix time.
	 */
	private function firstFit(WindowState $state, int $tokens, float $now) : array {
		$offset = 0;

		while ($state->count($offset) + $tokens > $this->max) {
			$offset++;
		}

		$room = $this->max - $state->count($offset) - $tokens;
		$at   = $state->windowStart($offset);

		if ($this->sliding && $state->count($offset - 1) > $room) {
			$at += (1 - $room / $state->count($offset - 1)) * $this->windowSeconds;
		}

		return [$offset, max($now, $at)];
	}
}
