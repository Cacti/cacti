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

/**
 * The current time of the global clock, or a time relative to it.
 *
 * Composer loads this file with the autoloader, so Cacti\Clock\now() is
 * always available; it is namespaced so it cannot collide with a plugin's
 * global now().
 *
 * @param string $modifier "now", or a date string read relative to the current time, such as "+1 hour".
 *
 * @throws \DateMalformedStringException When PHP cannot read the modifier.
 *
 * @return DatePoint
 */
function now(string $modifier = 'now') : DatePoint {
	return new DatePoint($modifier);
}
