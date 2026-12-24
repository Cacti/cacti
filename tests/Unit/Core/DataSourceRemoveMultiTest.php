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
 * api_data_source_remove_multi() deletes the rows each data source keeps,
 * on the main database and on every remote poller that collects them. It is
 * loaded unchanged into a fixture namespace with the real db_in_params() and
 * cacti_sizeof(); the database, poller and plugin helpers record their calls.
 */

namespace CactiDataSourceRemoveMultiFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['ds_remove_calls']   = [];
$GLOBALS['ds_remove_pollers'] = [];
$GLOBALS['ds_remove_options'] = [];

function ds_remove_record(string $call, mixed ...$arguments) : void {
	$GLOBALS['ds_remove_calls'][] = [$call, ...$arguments];
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $conn = false) : bool {
	ds_remove_record('execute', preg_replace('/\s+/', ' ', trim($sql)), $params, $conn);

	return true;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [['id' => 11], ['id' => 12]];
}

function object_cache_get_totals(string $class, mixed $object_ids, bool $diff = false) : void {
	ds_remove_record('totals', $class, $object_ids);
}

function object_cache_update_totals(string $direction) : void {
	ds_remove_record('update_totals', $direction);
}

function api_plugin_hook_function(string $hook, mixed $data) : mixed {
	ds_remove_record('hook', $hook, $data);

	return $data;
}

function read_config_option(string $name) : string {
	return $GLOBALS['ds_remove_options'][$name] ?? '';
}

function get_remote_poller_ids_from_data_sources(array $local_data_ids) : array {
	return $GLOBALS['ds_remove_pollers'];
}

function poller_push_to_remote_db_connect(int $poller_id, bool $class = false) : mixed {
	return 'poller' . $poller_id;
}

function poller_item_delete_for_data_source(array $local_data_ids, mixed $conn = false, bool $log = true) : void {
	ds_remove_record('poller_items', $local_data_ids, $conn);
}

function api_data_source_cache_crc_update(int $poller_id) : void {
	ds_remove_record('crc', $poller_id);
}

if (!function_exists(__NAMESPACE__ . '\\api_data_source_remove_multi')) {
	$root = dirname(__DIR__, 3);

	\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/database.php', 'db_in_params', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/api_data_source.php', 'api_data_source_remove_multi', __NAMESPACE__);
}

/**
 * The deletes for data sources 5 and 6 on one connection, in order.
 *
 * @return list<array{0: string, 1: string, 2: array<int>, 3: mixed}|array{0: string, 1: array<int>, 2: mixed}>
 */
function ds_remove_deletes(mixed $conn) : array {
	$ids     = [5, 6];
	$deletes = [
		['execute', 'DELETE FROM data_input_data WHERE data_template_data_id IN (?, ?)', [11, 12], $conn],
	];

	if ($conn !== false) {
		return $deletes;
	}

	$by_source = static fn (string $table, string $column = 'local_data_id') : array => ['execute', "DELETE FROM $table WHERE $column IN (?, ?)", $ids, false];

	return [
		...$deletes,
		$by_source('data_template_data'),
		$by_source('data_template_rrd'),
		['poller_items', $ids, false],
		$by_source('data_local', 'id'),
		$by_source('data_debug', 'datasource'),
		$by_source('data_source_stats_daily'),
		$by_source('data_source_stats_hourly'),
		$by_source('data_source_stats_hourly_cache'),
		$by_source('data_source_stats_hourly_last'),
		$by_source('data_source_stats_monthly'),
		$by_source('data_source_stats_weekly'),
		$by_source('data_source_stats_yearly'),
		$by_source('poller_output'),
		$by_source('poller_output_boost'),
	];
}

beforeEach(function () {
	$GLOBALS['ds_remove_calls']   = [];
	$GLOBALS['ds_remove_pollers'] = [];
	$GLOBALS['ds_remove_options'] = [];
});

test('removing data sources deletes every row they keep and refreshes the totals', function () {
	api_data_source_remove_multi([5, '6']);

	expect($GLOBALS['ds_remove_calls'])->toBe([
		['totals', 'data_source', [5, '6']],
		['hook', 'data_source_remove', [5, '6']],
		...ds_remove_deletes(false),
		['update_totals', 'delete'],
	]);
});

test('a remote poller loses the same core, poller and boost rows', function () {
	$GLOBALS['ds_remove_pollers'] = [3];

	api_data_source_remove_multi([5, 6], false);

	$remote = static fn (string $table, string $column = 'local_data_id') : array => ['execute', "DELETE FROM $table WHERE $column IN (?, ?)", [5, 6], 'poller3'];

	$local = ds_remove_deletes(false);

	expect($GLOBALS['ds_remove_calls'])->toBe([
		['hook', 'data_source_remove', [5, 6]],
		$local[0],
		...ds_remove_deletes('poller3'),
		...array_slice($local, 1),
		$remote('data_template_data'),
		$remote('data_template_rrd'),
		['poller_items', [5, 6], 'poller3'],
		$remote('data_local', 'id'),
		$remote('poller_output'),
		$remote('poller_output_boost'),
		['crc', 3],
	]);
});

test('auto-clean queues the removed files with the configured action', function () {
	$GLOBALS['ds_remove_options'] = ['rrd_autoclean' => 'on', 'rrd_autoclean_method' => '3'];

	api_data_source_remove_multi([5, 6], false);

	expect($GLOBALS['ds_remove_calls'][2])->toBe(['execute', "INSERT INTO data_source_purge_action (local_data_id, name, action) SELECT local_data_id, REPLACE(data_source_path, '<path_rra>/', ''), ? FROM data_template_data WHERE local_data_id IN (?, ?) ON DUPLICATE KEY UPDATE action=VALUES(action)", ['3', 5, 6], false]);
});

test('no data sources means no work', function () {
	api_data_source_remove_multi([]);

	expect($GLOBALS['ds_remove_calls'])->toBe([]);
});
