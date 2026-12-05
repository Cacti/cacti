<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression #9269: deleting a device with its graphs and data sources must
 * also remove the data sources that have no graph.
 */

namespace DeviceDeleteOrphanDataSourcesTest;

function api_plugin_hook_function($hook, $data = null) {
	return $data;
}

function db_fetch_assoc($sql) {
	if (str_contains($sql, 'FROM graph_local')) {
		return array(array('id' => 10));
	}

	// the graph delete took data source 100, data source 200 has no graph
	$ids = $GLOBALS['device_delete_graphs_deleted'] ? array(array('id' => 200)) : array(array('id' => 100), array('id' => 200));

	return $ids;
}

function db_fetch_assoc_prepared($sql, $params) {
	return db_fetch_assoc($sql);
}

function db_fetch_cell_prepared($sql, $params) {
	return 1;
}

function db_execute($sql) {
}

function db_execute_prepared($sql, $params = array()) {
}

function get_remote_poller_ids_from_devices($devices) {
	return array();
}

function api_device_purge_from_remote($ids, $poller_id) {
}

function api_device_cache_crc_update($poller_id) {
}

function set_config_option($name, $value) {
}

function api_delete_graphs($graphs, $type) {
	$GLOBALS['device_delete_graphs_deleted'] = true;
	$GLOBALS['device_delete_graphs']         = array_keys($graphs);
}

function api_data_source_remove_multi($ids) {
	$GLOBALS['device_delete_removed'] = array_values($ids);
}

function api_data_source_disable_multi($ids) {
	$GLOBALS['device_delete_disabled'] = array_values($ids);
}

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/api_device.php', 'api_device_remove', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/api_device.php', 'api_device_remove_multi', __NAMESPACE__);

beforeEach(function () {
	$GLOBALS['config']['cacti_server_os'] = $GLOBALS['config']['cacti_server_os'] ?? 'unix';

	$GLOBALS['device_delete_graphs_deleted'] = false;
	$GLOBALS['device_delete_graphs']         = array();
	$GLOBALS['device_delete_removed']        = array();
	$GLOBALS['device_delete_disabled']       = array();
});

test('api_device_remove_multi removes the data sources left without a graph', function () {
	api_device_remove_multi(array(5), 2);

	expect($GLOBALS['device_delete_graphs'])->toBe(array(10));
	expect($GLOBALS['device_delete_removed'])->toBe(array(200));
	expect($GLOBALS['device_delete_disabled'])->toBe(array());
});

test('api_device_remove removes the data sources left without a graph', function () {
	api_device_remove(5);

	expect($GLOBALS['device_delete_graphs'])->toBe(array(10));
	expect($GLOBALS['device_delete_removed'])->toBe(array(200));
});

test('api_device_remove_multi keeps the data sources when only the device is deleted', function () {
	api_device_remove_multi(array(5), 1);

	expect($GLOBALS['device_delete_removed'])->toBe(array());
	expect($GLOBALS['device_delete_disabled'])->toBe(array(100, 200));
});
