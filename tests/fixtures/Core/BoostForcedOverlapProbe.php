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
 * Runs the unchanged boost_time_to_run() of poller_boost.php with an archive
 * table present, while another Boost run holds the archive lock or not, or the
 * unchanged process registration of the Boost master when it fails, and prints
 * what the run logged and decided. A schedule case may set forcerun, the live
 * rows, due_failures, and the IS_USED_LOCK() holder (null: free, false: failed).
 *
 *   php BoostForcedOverlapProbe.php '{"case":"schedule","lock_held":true}'
 *   php BoostForcedOverlapProbe.php '{"case":"register","forcerun":true}'
 */

namespace CactiBoostForcedOverlapProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

const POLLER_VERBOSITY_NONE   = 1;
const POLLER_VERBOSITY_LOW    = 2;
const POLLER_VERBOSITY_MEDIUM = 3;

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array('debug' => array(), 'log' => array(), 'locks' => array(), 'released' => array(), 'run_now' => null);

function boost_debug($message) {
	$GLOBALS['probe']['debug'][] = $message;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['probe']['log'][] = array($message, $output, $level);
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function read_config_option($name) {
	return array('boost_rrd_update_enable' => 'on', 'boost_rrd_update_system_enable' => 'on', 'boost_rrd_update_interval' => 60,
		'boost_rrd_update_max_records' => 1000, 'boost_rrd_update_max_runtime' => 1200)[$name] ?? '';
}

function set_config_option($name, $value) {
	$GLOBALS['probe']['config'][$name] = $value;
}

/* the live and archived rows */
function boost_get_total_rows($stop_after = 0) {
	return $GLOBALS['scenario']['rows'] ?? 0;
}

function boost_get_arch_table_names() {
	return $GLOBALS['scenario']['archives'] ?? array('poller_output_boost_arch_1797562609');
}

function boost_failure_table_exists_uncached() {
	return $GLOBALS['scenario']['due_failures'] ?? false;
}

/* a due retry, or the live rows of poller_output_boost */
function db_fetch_cell($sql) {
	return str_contains($sql, 'poller_output_boost_failures') ? 1 : ($GLOBALS['scenario']['live'] ?? 0);
}

/* IS_USED_LOCK(): the connection holding the lock, NULL when it is free or false when the query fails */
function db_fetch_cell_prepared($sql, $params = array()) {
	return array_key_exists('holder', $GLOBALS['scenario']) ? $GLOBALS['scenario']['holder'] : 12;
}

function boost_acquire_archive_lifecycle_lock($timeout = 0) {
	$GLOBALS['probe']['locks'][] = $timeout;

	return ($GLOBALS['scenario']['lock_held'] ?? false) ? false : 'boost.archive.lifecycle';
}

function boost_release_archive_lifecycle_lock($lock_name) {
	if ($lock_name !== false) {
		$GLOBALS['probe']['released'][] = $lock_name;
	}
}

function register_process_start($tasktype, $taskname, $taskid = 0, $timeout = 300) {
	return false;
}

register_shutdown_function(function () {
	print json_encode($GLOBALS['probe'], JSON_THROW_ON_ERROR);
});

if ($scenario['case'] == 'schedule') {
	\cacti_fixture_source_function($root . '/poller_boost.php', 'boost_time_to_run', __NAMESPACE__);

	$GLOBALS['probe']['run_now'] = boost_time_to_run($scenario['forcerun'] ?? true, 200000, 199000, 202600);
} elseif ($scenario['case'] == 'caller') {
	/* the main script deciding to run or to mark Boost complete; the run itself is not reached */
	\cacti_fixture_source_function($root . '/poller_boost.php', 'boost_time_to_run', __NAMESPACE__);

	$GLOBALS['probe']['config'] = array();

	\cacti_fixture_source_block($root . '/poller_boost.php', __NAMESPACE__,
		"/^(\t\\\$run_now = boost_time_to_run\(.*?\n\t\} (?:elseif \(!\\\$archive_busy\) |else )\{\n.*?\n\t\}\n)/ms",
		array('forcerun' => false, 'current_time' => 200000, 'last_run_time' => 199000, 'next_run_time' => 202600));
} else {
	\cacti_fixture_source_block($root . '/poller_boost.php', __NAMESPACE__, '/^(\t\tif \(!register_process_start\(\'boost\', \'master\'.*?\n\t\t\})/ms', array('config' => array('poller_id' => 1), 'forcerun' => $scenario['forcerun']));
}
