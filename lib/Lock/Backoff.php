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

use Cacti\Lock\Exception\LockMisuse;

/**
 * Pauses between attempts when waiting on a backend that cannot wait by
 * itself: the first pause, multiplied by $factor each round, never longer
 * than $capMs.
 */
final readonly class Backoff {
	public function __construct(
		public int $firstMs = 50,
		public float $factor = 2.0,
		public int $capMs = 1000,
	) {
		if ($firstMs < 1) {
			throw new LockMisuse('The first pause must be at least 1 ms.');
		}

		if ($factor < 1.0) {
			throw new LockMisuse('Pauses must not shrink.');
		}

		if ($capMs < $firstMs) {
			throw new LockMisuse('The longest pause must not be shorter than the first.');
		}
	}

	/**
	 * The pause in milliseconds after failed attempt number $round (from 0).
	 */
	public function pauseMs(int $round) : int {
		return (int) min($this->capMs, $this->firstMs * $this->factor ** $round);
	}
}
