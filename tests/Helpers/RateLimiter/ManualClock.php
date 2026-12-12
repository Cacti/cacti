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

namespace Cacti\Tests\Helpers\RateLimiter;

use Cacti\RateLimiter\Clock;

/**
 * A clock the test moves by hand. sleep() advances it instead of blocking,
 * and records each requested pause so tests can assert on it.
 */
final class ManualClock implements Clock {
	/** @var list<float> */
	public array $sleeps = [];

	public function __construct(public float $time = 1_000_000.0) {
	}

	#[\Override]
	public function now() : float {
		return $this->time;
	}

	#[\Override]
	public function sleep(float $seconds) : void {
		$this->sleeps[] = $seconds;
		$this->time += max(0.0, $seconds);
	}

	public function advance(float $seconds) : void {
		$this->time += $seconds;
	}
}
