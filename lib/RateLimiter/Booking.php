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
 * Tokens set aside for a moment that may still lie ahead.
 */
final readonly class Booking {
	/**
	 * @param float    $startsAt Unix time from which the tokens may be used.
	 * @param Decision $decision How the limiter stood when it took the booking.
	 * @param Clock    $clock    The time source.
	 */
	public function __construct(
		private float $startsAt,
		private Decision $decision,
		private Clock $clock = new SystemClock(),
	) {
	}

	public function startsAt() : float {
		return $this->startsAt;
	}

	/**
	 * @return float Seconds until startsAt(), never negative.
	 */
	public function waitSeconds() : float {
		return max(0.0, $this->startsAt - $this->clock->now());
	}

	public function decision() : Decision {
		return $this->decision;
	}

	/**
	 * Block until startsAt().
	 *
	 * @return void
	 */
	public function waitUntilStart() : void {
		$delay = $this->waitSeconds();

		if ($delay > 0) {
			$this->clock->sleep($delay);
		}
	}
}
