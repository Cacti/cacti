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
 * Runs the unchanged log_cacti_stats() of poller.php as the Data Collector
 * given and prints how often it updated the SNMP Agent statistics.
 *
 *   php RemoteCollectorStatsProbe.php 2
 */

namespace CactiRemoteCollectorStatsProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/poller.php', 'log_cacti_stats', __NAMESPACE__);

function db_fetch_row_prepared($sql, $params = array(), $log = true, $conn = false) {
	return array('total_polls' => 0, 'min_time' => '', 'max_time' => '', 'avg_time' => 0);
}

function db_execute_prepared($sql, $params = array(), $log = true, $conn = false) {
	return true;
}

function cacti_log($message, $echo = false, $environ = '', $level = 0) {
	$GLOBALS['logged'] = true;
}

function set_config_option($name, $value) {
}

function api_plugin_hook_function($name, $data) {
	return $data;
}

function snmpagent_cacti_stats_update($data) {
	$GLOBALS['stats_snmpagent']++;
}

$poller_id        = (int) $argv[1];
$poller_db_cnn_id = false;
$stats_snmpagent  = 0;
$logged           = false;

log_cacti_stats(microtime(true), 'spine', 1, 1, 3, 3, 54, 0);

print json_encode(array('updates' => $stats_snmpagent, 'logged' => $logged));
