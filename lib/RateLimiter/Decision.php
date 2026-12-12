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

use Cacti\RateLimiter\Exception\LimitExceededException;
use DateTimeImmutable;

/**
 * What a limiter answered to one attempt.
 *
 * remaining() and capacity() are null for a limiter that sets no limit.
 */
final readonly class Decision {
	/**
	 * @param bool              $allowed   Whether the attempt may go ahead.
	 * @param int|null          $remaining Tokens still free at the moment of the decision.
	 * @param DateTimeImmutable $retryAt   For a refusal, when the requested tokens are free;
	 *                                     otherwise when the next token is.
	 * @param int|null          $capacity  The most tokens the limiter ever holds.
	 */
	public function __construct(
		private bool $allowed,
		private ?int $remaining,
		private DateTimeImmutable $retryAt,
		private ?int $capacity,
	) {
	}

	/**
	 * An allowance from a limiter that counts nothing.
	 *
	 * @param DateTimeImmutable $at When the attempt was made.
	 *
	 * @return self
	 */
	public static function unlimited(DateTimeImmutable $at) : self {
		return new self(true, null, $at, null);
	}

	public function allowed() : bool {
		return $this->allowed;
	}

	public function remaining() : ?int {
		return $this->remaining;
	}

	public function retryAt() : DateTimeImmutable {
		return $this->retryAt;
	}

	public function capacity() : ?int {
		return $this->capacity;
	}

	/**
	 * @throws LimitExceededException When the attempt was refused.
	 *
	 * @return static This decision, when the attempt was allowed.
	 */
	public function orFail() : static {
		if (!$this->allowed) {
			throw new LimitExceededException($this);
		}

		return $this;
	}

	/**
	 * Whole seconds, rounded up, until retryAt(), as an HTTP Retry-After
	 * value (RFC 9110, section 10.2.3).
	 *
	 * @param Clock $clock The time source.
	 *
	 * @return int Zero once that time has passed.
	 */
	public function retryAfterSeconds(Clock $clock = new SystemClock()) : int {
		return max(0, (int) ceil(Time::toFloat($this->retryAt) - $clock->now()));
	}

	/**
	 * Block until retryAt().
	 *
	 * @param Clock $clock The time source.
	 *
	 * @return void
	 */
	public function waitForRetry(Clock $clock = new SystemClock()) : void {
		$delay = Time::toFloat($this->retryAt) - $clock->now();

		if ($delay > 0) {
			$clock->sleep($delay);
		}
	}
}
