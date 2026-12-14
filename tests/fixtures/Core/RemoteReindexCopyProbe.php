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
 * Runs the unchanged reindex loop of cli/poller_reindex_hosts.php on the
 * Data Collector given, for a device on the second collector given (2 by
 * default), and prints the data queries it ran and the copies it
 * sent to the collector's own database.
 *
 *   php RemoteReindexCopyProbe.php 2 [3]
 */

namespace CactiRemoteReindexCopyProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$calls = array();

function run_data_query($host_id, $data_query_id, $debug = false, $force = false) {
	$GLOBALS['calls'][] = array('query', $host_id, $data_query_id);
}

function poller_push_reindex_data_to_poller($host_id = 0, $data_query_id = 0, $force = false, $db_cnn_id = false) {
	$GLOBALS['calls'][] = array('copy', $host_id, $data_query_id, $force, $db_cnn_id);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 0;
}

function debug($message) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function set_config_option($name, $value) {
}

\cacti_fixture_source_block(
	dirname(__DIR__, 3) . '/cli/poller_reindex_hosts.php',
	__NAMESPACE__,
	'/^\$i = 1;\n(.*?^\tset_config_option\(\'reindex_last_run_time\', time\(\)\);\n\})/ms',
	array(
		'config'          => array('poller_id' => (int) $argv[1]),
		'data_queries'    => array(array('host_id' => 82, 'snmp_query_id' => 16, 'description' => 'collector device', 'poller_id' => (int) ($argv[2] ?? 2))),
		'debug'           => true,
		'force'           => false,
		'total_start'     => microtime(true),
		'i'               => 1,
		'local_db_cnn_id' => 'local-connection',
	)
);

print json_encode($calls);
