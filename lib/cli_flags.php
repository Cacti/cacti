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

/**
 * Read legacy scripts' boolean flags in argument order. Keep -v for version
 * and ignore an attached =value, as the original flag-only scripts did.
 *
 * @param string[] $arguments Arguments after the script name
 * @param string[] $allowed   Additional accepted flag spellings
 *
 * @return array<string, true> Flags present, with -d normalized to --debug
 */
function cacti_cli_flags(array $arguments, array $allowed, callable $help, callable $version) : array {
	$flags = [];

	foreach ($arguments as $argument) {
		$flag = explode('=', $argument, 2)[0];

		switch ($flag) {
			case '-d':
			case '--debug':
				$flags['--debug'] = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				$version();

				exit(0);
			case '--help':
			case '-H':
			case '-h':
				$help();

				exit(0);
			default:
				if (!in_array($flag, $allowed, true)) {
					print 'ERROR: Invalid Parameter ' . $argument . PHP_EOL . PHP_EOL;
					$help();

					exit(1);
				}

				$flags[$flag] = true;
		}
	}

	return $flags;
}

/**
 * Daemons use native getopt ordering, repeated flags and option termination.
 * Unlike cacti_cli_flags(), unknown options are ignored and -d is not an alias.
 *
 * @return array<string, string|false|list<mixed>>
 */
function cacti_daemon_options(callable $help, callable $version) : array {
	$options = getopt('VvHh', ['foreground', 'debug', 'version', 'help']) ?: [];

	foreach (array_keys($options) as $flag) {
		switch ($flag) {
			case 'version':
			case 'V':
			case 'v':
				$version();

				exit(0);
			case 'help':
			case 'H':
			case 'h':
				$help();

				exit(0);
		}
	}

	return $options;
}
