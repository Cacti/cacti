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
use Cacti\Console\Command\PollerDataSourcesReapplyNamesCommand;

require(__DIR__ . '/../include/cli_check.php');

$args = array_values(array_map(
	static fn (mixed $arg): string => match (true) {
		$arg === '-H'                          => '-h',
		str_starts_with((string) $arg, '-id=') => '--id=' . substr((string) $arg, 4),
		default                                => (string) $arg,
	},
	array_slice($_SERVER['argv'], 1)
));

exit(CommandRunner::launch(new PollerDataSourcesReapplyNamesCommand(dirname(__DIR__)), ['poller_data_sources_reapply_names.php', ...$args]));
