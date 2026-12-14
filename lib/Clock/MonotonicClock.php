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
 * A clock for measuring durations, driven by hrtime().
 *
 * It reads the wall clock once, when it is created, and from then on advances
 * only with the host's monotonic timer, so setting the system time does not
 * move it. Two readings from the same instance never go backwards. Over hours
 * it can drift from the wall clock, so use SystemClock to show the time.
 */
final class MonotonicClock implements ClockInterface {
	/** The wall-clock time, in microseconds, at which the monotonic timer read zero. */
	private readonly int $offset;

	private DateTimeZone $timezone;

	/**
	 * @param DateTimeZone|string|null $timezone The zone to report in; null for PHP's default zone.
	 *
	 * @throws \InvalidArgumentException When the name is not a known time zone.
	 */
	public function __construct(DateTimeZone|string|null $timezone = null) {
		$this->offset   = Time::toMicroseconds(new DateTimeImmutable('now')) - self::ticks();
		$this->timezone = Time::zone($timezone);
	}

	#[\Override]
	public function now() : DateTimeImmutable {
		return Time::fromMicroseconds(self::ticks() + $this->offset, $this->timezone);
	}

	#[\Override]
	public function sleep(float|int $seconds) : void {
		(new SystemClock())->sleep($seconds);
	}

	#[\Override]
	public function withTimeZone(DateTimeZone|string $timezone) : static {
		$clock           = clone $this;
		$clock->timezone = Time::zone($timezone);

		return $clock;
	}

	/**
	 * @return int The monotonic timer, in microseconds from an arbitrary start.
	 */
	private static function ticks() : int {
		[$seconds, $nanoseconds] = hrtime();

		// Both readings are scaled alike, so a change to the divisor only rescales elapsed time.
		return $seconds * 1_000_000 + intdiv($nanoseconds, 1_000); // @pest-mutate-ignore: DecrementInteger,IncrementInteger
	}
}
