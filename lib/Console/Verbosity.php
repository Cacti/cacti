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

namespace Cacti\Console;

/**
 * How much a command writes, on the scale of Cacti's log verbosity.
 *
 * The values are those of POLLER_VERBOSITY_NONE to POLLER_VERBOSITY_DEBUG in
 * include/global_constants.php, so a level read from the log_verbosity
 * setting converts with Verbosity::from(). The constants are not referenced
 * here because bin/cacti runs before include/global_constants.php is loaded.
 */
enum Verbosity: int {
	/** -q: errors and the result only. */
	case None = 1;

	/** The default: the lines a script has always printed. */
	case Low = 2;

	/** -v or --verbose: details of what is being done. */
	case Medium = 3;

	/** -vv: progress of each major step. */
	case High = 4;

	/** -vvv: everything, including where an error was raised. */
	case Debug = 5;

	/**
	 * The level asked for by a number of -v flags.
	 */
	public static function fromCount(int $count): self {
		return self::from(min(self::Low->value + max($count, 0), self::Debug->value));
	}

	/**
	 * Whether a message meant for $level is written at this verbosity.
	 */
	public function shows(self $level): bool {
		return $this->value >= $level->value;
	}
}
