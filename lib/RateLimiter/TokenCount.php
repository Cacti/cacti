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

use Cacti\RateLimiter\Exception\TokenCountException;

/**
 * Checks on the number of tokens a caller asks for.
 */
final class TokenCount {
	/**
	 * @param int $tokens   Tokens asked for.
	 * @param int $capacity The most the limiter ever holds.
	 *
	 * @throws TokenCountException When the request could never be met.
	 */
	public static function check(int $tokens, int $capacity) : void {
		if ($tokens < 0) {
			throw new TokenCountException(sprintf('A limiter cannot take a negative number of tokens (%d).', $tokens));
		}

		if ($tokens > $capacity) {
			throw new TokenCountException(sprintf('Asked for %d tokens, but this limiter never holds more than %d.', $tokens, $capacity));
		}
	}
}
