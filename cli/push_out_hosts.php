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
use Cacti\Console\Command\PushOutHostsCommand;

require(__DIR__ . '/../include/cli_check.php');

// Keep legacy pass-through operands intact, including separate option values.
$args = array_values(array_map('strval', array_slice($_SERVER['argv'], 1)));

if (!array_intersect($args, ['-V', '-v', '--version', '-H', '-h', '--help'])) {
	require_once CACTI_PATH_LIBRARY . '/utility.php';
	$warning = 'WARNING: Deprecated script push_out_hosts.php. Please use rebuild_poller_cache.php.';
	cacti_log($warning, false, 'PUSHOUT');
	print $warning . PHP_EOL;

	exit(PushOutHostsCommand::rebuildCache($args, read_config_option('path_php_binary')));
}

$application = new Application('Cacti', (string) get_cacti_cli_version());
$application->add(new PushOutHostsCommand(dirname(__DIR__)));

$args = array_map(static fn (string $arg): string => $arg === '-H' ? '-h' : $arg, $args);

exit($application->run(['push_out_hosts.php', 'poller:push-hosts', ...$args]));
