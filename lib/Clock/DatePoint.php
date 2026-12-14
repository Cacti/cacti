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

use DateMalformedStringException;
use DateRangeError;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A DateTimeImmutable that takes "now" from the global clock.
 *
 * new DatePoint() is the current time of Clock::get(), and a relative string
 * such as "+1 day" is read from that time, so a test that sets a MockClock
 * controls it. createFromFormat() throws instead of returning false, and the
 * microsecond helpers PHP adds in 8.4 are available on 8.3 as well.
 */
final class DatePoint extends DateTimeImmutable {
	/**
	 * @param string                 $datetime  "now", or a date string read relative to the current time.
	 * @param DateTimeZone|null      $timezone  The zone to read $datetime in and to report in; null for the clock's zone,
	 *                                          unless $datetime names its own.
	 * @param DateTimeImmutable|null $reference The time to read $datetime from; null for the global clock.
	 *
	 * @throws DateMalformedStringException When PHP cannot read $datetime.
	 */
	public function __construct(string $datetime = 'now', ?DateTimeZone $timezone = null, ?DateTimeImmutable $reference = null) {
		$now = $reference ?? Clock::get()->now();

		if ($datetime !== 'now') {
			// Parse once on its own to learn the zone the string names, if any.
			$native   = new DateTimeImmutable($datetime, $timezone ?? $now->getTimezone());
			$timezone = $native->getTimezone();
			$parsed   = date_parse($datetime);

			if ($parsed['year'] !== false) {
				// A string with a year is a full date (PHP fills in a missing
				// month and day), which does not depend on the current time.
				$now = $native;
			} else {
				$now = $now->setTimezone($timezone);

				if ($parsed['hour'] === false && ($parsed['month'] !== false || $parsed['day'] !== false)) {
					// The constructor starts a date without a time at midnight; modify() would keep the time.
					$datetime = 'midnight ' . $datetime;
				} elseif ($parsed['fraction'] === false && $parsed['hour'] !== false) {
					// A time PHP reads without a fraction, such as "2026" (20:26),
					// has no microseconds in the constructor; modify() keeps them.
					$now = $now->setTimestamp($now->getTimestamp());
				}

				$now = $now->modify($datetime);
			}
		} elseif ($timezone !== null) {
			$now = $now->setTimezone($timezone);
		}

		$this->__unserialize((array) $now);

		// That copy goes through the local time, which names two instants in
		// the hour a daylight-saving change repeats. Which one PHP takes
		// depends on the zone: Paris gets the later one, New York the earlier.
		// A string naming the zone gets the earlier one, so retry with that;
		// if the later one was wanted, keep the instant with the offset as
		// the zone, which no longer follows daylight-saving rules.
		if ($this != $now) {
			parent::__construct($now->format('Y-m-d H:i:s.u e'));

			if ($this != $now) {
				parent::__construct($now->format('Y-m-d H:i:s.uP'));
			}
		}
	}

	/**
	 * @param string            $format   A format DateTimeImmutable::createFromFormat() accepts.
	 * @param string            $datetime The date to read.
	 * @param DateTimeZone|null $timezone The zone to read it in.
	 *
	 * @throws DateMalformedStringException When the date does not match the format, with PHP's parse errors.
	 *
	 * @return static
	 */
	#[\Override]
	public static function createFromFormat(string $format, string $datetime, ?DateTimeZone $timezone = null) : static {
		$date = parent::createFromFormat($format, $datetime, $timezone);

		if ($date === false) {
			$errors = parent::getLastErrors();

			throw new DateMalformedStringException(implode(' ', is_array($errors) ? $errors['errors'] : []));
		}

		return $date;
	}

	/**
	 * Like DateTimeImmutable::createFromTimestamp(), which PHP adds in 8.4,
	 * with the same range check.
	 *
	 * @param float|int $timestamp Unix time in seconds, with microseconds when a float.
	 *
	 * @throws DateRangeError When a float timestamp is not finite or its seconds do not fit in an integer.
	 *
	 * @return static The instant, in UTC.
	 */
	public static function createFromTimestamp(int|float $timestamp) : static {
		if (is_int($timestamp)) {
			return static::createFromInterface(new DateTimeImmutable('@' . $timestamp));
		}

		// The remainder is added back below, so any whole-second split gives the same instant.
		$seconds = floor($timestamp); // @pest-mutate-ignore: FloorToRound,FloorToCiel

		// (float) PHP_INT_MAX rounds up to 2^63, which no integer holds.
		if (!is_finite($seconds) || $seconds < PHP_INT_MIN || $seconds >= PHP_INT_MAX) {
			throw new DateRangeError(sprintf('DatePoint::createFromTimestamp(): Argument #1 ($timestamp) must be a finite number between %d and %d.999999, %s given', PHP_INT_MIN, PHP_INT_MAX, $timestamp));
		}

		$date = new DateTimeImmutable('@' . (int) $seconds);

		return static::createFromInterface($date->modify(sprintf('%+d usec', round(($timestamp - $seconds) * 1_000_000))));
	}

	/**
	 * The same as DateTimeImmutable::getMicrosecond(), which PHP adds in 8.4.
	 *
	 * @return int The microsecond within the second, 0 to 999999.
	 */
	public function getMicrosecond() : int {
		return (int) $this->format('u');
	}

	/**
	 * The same as DateTimeImmutable::setMicrosecond(), which PHP adds in 8.4.
	 *
	 * @param int $microsecond The microsecond within the second, 0 to 999999.
	 *
	 * @throws DateRangeError When the value is outside that range.
	 *
	 * @return static A copy at that microsecond of the same second.
	 */
	public function setMicrosecond(int $microsecond) : static {
		if ($microsecond < 0 || $microsecond > 999_999) {
			throw new DateRangeError(sprintf('DatePoint::setMicrosecond(): Argument #1 ($microsecond) must be between 0 and 999999, %d given', $microsecond));
		}

		return $this->modify(sprintf('%+d usec', $microsecond - $this->getMicrosecond()));
	}
}
