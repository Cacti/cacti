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

use DateTimeZone;
use InvalidArgumentException;
use Psr\Clock\ClockInterface as PsrClockInterface;

/**
 * The process-wide clock, and a clock that reads it.
 *
 * Clock::get() returns the clock Cacti reads the time from: a SystemClock
 * unless Clock::set() has replaced it. DatePoint and now() read it, so a
 * test that sets a MockClock controls every time they report.
 *
 * An instance wraps a PSR-20 clock, or the global clock when given none, and
 * returns its time as a DatePoint, optionally in a fixed zone.
 */
final class Clock implements ClockInterface {
	private static ?ClockInterface $globalClock = null;

	/**
	 * @param PsrClockInterface|null $clock    The clock to read; null reads the global clock at each call.
	 * @param DateTimeZone|null      $timezone The zone to report in; null keeps the zone of the clock read.
	 */
	public function __construct(
		private readonly ?PsrClockInterface $clock = null,
		private ?DateTimeZone $timezone = null,
	) {
	}

	/**
	 * @return ClockInterface The global clock; a SystemClock until set() is called.
	 */
	public static function get() : ClockInterface {
		return self::$globalClock ??= new SystemClock();
	}

	/**
	 * Replace the global clock. A PSR-20 clock without sleep() is wrapped so
	 * that pausing still works.
	 *
	 * @param PsrClockInterface $clock The new global clock.
	 *
	 * @throws InvalidArgumentException When given a Clock that reads the global clock, directly or through other Clocks.
	 *
	 * @return void
	 */
	public static function set(PsrClockInterface $clock) : void {
		// Follow nested Clocks: one at any depth that reads the global clock would read itself.
		for ($link = $clock; $link instanceof self; $link = $link->clock) {
			if ($link->clock === null) {
				throw new InvalidArgumentException('A Clock that reads the global clock cannot become the global clock.');
			}
		}

		self::$globalClock = $clock instanceof ClockInterface ? $clock : new self($clock);
	}

	#[\Override]
	public function now() : DatePoint {
		$now = ($this->clock ?? self::get())->now();

		if (!$now instanceof DatePoint) {
			$now = DatePoint::createFromInterface($now);
		}

		return $this->timezone === null ? $now : $now->setTimezone($this->timezone);
	}

	/**
	 * Pause through the wrapped clock, so a MockClock moves instead of
	 * waiting. A PSR-20 clock cannot pause, so for one this waits in real time.
	 *
	 * @param float|int $seconds How long to pause.
	 *
	 * @return void
	 */
	#[\Override]
	public function sleep(float|int $seconds) : void {
		$clock = $this->clock ?? self::get();

		if ($clock instanceof ClockInterface) {
			$clock->sleep($seconds);
		} else {
			(new SystemClock())->sleep($seconds);
		}
	}

	#[\Override]
	public function withTimeZone(DateTimeZone|string $timezone) : static {
		$clock           = clone $this;
		$clock->timezone = Time::zone($timezone);

		return $clock;
	}
}
