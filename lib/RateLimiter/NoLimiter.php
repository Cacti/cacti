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

/**
 * The no_limit policy: every attempt is allowed and nothing is stored. Its
 * decisions carry no counts.
 */
final class NoLimiter implements Limiter {
	public function __construct(private readonly Clock $clock = new SystemClock()) {
	}

	#[\Override]
	public function attempt(int $tokens = 1) : Decision {
		return Decision::unlimited(Time::toDateTime($this->clock->now()));
	}

	#[\Override]
	public function book(int $tokens = 1, ?float $maxWait = null) : Booking {
		$decision = $this->attempt($tokens);

		return new Booking(Time::toFloat($decision->retryAt()), $decision, $this->clock);
	}

	#[\Override]
	public function refund(int $tokens = 1) : void {
	}

	#[\Override]
	public function clear() : void {
	}
}
