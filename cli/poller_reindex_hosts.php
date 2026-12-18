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
use Cacti\Console\Command\PollerReindexHostsCommand;
use Cacti\Console\Signal\PcntlSignalTrap;

require(__DIR__ . '/../include/cli_check.php');

$application = new Application('Cacti', (string) get_cacti_cli_version(), PcntlSignalTrap::whenAvailable());
$application->add(new PollerReindexHostsCommand(dirname(__DIR__)));

$args = array_values(array_map(
	static function (mixed $arg): string {
		$value = (string) $arg;

		if ($value === '-H') {
			return '-h';
		}

		if (str_starts_with($value, '-id=')) {
			return '--id=' . substr($value, 4);
		}

		if (str_starts_with($value, '-qid=')) {
			return '--qid=' . substr($value, 5);
		}

		if (str_starts_with($value, '-host-descr=')) {
			return '--host-descr=' . substr($value, 12);
		}

		return $value;
	},
	array_slice($_SERVER['argv'], 1)
));

exit($application->run(['poller_reindex_hosts.php', 'poller:reindex', ...$args]));
