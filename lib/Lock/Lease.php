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

namespace Cacti\Lock;

use Psr\Clock\ClockInterface;

/**
 * When a held lock stops counting as held: a moment in time, or never.
 */
final readonly class Lease {
	private function __construct(public ?float $expiresAt) {
	}

	public static function forever() : self {
		return new self(null);
	}

	public static function until(float $moment) : self {
		return new self($moment);
	}

	public static function after(float $seconds, ClockInterface $clock) : self {
		return new self(self::timeOf($clock) + $seconds);
	}

	/**
	 * Seconds until the lease ends, or null when it never does.
	 */
	public function secondsLeft(ClockInterface $clock) : ?float {
		return $this->expiresAt === null ? null : $this->expiresAt - self::timeOf($clock);
	}

	public function hasLapsed(ClockInterface $clock) : bool {
		return $this->expiresAt !== null && self::timeOf($clock) >= $this->expiresAt;
	}

	/**
	 * The clock's time as a Unix timestamp with microseconds.
	 */
	private static function timeOf(ClockInterface $clock) : float {
		return (float) $clock->now()->format('U.u');
	}
}
