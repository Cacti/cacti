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
use InvalidArgumentException;

/**
 * A clock that stands still until it is told to move.
 *
 * sleep() and modify() move it at once instead of waiting, so code that
 * pauses or depends on elapsed time can be tested without delay.
 */
final class MockClock implements ClockInterface {
	private DateTimeImmutable $now;

	/**
	 * @param DateTimeImmutable|string $now      The starting time, or a date string read in $timezone (UTC when null).
	 * @param DateTimeZone|string|null $timezone The zone to report in; null keeps the zone of $now.
	 *
	 * @throws InvalidArgumentException      When the zone name is not a known time zone.
	 * @throws \DateMalformedStringException When $now is not a date string PHP can read.
	 */
	public function __construct(DateTimeImmutable|string $now = 'now', DateTimeZone|string|null $timezone = null) {
		$zone = $timezone === null ? null : Time::zone($timezone);

		if (is_string($now)) {
			$now = new DatePoint($now, $zone ?? new DateTimeZone('UTC'));
		}

		$this->now = $zone === null ? $now : $now->setTimezone($zone);
	}

	#[\Override]
	public function now() : DateTimeImmutable {
		return $this->now;
	}

	/**
	 * Move the clock forward without waiting. A duration that is not positive
	 * leaves it where it is.
	 *
	 * @param float|int $seconds How far to move, to the microsecond.
	 *
	 * @return void
	 */
	#[\Override]
	public function sleep(float|int $seconds) : void {
		// Moving by zero is no move, so the boundary needs no test of its own.
		if ($seconds <= 0) { // @pest-mutate-ignore: SmallerOrEqualToSmaller
			return;
		}

		$this->now = Time::fromMicroseconds(Time::toMicroseconds($this->now) + (int) round($seconds * 1_000_000), $this->now->getTimezone());
	}

	/**
	 * Move the clock by a relative or absolute date string, such as "+1 hour"
	 * or "2026-01-01 00:00". The string is read as new DatePoint() reads it,
	 * from the clock's time and zone; a zone or offset in it is kept.
	 *
	 * @param string $modifier A relative or absolute date string.
	 *
	 * @throws InvalidArgumentException When PHP cannot read the modifier.
	 *
	 * @return void
	 */
	public function modify(string $modifier) : void {
		try {
			$this->now = new DatePoint($modifier, null, $this->now);
		} catch (\DateMalformedStringException $error) {
			throw new InvalidArgumentException(sprintf('Invalid modifier: "%s". Could not modify the mock clock.', $modifier), 0, $error);
		}
	}

	#[\Override]
	public function withTimeZone(DateTimeZone|string $timezone) : static {
		$clock      = clone $this;
		$clock->now = $clock->now->setTimezone(Time::zone($timezone));

		return $clock;
	}
}
