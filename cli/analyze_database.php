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

require(__DIR__ . '/../include/cli_check.php');

// process calling arguments
require_once(CACTI_PATH_LIBRARY . '/cli_flags.php');

global $debug, $database_default;

$start = time();
$flags = cacti_cli_flags(array_slice($_SERVER['argv'], 1), ['--local'], display_help(...), display_version(...));
$debug = isset($flags['--debug']);
$local = isset($flags['--local']);
$form  = '';

print 'NOTE: Analyzing All Cacti Database Tables' . PHP_EOL;

if (!$local) {
	if (POLLER_ID > 1) {
		db_switch_remote_to_main();

		print 'NOTE: Repairing Tables for Main Database' . PHP_EOL;
	} else {
		print 'NOTE: Repairing Tables for Local Database' . PHP_EOL;
	}
} else {
	print 'NOTE: Repairing Tables for Local Database' . PHP_EOL;
}

$tables = db_fetch_assoc('SHOW TABLES FROM `' . $database_default . '`');

if (cacti_sizeof($tables)) {
	foreach ($tables as $table) {
		$name = $table['Tables_in_' . $database_default];

		// a table name cannot be bound, so only plain names are analyzed
		if (!db_is_safe_identifier($name)) {
			print 'WARNING: Skipping a table whose name is not a plain identifier' . PHP_EOL;

			continue;
		}

		if (db_binlog_enabled()) {
			print "NOTE: Analyzing Table -> '" . $name . "' without writing to the binlog";
			$status = db_execute('ANALYZE TABLE NO_WRITE_TO_BINLOG `' . $name . '`' . $form);
		} else {
			print "NOTE: Analyzing Table -> '" . $name . "'";
			$status = db_execute('ANALYZE TABLE `' . $name . '`' . $form);
		}

		print ($status == 0 ? ' Failed' : ' Successful') . PHP_EOL;
	}

	cacti_log('ANALYSIS STATS: Analyzing Cacti Tables Complete.  Total time ' . (time() - $start) . ' seconds.',
		false,
		'SYSTEM');
}

/**
 * display_version - displays version information
 */
function display_version() : void {
	$version = get_cacti_cli_version();
	print "Cacti Analyze Database Utility, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * display_help - displays the usage of the function
 */
function display_help() : void {
	display_version();

	print PHP_EOL;
	print 'usage: analyze_database.php [-d|--debug]' . PHP_EOL . PHP_EOL;
	print 'A utility to recalculate the cardinality of indexes within the Cacti database.' . PHP_EOL;
	print "It's important to periodically run this utility especially on larger systems." . PHP_EOL . PHP_EOL;
	print 'Optional:' . PHP_EOL;
	print '     --local   - Perform the action on the Remote Data Collector if run from there' . PHP_EOL;
	print '-d | --debug   - Display verbose output during execution' . PHP_EOL . PHP_EOL;
}
