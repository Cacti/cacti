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
 * The source of time for limiters, so tests and callers can control it.
 */
interface Clock {
	/**
	 * The current Unix time in seconds, with a fractional part.
	 *
	 * @return float
	 */
	public function now() : float;

	/**
	 * Pause for the given number of seconds. A duration that is not positive
	 * returns immediately.
	 *
	 * @param float $seconds How long to pause.
	 *
	 * @return void
	 */
	public function sleep(float $seconds) : void;
}
