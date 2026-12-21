#!/usr/bin/env php
<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Cacti\Console\CommandRunner;
use Cacti\Console\Command\InstallCactiCommand;

require_once __DIR__ . '/../install/preflight.php';
require(__DIR__ . '/../include/cli_check.php');

$args = array_values(array_map(
	static function (string $arg): string {
		// The legacy debug flag also accepts an attached logging category and level.
		if (str_starts_with($arg, '--debug=') || str_starts_with($arg, '-d=')) {
			return '--debug-level=' . explode('=', $arg, 2)[1];
		}

		// These two short options are longer than one letter.
		foreach (['-am' => '--automationmode', '-ar' => '--automationrange'] as $short => $long) {
			if ($arg === $short || str_starts_with($arg, $short . '=')) {
				return $long . substr($arg, 3);
			}
		}

		return $arg === '-H' ? '-h' : $arg;
	},
	array_slice($_SERVER['argv'], 1)
));

exit(CommandRunner::launch(new InstallCactiCommand(dirname(__DIR__)), ['install_cacti.php', ...$args]));
