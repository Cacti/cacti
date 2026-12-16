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

/**
 * Several taken locks that are kept and given back together, such as the
 * file and database locks of one Cacti run.
 */
final class HeldLocks implements \Countable {
	/** @var array<LockHandle> */
	private readonly array $handles;

	public function __construct(LockHandle ...$handles) {
		$this->handles = $handles;
	}

	#[\Override]
	public function count() : int {
		return count($this->handles);
	}

	/**
	 * Whether every lock in the set is still held (false for an empty set).
	 */
	public function isHeld() : bool {
		foreach ($this->handles as $handle) {
			if (!$handle->isHeld()) {
				return false;
			}
		}

		return $this->handles !== [];
	}

	/**
	 * Gives every lock back.
	 *
	 * @return bool True when at least one of them was still held.
	 */
	public function release() : bool {
		$any = false;

		foreach ($this->handles as $handle) {
			$any = $handle->release() || $any;
		}

		return $any;
	}
}
