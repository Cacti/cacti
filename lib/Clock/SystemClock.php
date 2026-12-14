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

namespace Cacti\Clock;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The wall clock of this host, in one time zone.
 *
 * Wall time can jump when the host's clock is set or synchronised. Measure
 * durations with MonotonicClock instead.
 */
final class SystemClock implements ClockInterface {
	private DateTimeZone $timezone;

	/**
	 * @param DateTimeZone|string|null $timezone The zone to report in; null for PHP's default zone.
	 *
	 * @throws \InvalidArgumentException When the name is not a known time zone.
	 */
	public function __construct(DateTimeZone|string|null $timezone = null) {
		$this->timezone = Time::zone($timezone);
	}

	#[\Override]
	public function now() : DateTimeImmutable {
		return new DateTimeImmutable('now', $this->timezone);
	}

	#[\Override]
	public function sleep(float|int $seconds) : void {
		// usleep(0) and a one-microsecond difference are not observable.
		if ($seconds > 0) { // @pest-mutate-ignore: GreaterToGreaterOrEqual
			usleep((int) ceil($seconds * 1_000_000)); // @pest-mutate-ignore: CeilToFloor,CeilToRound,DecrementInteger,IncrementInteger
		}
	}

	#[\Override]
	public function withTimeZone(DateTimeZone|string $timezone) : static {
		$clock           = clone $this;
		$clock->timezone = Time::zone($timezone);

		return $clock;
	}
}
