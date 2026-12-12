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

namespace Cacti\RateLimiter\Exception;

/**
 * The limiter decides only about the present moment.
 */
final class BookingNotSupportedException extends \LogicException implements LimiterException {
	/**
	 * @param string $limiter The class that was asked to book.
	 */
	public function __construct(string $limiter) {
		parent::__construct(sprintf('%s only answers attempts made now; it cannot book tokens for later.', $limiter));
	}
}
