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

use DateTimeImmutable;

/**
 * Conversions between fractional Unix timestamps and dates in UTC.
 */
final class Time {
	/**
	 * @param float $timestamp Unix time in seconds.
	 *
	 * @return DateTimeImmutable The same instant, in UTC, with microseconds.
	 */
	public static function toDateTime(float $timestamp) : DateTimeImmutable {
		return new DateTimeImmutable('@' . sprintf('%.6F', $timestamp));
	}

	/**
	 * @param DateTimeImmutable $date Any date.
	 *
	 * @return float Its Unix time in seconds, with microseconds.
	 */
	public static function toFloat(DateTimeImmutable $date) : float {
		return (float) $date->format('U.u');
	}
}
