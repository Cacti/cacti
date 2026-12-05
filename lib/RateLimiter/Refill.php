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
use DateInterval;

/**
 * How a token bucket fills up: a fixed number of tokens each time a whole
 * period has passed.
 */
final readonly class Refill {
	/**
	 * @param int $everySeconds Length of one period.
	 * @param int $tokens       Tokens added at the end of each period.
	 *
	 * @throws InvalidConfigurationException When either value is unusable.
	 */
	public function __construct(public int $everySeconds, public int $tokens = 1) {
		Interval::toSeconds($everySeconds);

		if ($tokens < 1) {
			throw new InvalidConfigurationException(sprintf('Each refill must add at least one token, not %d.', $tokens));
		}
	}

	public static function every(int|string|DateInterval $period, int $tokens = 1) : self {
		return new self(Interval::toSeconds($period), $tokens);
	}

	/**
	 * @param float $elapsed Seconds since the last refill.
	 *
	 * @return int Completed periods in that time.
	 */
	public function cyclesIn(float $elapsed) : int {
		return $elapsed < $this->everySeconds ? 0 : (int) ($elapsed / $this->everySeconds);
	}

	/**
	 * @param float $elapsed Seconds since the last refill.
	 *
	 * @return int Tokens those periods add, before any capacity cap.
	 */
	public function tokensIn(float $elapsed) : int {
		return $this->cyclesIn($elapsed) * $this->tokens;
	}

	/**
	 * @param int $missing Tokens still needed.
	 *
	 * @return int Seconds of whole periods it takes to add them.
	 */
	public function secondsUntil(int $missing) : int {
		$missing = max(0, $missing);
		$periods = intdiv($missing, $this->tokens);

		if ($missing % $this->tokens !== 0) {
			$periods++;
		}

		return $periods * $this->everySeconds;
	}
}
