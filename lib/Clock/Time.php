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
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Conversions the clocks share: time zones from names, and instants to and
 * from whole microseconds since the Unix epoch.
 *
 * @internal
 */
final class Time {
	/**
	 * Resolve a time zone, defaulting to the zone PHP is configured with.
	 *
	 * @param DateTimeZone|string|null $timezone A zone, a zone name, or null for date_default_timezone_get().
	 *
	 * @throws InvalidArgumentException When the name is not a known time zone.
	 *
	 * @return DateTimeZone
	 */
	public static function zone(DateTimeZone|string|null $timezone) : DateTimeZone {
		if ($timezone instanceof DateTimeZone) {
			return $timezone;
		}

		try {
			return new DateTimeZone($timezone ?? date_default_timezone_get());
		} catch (\Exception $error) {
			throw new InvalidArgumentException($error->getMessage(), 0, $error);
		}
	}

	/**
	 * @param DateTimeInterface $date Any date.
	 *
	 * @return int Its microseconds since the Unix epoch.
	 */
	public static function toMicroseconds(DateTimeInterface $date) : int {
		// PHP would read the numeric string without the cast; it states the type.
		return $date->getTimestamp() * 1_000_000 + (int) $date->format('u'); // @pest-mutate-ignore: RemoveIntegerCast
	}

	/**
	 * Build a date from microseconds since the Unix epoch.
	 *
	 * The instant is built from whole seconds and then moved by the remainder,
	 * because PHP misreads a negative "@seconds.fraction" string.
	 *
	 * @param int          $microseconds Microseconds since the Unix epoch, negative before 1970.
	 * @param DateTimeZone $timezone     The zone to express the instant in.
	 *
	 * @return DateTimeImmutable
	 */
	public static function fromMicroseconds(int $microseconds, DateTimeZone $timezone) : DateTimeImmutable {
		$remainder = $microseconds % 1_000_000;
		$seconds   = intdiv($microseconds - $remainder, 1_000_000);

		return (new DateTimeImmutable('@' . $seconds))
			->modify(sprintf('%+d usec', $remainder))
			->setTimezone($timezone);
	}
}
