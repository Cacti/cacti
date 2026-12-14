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

namespace Cacti\Tests\Helpers\Clock;

use Cacti\Clock\Clock;
use Cacti\Clock\ClockInterface;
use Cacti\Clock\MockClock;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use function Cacti\Clock\now;

/**
 * Lets a test freeze the global clock and puts the real one back afterwards.
 *
 * Use it in a PHPUnit class with `use ClockSensitiveTrait;`, or in a Pest file
 * with `uses(ClockSensitiveTrait::class);`, then call mockTime(). PHPUnit runs
 * the #[Before] and #[After] methods around every test, so a mocked clock
 * never leaks into the next one, even when the test fails.
 */
trait ClockSensitiveTrait {
	private static ?ClockInterface $clockBeforeTest = null;

	/**
	 * Replace the global clock for the rest of this test.
	 *
	 * @param bool|DateTimeImmutable|string $when true to freeze the current time; a date or a date string to
	 *                                            start from, read relative to the current time; false to put
	 *                                            back the clock the test started with.
	 *
	 * @return ClockInterface The global clock now in use, a MockClock unless $when is false.
	 */
	public static function mockTime(bool|DateTimeImmutable|string $when = true) : ClockInterface {
		Clock::set(match (true) {
			$when === false                    => self::$clockBeforeTest ?? Clock::get(),
			$when === true                     => new MockClock(),
			$when instanceof DateTimeImmutable => new MockClock($when),
			default                            => new MockClock(now($when)),
		});

		return Clock::get();
	}

	/**
	 * Remember the global clock before each test.
	 *
	 * @return void
	 */
	#[Before]
	protected function saveClockBeforeTest() : void {
		self::$clockBeforeTest = Clock::get();
	}

	/**
	 * Put back the global clock the test started with.
	 *
	 * @return void
	 */
	#[After]
	protected function restoreClockAfterTest() : void {
		if (self::$clockBeforeTest !== null) {
			Clock::set(self::$clockBeforeTest);
			self::$clockBeforeTest = null;
		}
	}
}
