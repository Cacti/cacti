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
 * What a lock backend can do beyond plain exclusive locks.
 */
final readonly class Capabilities {
	/**
	 * @param bool $shared   Several holders may share a lock (Mode::Shared).
	 * @param bool $blocking The backend can wait for a busy lock by itself.
	 * @param bool $expiring Locks carry a lifetime and lapse when it ends.
	 */
	public function __construct(
		public bool $shared = false,
		public bool $blocking = false,
		public bool $expiring = false,
	) {
	}
}
