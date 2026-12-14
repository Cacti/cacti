<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Only the main data collector builds the SNMP Agent MIB cache, so a Remote
 * Data Collector updating its empty cache logged 'MIB table does not exist'
 * after every poll.
 */

namespace CactiRemoteCollectorStatsTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/poller.php', 'log_cacti_stats', __NAMESPACE__);

function db_fetch_row_prepared($sql, $params = array(), $log = true, $conn = false) {
	return array('total_polls' => 0, 'min_time' => '', 'max_time' => '', 'avg_time' => 0);
}

function db_execute_prepared($sql, $params = array(), $log = true, $conn = false) {
	return true;
}

function cacti_log($message, $echo = false, $environ = '', $level = 0) {
}

function set_config_option($name, $value) {
}

function api_plugin_hook_function($name, $data) {
	return $data;
}

function snmpagent_cacti_stats_update($data) {
	$GLOBALS['stats_snmpagent']++;
}

test('only the main data collector updates the SNMP Agent statistics', function (int $poller_id, int $updates) {
	$GLOBALS['poller_id']        = $poller_id;
	$GLOBALS['poller_db_cnn_id'] = false;
	$GLOBALS['stats_snmpagent']  = 0;

	log_cacti_stats(microtime(true), 'spine', 1, 1, 3, 3, 54, 0);

	expect($GLOBALS['stats_snmpagent'])->toBe($updates)
		->and($GLOBALS['logged'])->toBeTrue();
})->with(array(
	'main'   => array(1, 1),
	'remote' => array(2, 0),
));
