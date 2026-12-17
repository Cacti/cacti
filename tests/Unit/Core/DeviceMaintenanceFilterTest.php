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
 * The Devices list marks and filters devices in an active maintenance
 * schedule. get_maint_hosts() and get_device_records() are loaded unchanged
 * into a fixture namespace with the real db_in_params(); only the database,
 * request and plugin helpers are replaced.
 */

namespace CactiDeviceMaintenanceFilterFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

$GLOBALS['maint_schedules'] = [];
$GLOBALS['maint_rows']      = [];
$GLOBALS['maint_request']   = [];
$GLOBALS['maint_queries']   = [];

function db_fetch_assoc(string $sql) : array {
	return $GLOBALS['maint_schedules'];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['maint_queries'][] = [$sql, $params];

	return str_contains($sql, 'FROM plugin_maint_hosts') ? $GLOBALS['maint_rows'] : [];
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	$GLOBALS['maint_queries'][] = [$sql, $params];

	return $GLOBALS['maint_rows'][0] ?? [];
}

function db_column_exists(string $table, string $column) : bool {
	return false;
}

function api_plugin_is_enabled(string $plugin) : bool {
	return $plugin === 'maint';
}

function api_plugin_hook_function(string $hook, mixed $data) : mixed {
	return $data;
}

function grv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['maint_request'][$name] ?? $default;
}

function get_total_row_data(mixed $user, string $sql, array $params, string $type) : int {
	$GLOBALS['maint_queries'][] = [$sql, $params];

	return 0;
}

function read_config_option(string $name) : string {
	return '300';
}

function get_order_string() : string {
	return 'ORDER BY host.description ASC';
}

if (!function_exists(__NAMESPACE__ . '\\get_maint_hosts')) {
	$root = dirname(__DIR__, 3);

	\cacti_fixture_source_function($root . '/lib/database.php', 'db_in_params', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/host.php', 'get_maint_hosts', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/host.php', 'get_device_records', __NAMESPACE__);
}

/**
 * Returns the device list query, the last statement get_device_records runs.
 *
 * @return array{0: string, 1: array<mixed>}
 */
function maint_list_query() : array {
	return $GLOBALS['maint_queries'][array_key_last($GLOBALS['maint_queries'])];
}

beforeEach(function () {
	$_SESSION[SESS_USER_ID] = 1;

	$GLOBALS['maint_schedules'] = [['id' => 4, 'mtype' => 1, 'stime' => time() - 60, 'etime' => time() + 60, 'minterval' => 0]];
	$GLOBALS['maint_rows']      = [['host' => 5], ['host' => 9]];
	$GLOBALS['maint_queries']   = [];
	$GLOBALS['maint_request']   = [
		'filter'           => '', 'location' => '-1', 'host_status' => '-1', 'availability_method' => '-1',
		'host_template_id' => '-1', 'site_id' => '-1', 'poller_id' => '-1', 'page' => 1,
	];
});

test('every device of an active schedule is in maintenance', function () {
	expect(get_maint_hosts())->toBe([5, 9]);
});

test('no schedule in its window puts no device in maintenance', function () {
	$GLOBALS['maint_schedules'][0]['etime'] = time() - 30;

	expect(get_maint_hosts())->toBe([])
		->and($GLOBALS['maint_queries'])->toBe([]);
});

test('the In Maintenance filter lists the devices of the active schedules', function () {
	$GLOBALS['maint_request']['host_status'] = -5;
	$total                                   = 0;

	get_device_records($total, 30);

	[$sql, $params] = maint_list_query();

	expect($sql)->toContain('IF(host.id IN (?, ?), 1, 0) AS maint')
		->and($sql)->toContain('host.id IN (?, ?)')
		->and($params)->toBe([5, 9, 5, 9]);
});

test('the In Maintenance filter lists nothing when no device is in maintenance', function () {
	$GLOBALS['maint_request']['host_status'] = -5;
	$GLOBALS['maint_rows']                   = [];
	$total                                   = 0;

	get_device_records($total, 30);

	[$sql, $params] = maint_list_query();

	expect($sql)->toContain('0 AS maint')
		->and($sql)->toContain('AND 0 = 1')
		->and($params)->toBe([]);
});
