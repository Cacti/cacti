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

use Psr\Clock\ClockInterface as PsrClockInterface;

/**
 * Gives a class a replaceable clock.
 *
 * The class reads the time through $this->now(). Until setClock() is called
 * that is the global clock, so Clock::set() reaches it as well.
 */
trait ClockAwareTrait {
	private ?PsrClockInterface $clock = null;

	/**
	 * Use the given clock from now on.
	 *
	 * @param PsrClockInterface $clock Any PSR-20 clock.
	 *
	 * @return void
	 */
	public function setClock(PsrClockInterface $clock) : void {
		$this->clock = $clock;
	}

	/**
	 * @return DatePoint The current time of this object's clock.
	 */
	protected function now() : DatePoint {
		$now = ($this->clock ??= new Clock())->now();

		return $now instanceof DatePoint ? $now : DatePoint::createFromInterface($now);
	}
}
