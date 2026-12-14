<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Stream data sources are written to poller_output_boost by a Stream
 * receiver and never have poller items.  Boost must still resolve their RRD
 * path and update template, accept their queued retries and recognize them as
 * owned by the poller of their Device, while every other data source keeps
 * resolving through poller_item.
 */

namespace BoostStreamDataSourceFixture;

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/SourceSlice.php';

function boost_stream_statement($sql, $params) {
	$statement = $GLOBALS['boost_stream_pdo']->prepare(str_replace('""', "''", $sql));
	$statement->execute(array_values($params));

	return $statement;
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $conn = false) {
	try {
		return boost_stream_statement($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
	} catch (\PDOException $e) {
		return false;
	}
}

function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $conn = false) {
	try {
		$row = boost_stream_statement($sql, $params)->fetch(\PDO::FETCH_NUM);
	} catch (\PDOException $e) {
		return false;
	}

	return $row === false ? false : $row[0];
}

function get_data_source_path($local_data_id, $expand_paths) {
	$GLOBALS['boost_stream_path_lookups'][] = $local_data_id;

	if (array_key_exists($local_data_id, $GLOBALS['boost_stream_paths'])) {
		return $GLOBALS['boost_stream_paths'][$local_data_id];
	}

	return '/rra/' . $local_data_id . '.rrd';
}

function data_source_path_within_rra($path) {
	return strpos($path, '/rra/') === 0 && strpos($path, '..') === false;
}

function boostStreamLoadFunctions($root) {
	if (function_exists(__NAMESPACE__ . '\\boost_get_stream_rrd_metadata')) {
		return;
	}

	foreach(array(
		'boost_get_stream_rrd_metadata',
		'boost_expand_stream_rrd_path',
		'boost_get_rrd_filename_and_template',
		'boost_prime_rrd_metadata_cache',
		'boost_failure_retry_destination_is_current',
		'boost_validate_poller_ownership',
		'boost_poller_owned_local_data_ids',
	) as $function) {
		\cacti_fixture_source_function($root . '/lib/boost.php', $function, __NAMESPACE__);
	}
}

beforeEach(function () use ($root) {
	boostStreamLoadFunctions($root);

	unset($GLOBALS['boost_rrd_metadata_cache'], $GLOBALS['boost_unused_data_source_cache']);

	$GLOBALS['config']['rra_path']          = '/rra';
	$GLOBALS['boost_stream_paths']          = array();
	$GLOBALS['boost_stream_path_lookups']   = array();

	$pdo = new \PDO('sqlite::memory:');
	$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

	$pdo->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, poller_id INTEGER)');
	$pdo->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, data_template_id INTEGER, host_id INTEGER)');
	$pdo->exec("CREATE TABLE data_template_data (local_data_id INTEGER, data_input_id INTEGER, data_source_path TEXT DEFAULT '', active TEXT DEFAULT 'on')");
	$pdo->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, type_id INTEGER)');
	$pdo->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_source_name TEXT)');
	$pdo->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, task_item_id INTEGER)');
	$pdo->exec('CREATE TABLE poller_item (local_data_id INTEGER, poller_id INTEGER, rrd_name TEXT, rrd_path TEXT)');

	$pdo->exec('INSERT INTO host (id, poller_id) VALUES (1, 1), (2, 2)');
	$pdo->prepare('INSERT INTO data_input (id, type_id) VALUES (1, ?), (2, ?)')->execute([DATA_INPUT_TYPE_SCRIPT, DATA_INPUT_TYPE_STREAM]);

	// 11 and 14 are Stream data sources, 12 is polled and 13 is a script data source without poller items
	$pdo->exec('INSERT INTO data_local (id, data_template_id, host_id) VALUES (11, 5, 1), (12, 6, 1), (13, 6, 1), (14, 5, 2)');
	$pdo->exec('INSERT INTO data_template_data (local_data_id, data_input_id) VALUES (11, 2), (12, 1), (13, 1), (14, 2)');
	$pdo->exec("INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES
		(1, 11, 'usage_user'), (2, 11, 'usage_system'), (3, 11, 'usage_unused'),
		(4, 12, 'value'), (5, 13, 'value'), (6, 14, 'value')");
	$pdo->exec('INSERT INTO graph_templates_item (id, task_item_id) VALUES (1, 1), (2, 2), (3, 2), (4, 4), (5, 5), (6, 6)');
	$pdo->exec("INSERT INTO poller_item (local_data_id, poller_id, rrd_name, rrd_path) VALUES (12, 1, 'value', '/polled/12.rrd')");

	$GLOBALS['boost_stream_pdo'] = $pdo;
});

test('a Stream data source without poller items resolves from the data source', function () {
	expect(boost_get_rrd_filename_and_template(11))->toBe(array(
		'rrd_path'     => '/rra/11.rrd',
		'rrd_template' => 'usage_system:usage_user'
	));
});

test('a non Stream data source without poller items stays unresolved', function () {
	expect(boost_get_rrd_filename_and_template(13)['rrd_path'])->toBe('')
		->and(boost_get_rrd_filename_and_template(12)['rrd_path'])->toBe('/polled/12.rrd');
});

test('priming the metadata cache resolves Stream data sources and their unused items', function () {
	expect(boost_prime_rrd_metadata_cache(array(11, 12, 13)))->toBeTrue();

	expect($GLOBALS['boost_rrd_metadata_cache'][11])->toBe(array(
		'rrd_path'     => '/rra/11.rrd',
		'rrd_template' => 'usage_system:usage_user',
	))
		->and($GLOBALS['boost_unused_data_source_cache'][11])->toBe(array('usage_unused' => 'usage_unused'))
		->and($GLOBALS['boost_rrd_metadata_cache'][12]['rrd_path'])->toBe('/polled/12.rrd')
		->and($GLOBALS['boost_rrd_metadata_cache'][13]['rrd_path'])->toBe('');
});

test('a queued retry of a Stream data source targets its current path', function () {
	expect(boost_failure_retry_destination_is_current(11, '/rra/11.rrd'))->toBeTrue()
		->and(boost_failure_retry_destination_is_current(11, '/old/11.rrd'))->toBeFalse()
		->and(boost_failure_retry_destination_is_current(13, '/rra/13.rrd'))->toBeFalse();
});

test('Stream data sources belong to the poller of their Device', function () {
	expect(boost_validate_poller_ownership(array(array('local_data_id' => 11), array('local_data_id' => 12)), 1))->toBeTrue()
		->and(boost_validate_poller_ownership(array(array('local_data_id' => 14)), 1))->toBeFalse()
		->and(boost_validate_poller_ownership(array(array('local_data_id' => 14)), 2))->toBeTrue()
		->and(boost_validate_poller_ownership(array(array('local_data_id' => 13)), 1))->toBeFalse();
});

test('stored Stream paths resolve with the batch, and only generated or escaping ones are looked up', function () {
	$pdo = $GLOBALS['boost_stream_pdo'];
	$pdo->exec("UPDATE data_template_data SET data_source_path = '<path_rra>/host_cpu_11.rrd' WHERE local_data_id = 11");
	$pdo->exec("UPDATE data_template_data SET data_source_path = '<path_rra>/../../www/14.rrd' WHERE local_data_id = 14");

	$metadata = boost_get_stream_rrd_metadata(array(11, 14));

	expect($metadata[11]['rrd_path'])->toBe('/rra/host_cpu_11.rrd')
		->and($metadata[14]['rrd_path'])->toBe('/rra/14.rrd')
		->and($GLOBALS['boost_stream_path_lookups'])->toBe(array(14));
});

test('a Stream data source whose path cannot be resolved fails the lookup, so its rows are retained', function () {
	$GLOBALS['boost_stream_paths'][11] = null;

	expect(boost_get_stream_rrd_metadata(array(11)))->toBeFalse()
		->and(boost_prime_rrd_metadata_cache(array(11, 12)))->toBeFalse()
		->and(boost_get_rrd_filename_and_template(11))->toBe(array())
		->and($GLOBALS['boost_rrd_metadata_cache'] ?? array())->not->toHaveKey(11);
});

test('on-demand Boost keeps the rows of a data source whose RRD file is unknown', function () use ($root) {
	$source = file_get_contents($root . '/lib/boost.php');
	$start  = strpos($source, 'function boost_process_poller_output(');
	$body   = substr($source, $start, strpos($source, "\n}\n", $start) - $start);

	$guard  = strpos($body, 'if ((string) $rrd_path === \'\') {');
	$update = strpos($body, 'boost_rrdtool_function_update(');
	$delete = strpos($body, 'if ($updates_ok && cacti_sizeof($results)) {');

	expect($guard)->toBeInt()
		->and($guard)->toBeLessThan($update)
		->and(substr($body, $guard, 300))->toContain('$updates_ok = false;')
		->and(substr($body, $guard, 300))->toContain('$results    = array();')
		->and($delete)->toBeGreaterThan($guard);
});

test('a disabled Stream data source no longer resolves, as a disabled polled one does not', function () {
	$GLOBALS['boost_stream_pdo']->exec("UPDATE data_template_data SET active = '' WHERE local_data_id = 11");

	expect(boost_get_stream_rrd_metadata(array(11)))->toBe(array())
		->and(boost_get_rrd_filename_and_template(11)['rrd_path'])->toBe('');
});

test('a failed Stream lookup is a database failure, not a removed data source', function () {
	// the poller_item lookups still work, only the Stream lookup fails
	$GLOBALS['boost_stream_pdo']->exec('DROP TABLE data_input');

	expect(boost_get_stream_rrd_metadata(array(11)))->toBeFalse()
		->and(boost_prime_rrd_metadata_cache(array(11, 12)))->toBeFalse()
		->and(boost_failure_retry_destination_is_current(11, '/rra/11.rrd'))->toBeNull();
});
