<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cli/poller_reindex_hosts.php switches a Remote Data Collector to the main
 * database, so the reindex results must also be copied to the collector's own
 * database, or it polls with the old indexes until the next sync.
 */

namespace CactiRemoteReindexCopyTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function run_data_query($host_id, $data_query_id, $debug = false, $force = false) {
	$GLOBALS['reindex_calls'][] = array('query', $host_id, $data_query_id);
}

function poller_push_reindex_data_to_poller($host_id = 0, $data_query_id = 0, $force = false, $db_cnn_id = false) {
	$GLOBALS['reindex_calls'][] = array('copy', $host_id, $data_query_id, $force, $db_cnn_id);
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

function run_reindex(int $poller_id, int $device_poller_id = 2) : array {
	$GLOBALS['reindex_calls'] = array();

	\cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/cli/poller_reindex_hosts.php',
		__NAMESPACE__,
		'/^\$i = 1;\n(.*?^\tset_config_option\(\'reindex_last_run_time\', time\(\)\);\n\})/ms',
		array(
			'config'          => array('poller_id' => $poller_id),
			'data_queries'    => array(array('host_id' => 82, 'snmp_query_id' => 16, 'description' => 'collector device', 'poller_id' => $device_poller_id)),
			'debug'           => true,
			'force'           => false,
			'total_start'     => microtime(true),
			'i'               => 1,
			'local_db_cnn_id' => 'local-connection',
		)
	);

	return $GLOBALS['reindex_calls'];
}

test('a remote collector copies the reindex results to its own database', function () {
	expect(run_reindex(2))->toBe(array(
		array('query', 82, 16),
		array('copy', 82, 16, true, 'local-connection'),
	));
});

test('the main poller has no copy to refresh', function () {
	expect(run_reindex(1))->toBe(array(array('query', 82, 16)));
});

test('a remote collector does not copy the reindex results of another collector\'s device', function () {
	expect(run_reindex(2, 3))->toBe(array(array('query', 82, 16)));

	expect(file_get_contents(dirname(__DIR__, 4) . '/cli/poller_reindex_hosts.php'))
		->toContain('SELECT description, hostname, host_id, snmp_query_id, host.poller_id');
});
