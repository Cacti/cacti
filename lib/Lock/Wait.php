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
 * Whether LockHandle::take() may wait for a busy lock, and for how long.
 */
final readonly class Wait {
	private function __construct(public bool $blocks, public ?float $maxSeconds) {
	}

	/**
	 * Give up at once when the lock is busy.
	 */
	public static function no() : self {
		return new self(false, null);
	}

	/**
	 * Wait until the lock is free, or at most $maxSeconds when given.
	 */
	public static function yes(?float $maxSeconds = null) : self {
		if ($maxSeconds !== null && $maxSeconds <= 0.0) {
			throw new LockMisuse('A waiting limit must be greater than zero seconds.');
		}

		return new self(true, $maxSeconds);
	}
}
