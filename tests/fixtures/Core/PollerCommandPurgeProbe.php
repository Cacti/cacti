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
 * Runs the unchanged command loop of poller_commands.php on Data Collector 2
 * with one queued purge of Device 7, while the main server answers the
 * Device assignment with the "device" row given, or false for a failed read.
 * Prints the purges run and the commands removed.
 *
 *   php PollerCommandPurgeProbe.php '{"device":{"poller_id":"2"}}'
 */

namespace PollerCommandPurgeProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require $root . '/include/global_constants.php';

define('MAX_RECACHE_RUNTIME', 1800);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$purged   = array();
$removed  = array();
$reads    = array();

function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$GLOBALS['reads'][] = $db_conn;

	return $GLOBALS['scenario']['device'];
}

function db_execute_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$GLOBALS['removed'][] = $params[2];

	return true;
}

function api_device_purge_from_remote($device_ids, $poller_id = 0) {
	$GLOBALS['purged'][] = array($device_ids, $poller_id);
}

function cacti_log(...$arguments) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

\cacti_fixture_source_block($root . '/poller_commands.php', __NAMESPACE__, '/^(\tif \(cacti_sizeof\(\$poller_commands\)\) \{\n.*?^\t\}\n)/ms', array(
	'poller_commands'  => array(array('action' => POLLER_COMMAND_PURGE, 'command' => '7', 'time' => '2026-01-01 00:00:00', 'last_updated' => '2026-01-01 00:00:00', 'host_id' => '7')),
	'poller_id'        => 2,
	'poller_db_cnn_id' => 'main',
	'verbosity'        => POLLER_VERBOSITY_MEDIUM,
	'last_host_id'     => 0,
	'first_host'       => true,
	'start'            => microtime(true),
));

print json_encode(array('purged' => $purged, 'removed' => $removed, 'reads' => $reads));
