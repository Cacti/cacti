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

use Cacti\Console\Application;
use Cacti\Console\Command\AnalyzeDatabaseCommand;
use Cacti\Console\Text;

require(__DIR__ . '/../include/cli_check.php');

$application = new Application('Cacti', (string) get_cacti_cli_version());
$command     = new AnalyzeDatabaseCommand(dirname(__DIR__));
$application->add($command);
$spec = $command->spec();
$args = ['analyze_database.php', $spec->name];

// This flag-only entry point ignores attached values and stops at the first
// help, version or error. Keep the accepted option names in the native spec.
foreach (array_slice($_SERVER['argv'], 1) as $argument) {
	$flag = explode('=', $argument, 2)[0];

	if (in_array($flag, ['-H', '-h', '--help'], true)) {
		$args[] = '--help';

		break;
	}

	$option = $spec->option($flag);

	if ($option === null) {
		print 'ERROR: Invalid Parameter ' . Text::clean($argument) . PHP_EOL . PHP_EOL;
		$application->run(['analyze_database.php', $spec->name, '--help']);
		exit(1);
	}

	$args[] = $flag;

	if ($option->name() === 'version') {
		break;
	}
}

exit($application->run($args));
