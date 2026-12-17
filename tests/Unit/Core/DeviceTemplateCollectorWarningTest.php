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
 * Issue #9256: when a device template changes, the data query branch of
 * api_device_update_host_template() tested $raised[$poller_id] instead of
 * !isset($raised[$poller_id]). If the collector was reachable for the first
 * write and then lost, the key was undefined (a PHP warning) and the "Remote
 * Poller is Down" warning was never raised. The unchanged production function
 * runs with its database and collector calls answered here.
 */

namespace DeviceTemplateCollectorWarningTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

if (!defined('MESSAGE_LEVEL_WARN')) {
	define('MESSAGE_LEVEL_WARN', 2);
}

function object_cache_get_totals(string $type, int $id, bool $flag = false) : void {
}

function object_cache_update_totals(string $type) : void {
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $conn = false) : bool {
	return true;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	return 2;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return str_contains($sql, 'host_template_snmp_query') ? [['snmp_query_id' => 4], ['snmp_query_id' => 5]] : [];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function read_config_option(string $name) : string {
	return '1';
}

function remote_poller_up(int $poller_id) : bool {
	return true;
}

function poller_push_to_remote_db_connect(int $device_id) : mixed {
	return array_shift($GLOBALS['device_template_test_connections']) ?? false;
}

function run_data_query(int $device_id, int $query_id) : void {
}

function api_plugin_hook_function(string $hook, mixed $data = '') : mixed {
	return $data;
}

function __(string $format, mixed ...$values) : string {
	return vsprintf($format, $values);
}

function raise_message(string $id, string $text, int $level) : bool {
	$GLOBALS['device_template_test_raised'][] = $id;

	return true;
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', 'api_device_update_host_template', __NAMESPACE__);

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('device_template_test_connections', 'device_template_test_raised');
});

test('a collector lost after the first write raises its warning once (#9256)', function () {
	// the device write reaches the collector, then both data query writes do not
	$GLOBALS['device_template_test_connections'] = [1];
	$GLOBALS['device_template_test_raised']      = [];

	api_device_update_host_template(17, 3);

	expect($GLOBALS['device_template_test_raised'])->toBe(['poller_down_2']);

	// a second change must not raise the same warning again
	$GLOBALS['device_template_test_connections'] = [];

	api_device_update_host_template(17, 3);

	expect($GLOBALS['device_template_test_raised'])->toBe(['poller_down_2']);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
