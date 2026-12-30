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

namespace Cacti\Lock\Backend;

use PDO;

/**
 * Runs database work with PDO raising exceptions, then gives the connection
 * back in whatever error mode the caller had set. Cacti's own connections
 * are usually silent, but a lock backend must notice every failure.
 *
 * @internal
 */
final class StrictErrors {
	/**
	 * @template T
	 *
	 * @param \Closure(): T $work
	 *
	 * @return T
	 */
	public static function during(PDO $pdo, \Closure $work) : mixed {
		$callerMode = $pdo->getAttribute(PDO::ATTR_ERRMODE);
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		try {
			return $work();
		} finally {
			$pdo->setAttribute(PDO::ATTR_ERRMODE, $callerMode);
		}
	}
}
