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

use Cacti\RateLimiter\Exception\InvalidConfigurationException;
use DateInterval;

/**
 * Reads the length of a limiter window or refill period as whole seconds.
 *
 * Accepted forms are an integer, a phrase such as "15 minutes" (units:
 * second, minute, hour, day, week, singular or plural), an ISO 8601 duration
 * such as "PT1H", or a DateInterval. Months and years are refused because
 * their length depends on the date they start from, and anything longer
 * than MAX_SECONDS is refused so that no arithmetic on it can overflow.
 */
final class Interval {
	/** Ten years of 365 days. */
	public const int MAX_SECONDS = 315_360_000;

	private const array UNITS = [
		'second' => 1,
		'minute' => 60,
		'hour'   => 3600,
		'day'    => 86400,
		'week'   => 604800,
	];

	/**
	 * @param int|string|DateInterval $interval The length to read.
	 *
	 * @throws InvalidConfigurationException When the length is unusable.
	 *
	 * @return int The length in seconds, from 1 to MAX_SECONDS.
	 */
	public static function toSeconds(int|string|DateInterval $interval) : int {
		$seconds = match (true) {
			is_int($interval)                 => self::bounded($interval, (string) $interval),
			$interval instanceof DateInterval => self::fromDateInterval($interval, 'the given interval'),
			default                           => self::fromString($interval),
		};

		return $seconds;
	}

	private static function fromString(string $interval) : int {
		$text = strtolower(trim($interval));

		if (preg_match('/^(?<count>\d+)\s*(?<unit>second|minute|hour|day|week)s?$/D', $text, $match) === 1) {
			$unit  = self::UNITS[$match['unit']];
			$count = filter_var($match['count'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(self::MAX_SECONDS, $unit)]]);

			if ($count === false) {
				throw self::outOfRange('"' . $interval . '"');
			}

			return $count * $unit;
		}

		try {
			$parsed = new DateInterval(strtoupper($text));
		} catch (\Exception) {
			throw new InvalidConfigurationException(sprintf('Cannot read "%s" as a length of time.', $interval));
		}

		return self::fromDateInterval($parsed, '"' . $interval . '"');
	}

	private static function fromDateInterval(DateInterval $interval, string $shown) : int {
		if ($interval->y !== 0 || $interval->m !== 0) {
			throw new InvalidConfigurationException('Months and years vary in length; give the time in days or weeks.');
		}

		// Floating point so that huge components cannot overflow an integer.
		$seconds = $interval->d * 86400.0 + $interval->h * 3600.0 + $interval->i * 60.0 + $interval->s;

		if ($interval->invert === 1 || $seconds < 1 || $seconds > self::MAX_SECONDS) {
			throw self::outOfRange($shown);
		}

		return (int) $seconds;
	}

	private static function bounded(int $seconds, string $shown) : int {
		if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
			throw self::outOfRange($shown);
		}

		return $seconds;
	}

	private static function outOfRange(string $shown) : InvalidConfigurationException {
		return new InvalidConfigurationException(sprintf('A limiter window must last between 1 and %d seconds, not %s.', self::MAX_SECONDS, $shown));
	}
}
