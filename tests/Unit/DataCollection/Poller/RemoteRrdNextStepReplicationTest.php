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
 * A Remote Data Collector owns poller_item.rrd_next_step.  It must not push
 * every poller_item row back to the main database each polling cycle, and the
 * main server must not overwrite the remote's value when it replicates
 * poller_item out or rebuilds the poller cache for a remote device.  The
 * production functions are loaded unchanged into a fixture namespace with the
 * database layer replaced.
 */

namespace CactiRemoteRrdNextStepFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

// resolved ahead of any global POLLER_ID, so the sliced function runs as a remote
const POLLER_ID = 2;

function cacti_sizeof(mixed $array) : int {
	return (is_array($array) || $array instanceof \Countable) ? count($array) : 0;
}

function db_fetch_row(string $sql, bool $log = true, mixed $conn = false) : array {
	return ['Value' => 16777216];
}

function db_fetch_cell(string $sql, string $col = '', bool $log = true, mixed $conn = false) : mixed {
	return $GLOBALS['rrd_next_step_fixture']['remote_rows'];
}

function db_column_exists(string $table, string $column, bool $log = true, mixed $conn = false) : bool {
	return true;
}

function db_qstr(mixed $value) : string {
	return "'" . addslashes((string) $value) . "'";
}

function db_execute(string $sql, bool $log = true, mixed $conn = false) : bool {
	$GLOBALS['rrd_next_step_fixture']['sql'][]   = $sql;
	$GLOBALS['rrd_next_step_fixture']['conns'][] = $conn;

	return true;
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $conn = false) : bool {
	return true;
}

function db_fetch_cell_prepared(string $sql, array $params = [], string $col = '', bool $log = true, mixed $conn = false) : mixed {
	return 0;
}

function remote_poller_up(int $poller_id) : bool {
	return true;
}

function poller_push_to_remote_db_connect(int $poller_id, bool $connect = false) : mixed {
	return 'remote';
}

function raise_message(mixed ...$args) : void {
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

function set_config_option(string $name, mixed $value) : void {
}

function db_affected_rows(mixed $conn = false) : int {
	return 0;
}

function cacti_log(mixed ...$args) : void {
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true, mixed $conn = false) : array {
	if (str_contains($sql, 'FROM poller_item AS pi')) {
		return [['local_data_id' => 10, 'rrd_name' => 'traffic_in', 'rrd_step' => 300, 'rrd_next_step' => 120]];
	}

	return [['id' => 1]];
}

function db_fetch_row_prepared(string $sql, array $params = [], bool $log = true, mixed $conn = false) : array {
	return [];
}

function poller_connect_to_remote(int $poller_id) : mixed {
	return 'remote';
}

function api_plugin_hook_function(string $name, mixed $data = '') : mixed {
	return $data;
}

function poller_push_table(mixed $db_cnn, array $records, string $table, bool $ignore = false, array $dupes = []) : void {
	$GLOBALS['rrd_next_step_fixture']['pushed'][] = $table;
}

if (!function_exists(__NAMESPACE__ . '\\replicate_table_to_poller')) {
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';

	foreach (['replicate_table_to_poller', 'poller_push_data_to_main'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
	}

	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/utility.php', 'poller_update_poller_cache_from_buffer', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/api_device.php', 'api_device_replicate_out', __NAMESPACE__);

	foreach (['db_is_safe_identifier', 'db_schema_identifiers_valid'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/database.php', $function, __NAMESPACE__);
	}
}

function replicate_poller_item_sql(int $remote_rows, array $exclude) : string {
	$GLOBALS['rrd_next_step_fixture'] = ['remote_rows' => $remote_rows, 'sql' => []];

	$data = [
		['local_data_id' => 10, 'rrd_name' => 'traffic_in', 'rrd_step' => 300, 'rrd_next_step' => 120],
	];

	replicate_table_to_poller(false, $data, 'poller_item', $exclude);

	expect($GLOBALS['rrd_next_step_fixture']['sql'])->toHaveCount(1);

	return $GLOBALS['rrd_next_step_fixture']['sql'][0];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('rrd_next_step_fixture');
});

test('an excluded column is inserted for new rows but never overwritten on existing rows', function () {
	$sql = replicate_poller_item_sql(5, ['rrd_next_step']);

	[$insert, $update] = explode(' ON DUPLICATE KEY UPDATE ', $sql);

	expect($insert)->toContain('rrd_next_step')
		->and($insert)->toContain("'120'")
		->and($update)->toContain('rrd_step=VALUES(rrd_step)')
		->and($update)->not->toContain('rrd_next_step');
});

test('excluding every column inserts new rows only', function () {
	$sql = replicate_poller_item_sql(5, ['local_data_id', 'rrd_name', 'rrd_step', 'rrd_next_step']);

	expect($sql)->toStartWith('INSERT IGNORE INTO poller_item (')
		->and($sql)->not->toContain('ON DUPLICATE KEY UPDATE');
});

test('a remote data collector pushes device status but not poller_item to main', function () {
	$GLOBALS['rrd_next_step_fixture']['pushed'] = [];

	poller_push_data_to_main();

	expect($GLOBALS['rrd_next_step_fixture']['pushed'])->toBe(['host', 'host_errors']);
});

test('a poller cache rebuild keeps the remote rrd_next_step but sets it on main', function () {
	$GLOBALS['rrd_next_step_fixture'] = ['sql' => [], 'conns' => []];

	$item  = "(10, 2, 5, 0, 'host', '', 2, 500, 1, '', '', '', '', '', '', '', 161, 'traffic_in', '/rra/a.rrd', 1, 300, 120, '%s', '', '', 1)";
	$items = [sprintf($item, str_repeat('x', 260000)), sprintf($item, '')];

	// the oversized first row flushes inside the loop, the second in the final flush
	poller_update_poller_cache_from_buffer([10], $items, 2);

	$fixture = $GLOBALS['rrd_next_step_fixture'];

	expect($fixture['conns'])->toBe([false, 'remote', false, 'remote']);

	foreach ($fixture['sql'] as $index => $sql) {
		[$insert, $update] = explode(' ON DUPLICATE KEY UPDATE', $sql);

		expect($insert)->toContain('rrd_next_step')
			->and($update)->toContain('rrd_step = VALUES(rrd_step)');

		if ($fixture['conns'][$index] === false) {
			expect($update)->toContain('rrd_next_step = VALUES(rrd_next_step)');
		} else {
			expect($update)->not->toContain('rrd_next_step');
		}
	}
});

test('per-device replication keeps the remote rrd_next_step on existing poller items', function () {
	$GLOBALS['rrd_next_step_fixture'] = ['remote_rows' => 5, 'sql' => [], 'conns' => []];

	expect(api_device_replicate_out(5, 2))->toBeTrue();

	$poller_item = array_values(array_filter($GLOBALS['rrd_next_step_fixture']['sql'], fn ($sql) => str_starts_with($sql, 'INSERT INTO poller_item (')));

	expect($poller_item)->toHaveCount(1);

	[$insert, $update] = explode(' ON DUPLICATE KEY UPDATE ', $poller_item[0]);

	expect($insert)->toContain('rrd_next_step')
		->and($update)->toContain('rrd_step=VALUES(rrd_step)')
		->and($update)->not->toContain('rrd_next_step');
});

test('full replication excludes rrd_next_step from poller_item updates', function () {
	expect(file_get_contents(dirname(__DIR__, 4) . '/lib/poller.php'))
		->toMatch('/replicate_out_filtered_table\\(\\$rcnn_id, \'poller_item\', [^;]*\'rrd_next_step\'/');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
