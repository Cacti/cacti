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
			$timezone = (new DateTimeImmutable($datetime, $timezone ?? $now->getTimezone()))->getTimezone();
			$now      = $now->setTimezone($timezone)->modify($datetime);
		} elseif ($timezone !== null) {
			$now = $now->setTimezone($timezone);
		}

		parent::__construct($now->format('Y-m-d H:i:s.u'), $now->getTimezone());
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
	 * The same as DateTimeImmutable::createFromTimestamp(), which PHP adds in 8.4.
	 *
	 * @param float|int $timestamp Unix time in seconds, with microseconds when a float.
	 *
	 * @return static The instant, in UTC.
	 */
	public static function createFromTimestamp(int|float $timestamp) : static {
		return static::createFromInterface(Time::fromMicroseconds((int) round($timestamp * 1_000_000), new DateTimeZone('+00:00')));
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
