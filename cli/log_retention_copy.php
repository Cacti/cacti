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

/*
 * Copies back the user_log and rrdcheck rows that the 1.3.0 upgrade set aside,
 * as a registered background process. The upgrade and poller_maintenance.php
 * start it through log_retention_launch_copy(); all of its work is done by
 * log_retention_copy_pending() in lib/log_retention.php.
 */

/** @codeCoverageIgnoreStart */
require(__DIR__ . '/../include/cli_check.php');
require_once(CACTI_PATH_LIBRARY . '/log_retention.php');

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

foreach ($parms as $parameter) {
	switch ($parameter) {
		case '--version':
		case '-V':
		case '-v':
			display_version();

			exit(0);
		case '--help':
		case '-H':
		case '-h':
			display_help();

			exit(0);

		default:
			print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;
			display_help();

			exit(1);
	}
}

ini_set('max_execution_time', '0');

exit(log_retention_copy_pending() ? 0 : 1);

/**
 * display_version - displays version information
 *
 * @return void
 */
function display_version() : void {
	$version = get_cacti_cli_version();
	print "Cacti Log Retention Copy Utility, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * display_help - displays the usage of the function
 *
 * @return void
 */
function display_help() : void {
	display_version();

	print PHP_EOL . 'usage: log_retention_copy.php' . PHP_EOL . PHP_EOL;
	print 'Copies the user_log and rrdcheck rows inside their retention windows back' . PHP_EOL;
	print 'from the tables the 1.3.0 upgrade set aside, then drops those tables.' . PHP_EOL;
	print 'The upgrade and poller maintenance start it in the background; it exits' . PHP_EOL;
	print 'at once when another copy is running.' . PHP_EOL . PHP_EOL;
}
// @codeCoverageIgnoreEnd
