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

use Cacti\RateLimiter\Exception\BookingNotSupportedException;
use Cacti\RateLimiter\Exception\InvalidConfigurationException;

/**
 * Several limiters that must all allow an attempt.
 *
 * Every limiter is asked on every attempt, even after one has refused, so
 * each one's count reflects every attempt it saw. The answer is the
 * decision that holds the caller back the most.
 */
final class CompoundLimiter implements Limiter {
	/** @var non-empty-array<Limiter> */
	private readonly array $limiters;

	/**
	 * @throws InvalidConfigurationException When no limiter is given.
	 */
	public function __construct(Limiter ...$limiters) {
		if ($limiters === []) {
			throw new InvalidConfigurationException('A compound limiter needs at least one limiter.');
		}

		$this->limiters = $limiters;
	}

	#[\Override]
	public function attempt(int $tokens = 1) : Decision {
		$decisions = array_map(static fn (Limiter $limiter) : Decision => $limiter->attempt($tokens), $this->limiters);
		$answer    = array_shift($decisions);

		foreach ($decisions as $decision) {
			if (self::holdBack($decision) > self::holdBack($answer)) {
				$answer = $decision;
			}
		}

		return $answer;
	}

	#[\Override]
	public function book(int $tokens = 1, ?float $maxWait = null) : Booking {
		throw new BookingNotSupportedException(self::class);
	}

	#[\Override]
	public function refund(int $tokens = 1) : void {
		foreach ($this->limiters as $limiter) {
			$limiter->refund($tokens);
		}
	}

	#[\Override]
	public function clear() : void {
		foreach ($this->limiters as $limiter) {
			$limiter->clear();
		}
	}

	/**
	 * How far a decision holds the caller back, compared element by element.
	 * A refusal outweighs an allowance. Between refusals the later time to try
	 * again counts first, then fewer tokens left. Between allowances fewer
	 * tokens left counts first: an allowance's time is the moment its limiter
	 * decided, which only says which limiter was asked last. Equal decisions
	 * keep the earlier limiter's answer.
	 *
	 * @return array{0: bool, 1: float|int, 2: float|int}
	 */
	private static function holdBack(Decision $decision) : array {
		$retry = Time::toFloat($decision->retryAt());
		$fewer = -($decision->remaining() ?? PHP_INT_MAX);

		if ($decision->allowed()) {
			// PHP orders arrays of different lengths by length, so an allowance
			// missing an item would still rank below every refusal.
			return [false, $fewer, $retry]; // @pest-mutate-ignore: RemoveArrayItem
		}

		return [true, $retry, $fewer];
	}
}
