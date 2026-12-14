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

use Cacti\Clock\Clock as GlobalClock;
use Cacti\Clock\ClockInterface;

/**
 * The limiters' view of a Cacti clock, in seconds as a float.
 *
 * Not to be confused with Cacti\Clock\SystemClock, the host's wall clock: this
 * class adapts any Cacti\Clock\ClockInterface to the limiters' Clock.
 *
 * By default it reads the global clock at each call, so Clock::set() and a
 * test that mocks the time reach every limiter built with the default clock.
 */
final class SystemClock implements Clock {
	/**
	 * @param ClockInterface|null $clock The clock to read and pause with; null for the global clock.
	 */
	public function __construct(private readonly ?ClockInterface $clock = null) {
	}

	#[\Override]
	public function now() : float {
		return Time::toFloat(($this->clock ?? GlobalClock::get())->now());
	}

	#[\Override]
	public function sleep(float $seconds) : void {
		if ($seconds > 0) {
			($this->clock ?? GlobalClock::get())->sleep($seconds);
		}
	}
}
