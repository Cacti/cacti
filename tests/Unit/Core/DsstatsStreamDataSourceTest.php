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
 * Stream data sources are written to Boost by a Stream receiver and never
 * have poller items, so get_rrdfile_names() must still hand them to DSStats.
 * Other data sources without poller items stay excluded.
 */

namespace DsstatsStreamDataSourceFixture;

$root = dirname(__DIR__, 3);
require_once $root . '/tests/Helpers/SourceSlice.php';

function dsstats_stream_statement($sql) {
	return $GLOBALS['dsstats_stream_pdo']->query(str_replace('""', "''", $sql));
}

function db_fetch_assoc($sql) {
	return dsstats_stream_statement($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_cell($sql) {
	$row = dsstats_stream_statement($sql)->fetch(\PDO::FETCH_NUM);

	return $row === false ? false : $row[0];
}

beforeEach(function () use ($root) {
	if (!function_exists(__NAMESPACE__ . '\\get_rrdfile_names')) {
		\cacti_fixture_source_function($root . '/lib/dsstats.php', 'get_rrdfile_names', __NAMESPACE__);
	}

	$pdo = new \PDO('sqlite::memory:');
	$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

	$pdo->exec('CREATE TABLE data_template_data (local_data_id INTEGER, data_source_path TEXT, rrd_num INTEGER, data_input_id INTEGER)');
	$pdo->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, type_id INTEGER)');
	$pdo->exec('CREATE TABLE poller_item (local_data_id INTEGER, rrd_name TEXT)');

	$pdo->prepare('INSERT INTO data_input (id, type_id) VALUES (1, ?), (2, ?), (3, ?)')->execute([DATA_INPUT_TYPE_SCRIPT, DATA_INPUT_TYPE_STREAM, DATA_INPUT_TYPE_STREAM_QUERY]);

	// 1 is polled, 2 and 3 are Stream data sources, 4 is not polled
	$insert = $pdo->prepare('INSERT INTO data_template_data (local_data_id, data_source_path, rrd_num, data_input_id) VALUES (?, ?, 1, ?)');

	foreach (array(1 => 1, 2 => 2, 3 => 3, 4 => 1) as $id => $data_input_id) {
		$insert->execute([$id, "<path_rra>/$id.rrd", $data_input_id]);
	}

	$pdo->exec("INSERT INTO poller_item (local_data_id, rrd_name) VALUES (1, 'value')");

	$GLOBALS['dsstats_stream_pdo'] = $pdo;
});

function dsstats_stream_ids($rows) {
	$ids = array_map(function ($row) {
		return (int) $row['local_data_id'];
	}, $rows);

	sort($ids);

	return $ids;
}

test('a single worker includes Stream data sources without poller items', function () {
	expect(dsstats_stream_ids(get_rrdfile_names(1, 1)))->toBe(array(1, 2, 3));
});

test('parallel workers include Stream data sources without poller items', function () {
	$rows = array_merge(get_rrdfile_names(1, 2), get_rrdfile_names(2, 2));

	expect(dsstats_stream_ids($rows))->toBe(array(1, 2, 3));
});
