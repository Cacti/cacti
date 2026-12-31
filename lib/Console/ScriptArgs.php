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

use Cacti\Console\Output\ColourMode;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Output\Stream;

/**
 * Output flags for the scripts that read their own arguments.
 *
 * The scripts under cli/ and poller.php match each argument literally in a
 * switch, and many already use -v and -V for the version. They add -q or
 * --quiet for errors and results only, and --verbose, -vv or -vvv for more;
 * a lone -v stays the version.
 */
final class ScriptArgs {
	/**
	 * How many steps of verbosity an argument asks for: 1 for --verbose, the
	 * number of v's for -vv, -vvv and so on, and 0 for anything else.
	 */
	public static function verbosity(string $argument): int {
		if ($argument === '--verbose') {
			return 1;
		}

		return preg_match('/^-(v{2,})$/D', $argument, $match) === 1 ? strlen($match[1]) : 0;
	}

	/**
	 * A console for a script, writing through PHP's output layer so that its
	 * lines stay in order with the script's own print statements.
	 *
	 * @param bool   $quiet   whether -q or --quiet was given
	 * @param int    $verbose the sum of verbosity() over the arguments
	 * @param string $newline the script's line end
	 */
	public static function console(bool $quiet, int $verbose, string $newline = "\n"): CommandConsole {
		$out   = new Stream(fopen('php://output', 'w') ?: throw new \RuntimeException('Cannot open php://output.'));
		$level = $quiet ? Verbosity::None : Verbosity::fromCount($verbose);

		return new CommandConsole($out, new Stream(STDERR), null, $level, ColourMode::Never, $newline);
	}
}
