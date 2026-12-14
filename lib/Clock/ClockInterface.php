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
use Psr\Clock\ClockInterface as PsrClockInterface;

/**
 * A PSR-20 clock that can also pause and report the time in another zone.
 *
 * Code that only reads the time should accept Psr\Clock\ClockInterface, so any
 * PSR-20 clock works. Accept this interface when the code also has to wait.
 */
interface ClockInterface extends PsrClockInterface {
	/**
	 * Pause for the given number of seconds. A duration that is not positive
	 * returns at once.
	 *
	 * @param float|int $seconds How long to pause.
	 *
	 * @return void
	 */
	public function sleep(float|int $seconds) : void;

	/**
	 * A copy of this clock that reports the time in another time zone.
	 *
	 * @param DateTimeZone|string $timezone A zone, or a name such as "UTC" or "Europe/Paris".
	 *
	 * @throws \InvalidArgumentException When the name is not a known time zone.
	 *
	 * @return static
	 */
	public function withTimeZone(DateTimeZone|string $timezone) : static;
}
