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

namespace Cacti\Tests\Helpers\Lock;

use Cacti\Clock\ClockInterface;
use Cacti\Clock\MockClock;

/**
 * A clock the test moves by hand, which records the pauses asked of it.
 */
final class ManualClock implements ClockInterface {
	/** @var list<float|int> seconds, in the order they were asked for */
	public array $pauses = [];

	private MockClock $clock;

	public function __construct(float $time = 5000.0) {
		$this->clock = new MockClock(sprintf('@%.6F', $time));
	}

	#[\Override]
	public function now() : \DateTimeImmutable {
		return $this->clock->now();
	}

	#[\Override]
	public function sleep(float|int $seconds) : void {
		$this->pauses[] = $seconds;
		$this->advance($seconds);
	}

	#[\Override]
	public function withTimeZone(\DateTimeZone|string $timezone) : static {
		throw new \LogicException('The lock code does not use time zones.');
	}

	public function advance(float $seconds) : void {
		$this->clock->sleep($seconds);
	}
}
