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
 * Deleting a device together with its graphs and data sources also removes a
 * data source that no longer has a graph, which api_delete_graphs() does not
 * reach. The unchanged api_device.php functions run against recorded calls.
 */

namespace DeviceRemoveDataSourcesTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function array_rekey($rows, $key, $value) {
	$out = array();

	foreach ($rows as $row) {
		$out[$row[$key]] = $row[$value];
	}

	return $out;
}

function api_plugin_hook_function($hook, $data = null) {
	return $data;
}

function db_execute($sql) {
	$GLOBALS['calls'][] = 'execute';

	return true;
}

function db_execute_prepared($sql, $params = array()) {
	return true;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 1;
}

function graphs_deleted() {
	return (bool) array_filter($GLOBALS['calls'], fn ($c) => str_starts_with($c, 'graphs:'));
}

/* the data_local rows, less those a surviving graph item uses when the SQL excludes them */
function data_local_rows($sql, $rows) {
	if (preg_match('/AND id NOT IN \(\s*SELECT dtr\.local_data_id\s+FROM data_template_rrd AS dtr\s+INNER JOIN graph_templates_item AS gti\s+ON gti\.task_item_id = dtr\.id\s*\)/', $sql)) {
		$rows = array_values(array_filter($rows, fn ($row) => !in_array($row['id'], $GLOBALS['in_use'])));
	}

	return $rows;
}

function db_fetch_assoc($sql) {
	if (str_contains($sql, 'FROM data_local')) {
		return data_local_rows($sql, graphs_deleted() ? $GLOBALS['data_local_after_graphs'] : $GLOBALS['before']['data']);
	}

	return $GLOBALS['before'][str_contains($sql, 'graph_local') ? 'graphs' : 'data'];
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	if (str_contains($sql, 'FROM data_local')) {
		return data_local_rows($sql, $GLOBALS['data_local_after_graphs']);
	}

	return $GLOBALS['before']['graphs'];
}

function get_remote_poller_ids_from_devices($devices) {
	return array();
}

function api_delete_graphs(&$ids, $type) {
	$GLOBALS['calls'][] = 'graphs:' . implode(',', $ids) . ':' . $type;
}

function api_data_source_remove_multi($ids) {
	$GLOBALS['calls'][] = 'sources:' . implode(',', $ids);
}

function api_data_source_disable_multi($ids) {
	$GLOBALS['calls'][] = 'disable:' . implode(',', $ids);
}

function api_device_cache_crc_update($poller_id) {
}

function set_config_option($name, $value) {
}

function api_device_purge_from_remote($ids, $poller_id) {
}

function remote_poller_up($poller_id) {
	return false;
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', 'api_device_remove', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', 'api_device_remove_multi', __NAMESPACE__);

beforeEach(function () {
	$GLOBALS['calls']                  = array();
	$GLOBALS['before']                 = array('graphs' => array(array('id' => 5)), 'data' => array(array('id' => 7), array('id' => 8)));
	$GLOBALS['data_local_after_graphs'] = array(array('id' => 8));
	$GLOBALS['in_use']                  = array();
});

test('removing several devices with their graphs also removes the data sources left on them', function () {
	api_device_remove_multi(array(3, 4), 2);

	expect($GLOBALS['calls'])->toContain('graphs:5:2')
		->and($GLOBALS['calls'])->toContain('sources:8');
});

test('removing a device also removes the data sources left on it', function () {
	api_device_remove(3);

	expect($GLOBALS['calls'])->toBe(array('graphs:5:2', 'sources:8'));
});

test('no data source removal runs when none is left', function () {
	$GLOBALS['data_local_after_graphs'] = array();

	api_device_remove(3);
	api_device_remove_multi(array(3), 2);

	expect(array_filter($GLOBALS['calls'], fn ($c) => str_starts_with($c, 'sources:')))->toBe(array());
});

test('keeping the data sources detaches them instead of removing them', function () {
	api_device_remove_multi(array(3), 1);

	expect(array_filter($GLOBALS['calls'], fn ($c) => str_starts_with($c, 'sources:')))->toBe(array())
		->and($GLOBALS['calls'])->toContain('disable:7,8');
});

test('a data source that a graph on another device uses is kept', function () {
	$GLOBALS['data_local_after_graphs'] = array(array('id' => 8), array('id' => 9));
	$GLOBALS['in_use']                  = array(9);

	api_device_remove(3);
	api_device_remove_multi(array(3), 2);

	$removed = array_values(array_filter($GLOBALS['calls'], fn ($c) => str_starts_with($c, 'sources:')));

	expect($removed)->toBe(array('sources:8', 'sources:8'));
});

test('every data source left is removed when no other graph uses one', function () {
	$GLOBALS['data_local_after_graphs'] = array(array('id' => 8), array('id' => 9));

	api_device_remove(3);

	expect($GLOBALS['calls'])->toBe(array('graphs:5:2', 'sources:8,9'));
});
