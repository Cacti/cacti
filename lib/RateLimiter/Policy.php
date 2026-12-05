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
 * How a limiter decides whether a hit fits.
 *
 * The values are the names used in configuration arrays and settings.
 */
enum Policy: string {
	/** At most "limit" hits in each interval, counted from the first hit. */
	case FixedWindow = 'fixed_window';

	/** Like a fixed window, but hits of the previous interval fade out linearly. */
	case SlidingWindow = 'sliding_window';

	/** A bucket of "limit" tokens that refills by a fixed amount every interval. */
	case TokenBucket = 'token_bucket';

	/** Every hit is accepted. */
	case NoLimit = 'no_limit';

	/**
	 * Whether the policy counts hits per window.
	 *
	 * @return bool
	 */
	public function usesWindows() : bool {
		return match ($this) {
			self::FixedWindow, self::SlidingWindow => true,
			self::TokenBucket, self::NoLimit       => false,
		};
	}
}
