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

/*
 * Runs the unchanged loop of poller.php that splits the Devices of a Data
 * Collector across its processes, and prints the ranges it launched.
 *
 *   php PollerHostRangeProbe.php '{"poller_id":1,"hosts":82,"processes":1}'
 */

namespace CactiPollerHostRangeProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['launched'] = array();

function exec_background($command, $args, $parms = '') {
	preg_match('/--first=(\d+) --last=(\d+)/', $args, $match);

	$GLOBALS['launched'][] = array((int) $match[1], (int) $match[2]);
}

function usleep($microseconds) {
}

/* the main Data Collector also polls the Data Sources without a Device, as Device 0 */
$polling_hosts = $scenario['poller_id'] == 1 ? array(array('id' => '0')) : array();

for ($id = 1; $id <= $scenario['hosts']; $id++) {
	$polling_hosts[] = array('id' => (string) $id);
}

$locals = array(
	'poller_id'            => $scenario['poller_id'],
	'polling_hosts'        => $polling_hosts,
	'total_polling_hosts'  => count($polling_hosts),
	'concurrent_processes' => $scenario['processes'],
);

$vars = \cacti_fixture_source_block($root . '/poller.php', __NAMESPACE__, '/^\t\t(\$hosts_per_process = ceil\([^\n]*\n)/m', $locals);

$vars = \cacti_fixture_source_block($root . '/poller.php', __NAMESPACE__, '/^(\t\t\tforeach \(\$polling_hosts as \$item\) \{\n.*?\n\t\t\t\/\/ launch the last process\n\t\t\tif \(\$host_count > 1\) \{\n.*?\n\t\t\t\}\n)/ms', $locals + array(
	'hosts_per_process' => $vars['hosts_per_process'],
	'process_leveling'  => 'off',
	'host_count'        => 1,
	'change_proc'       => false,
	'first_host'        => 0,
	'last_host'         => 0,
	'started_processes' => 0,
	'command_string'    => 'spine',
	'extra_args'        => '',
	'extra_parms'       => '',
	'mibs'              => false,
));

print json_encode(array('launched' => $GLOBALS['launched'], 'started_processes' => $vars['started_processes']), JSON_THROW_ON_ERROR);
