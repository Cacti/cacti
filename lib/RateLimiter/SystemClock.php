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
 * The wall clock of this host.
 */
final class SystemClock implements Clock {
	#[\Override]
	public function now() : float {
		return microtime(true);
	}

	#[\Override]
	public function sleep(float $seconds) : void {
		// usleep(0) and a one-microsecond difference are not observable.
		if ($seconds > 0) { // @pest-mutate-ignore: GreaterToGreaterOrEqual
			usleep((int) ceil($seconds * 1_000_000)); // @pest-mutate-ignore: CeilToFloor,CeilToRound,DecrementInteger,IncrementInteger
		}
	}
}
