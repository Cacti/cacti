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
 * Regression #9269: deleting a device with its graphs and data sources must
 * also remove the data sources that have no graph.
 */

namespace DeviceDeleteOrphanDataSourcesTest;

function api_plugin_hook_function($hook, $data = null) {
	return $data;
}

function object_cache_get_totals($class, $ids, $diff = false) {
}

function object_cache_update_totals($type) {
}

function db_in_clause($column, $values, $numeric = true) {
	return $column . ' IN (' . implode(',', array_map('intval', $values)) . ')';
}

function db_fetch_assoc($sql) {
	if (str_contains($sql, 'FROM graph_local')) {
		return [['id' => 10]];
	}

	// the graph delete took data source 100, data source 200 has no graph and
	// data source 300 is still used by a graph on another device
	$ids = $GLOBALS['device_delete_graphs_deleted'] ? [200, 300] : [100, 200, 300];

	// the exclusion of data sources used by a surviving graph item is part of the SQL
	if (preg_match('/AND NOT EXISTS \(\s*SELECT 1\s+FROM data_template_rrd AS dtr\s+INNER JOIN graph_templates_item AS gti\s+ON gti\.task_item_id = dtr\.id\s+WHERE dtr\.local_data_id = dl\.id\s*\)/', $sql)) {
		$ids = array_diff($ids, $GLOBALS['device_delete_in_use']);
	}

	return array_map(fn ($id) => ['id' => $id], array_values($ids));
}

function db_fetch_assoc_prepared($sql, $params = []) {
	return db_fetch_assoc($sql);
}

function db_in_params($values, $numeric = true) {
	$values = array_values(array_unique(array_map('intval', $values)));

	return [implode(', ', array_fill(0, count($values), '?')), $values];
}

function db_fetch_cell_prepared($sql, $params = []) {
	// rows of the removed data sources that survived api_data_source_remove_multi()
	if (str_contains($sql, 'FROM data_local WHERE id IN')) {
		return $GLOBALS['device_delete_ds_remaining'];
	}

	// graphs that survived api_delete_graphs()
	if (str_contains($sql, 'FROM graph_local')) {
		return $GLOBALS['device_delete_graphs_remaining'];
	}

	return 1;
}

function db_execute($sql) {
	return true;
}

function db_execute_prepared($sql, $params = []) {
	return true;
}

function db_begin_transaction() {
	return true;
}

function db_commit_transaction() {
	$GLOBALS['device_delete_committed'] = true;

	return true;
}

function db_rollback_transaction() {
	$GLOBALS['device_delete_rolled_back'] = true;
}

function raise_message($id, $text = '', $level = 0) {
	$GLOBALS['device_delete_messages'][] = $id;
}

function get_remote_poller_ids_from_devices($devices) {
	return [];
}

function api_device_purge_from_remote($ids, $poller_id = 0) {
}

function api_device_cache_crc_update($poller_id, $variable = '') {
}

function set_config_option($name, $value) {
}

function api_delete_graphs(&$graphs, $type, $update_totals = true) {
	$GLOBALS['device_delete_graphs_deleted'] = true;
	$GLOBALS['device_delete_graphs']         = array_keys($graphs);
}

function api_data_source_remove_multi($ids, $update_totals = true) {
	$GLOBALS['device_delete_removed'] = array_values($ids);
}

function api_data_source_disable_multi($ids) {
	$GLOBALS['device_delete_disabled'] = array_values($ids);
}

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', 'api_device_remove_ungraphed_data_sources', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', 'api_device_tree_report_cleanup', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', 'api_device_remove', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', 'api_device_remove_multi', __NAMESPACE__);

beforeEach(function () {
	$GLOBALS['device_delete_graphs_deleted']   = false;
	$GLOBALS['device_delete_graphs']           = [];
	$GLOBALS['device_delete_removed']          = [];
	$GLOBALS['device_delete_disabled']         = [];
	$GLOBALS['device_delete_messages']         = [];
	$GLOBALS['device_delete_in_use']           = [300];
	$GLOBALS['device_delete_ds_remaining']     = 0;
	$GLOBALS['device_delete_graphs_remaining'] = 0;
	$GLOBALS['device_delete_committed']        = false;
	$GLOBALS['device_delete_rolled_back']      = false;
});

test('api_device_remove_multi removes the data sources left without a graph', function () {
	api_device_remove_multi([5], 2);

	expect($GLOBALS['device_delete_messages'])->toBe([]);
	expect($GLOBALS['device_delete_graphs'])->toBe([10]);
	expect($GLOBALS['device_delete_removed'])->toBe([200]);
	expect($GLOBALS['device_delete_disabled'])->toBe([]);
});

test('api_device_remove removes the data sources left without a graph', function () {
	api_device_remove(5);

	expect($GLOBALS['device_delete_messages'])->toBe([]);
	expect($GLOBALS['device_delete_graphs'])->toBe([10]);
	expect($GLOBALS['device_delete_removed'])->toBe([200]);
});

test('api_device_remove_multi keeps the data sources when only the device is deleted', function () {
	api_device_remove_multi([5], 1);

	expect($GLOBALS['device_delete_removed'])->toBe([]);
	expect($GLOBALS['device_delete_disabled'])->toBe([100, 200, 300]);
});

test('api_device_remove removes every data source left when no other graph uses one', function () {
	$GLOBALS['device_delete_in_use'] = [];

	api_device_remove(5);

	expect($GLOBALS['device_delete_removed'])->toBe([200, 300]);
});

test('api_device_remove rolls back when a data source without a graph is not removed', function () {
	$GLOBALS['device_delete_ds_remaining'] = 1;

	api_device_remove(5);

	expect($GLOBALS['device_delete_removed'])->toBe([200]);
	expect($GLOBALS['device_delete_messages'])->toBe(['device_data_source_remove_failed_5']);
	expect($GLOBALS['device_delete_rolled_back'])->toBeTrue();
	expect($GLOBALS['device_delete_committed'])->toBeFalse();
});

test('api_device_remove_multi rolls back when a data source without a graph is not removed', function () {
	$GLOBALS['device_delete_ds_remaining'] = false;

	api_device_remove_multi([5], 2);

	expect($GLOBALS['device_delete_removed'])->toBe([200]);
	expect($GLOBALS['device_delete_messages'])->toBe(['device_remove_multi_data_source_failed']);
	expect($GLOBALS['device_delete_rolled_back'])->toBeTrue();
	expect($GLOBALS['device_delete_committed'])->toBeFalse();
});

test('api_device_remove_ungraphed_data_sources succeeds without querying when no device is given', function () {
	expect(api_device_remove_ungraphed_data_sources([]))->toBeTrue();
	expect($GLOBALS['device_delete_removed'])->toBe([]);
});

test('api_device_remove_ungraphed_data_sources removes nothing when every data source has a graph', function () {
	$GLOBALS['device_delete_graphs_deleted'] = true;
	$GLOBALS['device_delete_in_use']         = [200, 300];
	$GLOBALS['device_delete_ds_remaining']   = 1;

	expect(api_device_remove_ungraphed_data_sources([5]))->toBeTrue();
	expect($GLOBALS['device_delete_removed'])->toBe([]);
});

test('api_device_remove rolls back before touching data sources when a graph is not removed', function () {
	$GLOBALS['device_delete_graphs_remaining'] = 1;

	api_device_remove(5);

	expect($GLOBALS['device_delete_removed'])->toBe([]);
	expect($GLOBALS['device_delete_messages'])->toBe(['device_graph_remove_failed_5']);
	expect($GLOBALS['device_delete_rolled_back'])->toBeTrue();
	expect($GLOBALS['device_delete_committed'])->toBeFalse();
});

test('api_device_remove_multi rolls back before touching data sources when the graph count fails', function () {
	$GLOBALS['device_delete_graphs_remaining'] = false;

	api_device_remove_multi([5], 2);

	expect($GLOBALS['device_delete_removed'])->toBe([]);
	expect($GLOBALS['device_delete_messages'])->toBe(['device_remove_multi_graph_failed']);
	expect($GLOBALS['device_delete_rolled_back'])->toBeTrue();
	expect($GLOBALS['device_delete_committed'])->toBeFalse();
});
