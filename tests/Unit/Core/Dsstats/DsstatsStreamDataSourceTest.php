<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Stream data sources are written to Boost by a Stream receiver and never
 * have poller items, so get_rrdfile_names() must still hand them to DSStats.
 * Other data sources without poller items stay excluded.
 */

require_once dirname(__DIR__, 3) . '/Helpers/DsstatsTestDatabase.php';

beforeEach(function (): void {
	$this->pdo = dsstats_test_connect();

	$this->pdo->exec('INSERT INTO data_input (id, type_id) VALUES (1, ' . DATA_INPUT_TYPE_SCRIPT . '), (2, ' . DATA_INPUT_TYPE_STREAM . '), (3, ' . DATA_INPUT_TYPE_STREAM_QUERY . ')');

	// 1 is polled, 2 and 3 are Stream data sources, 4 is not polled
	foreach ([1 => 1, 2 => 2, 3 => 3, 4 => 1] as $id => $data_input_id) {
		$this->pdo->exec("INSERT INTO data_template_data (local_data_id, data_source_path, data_input_id) VALUES ($id, '<path_rra>/$id.rrd', $data_input_id)");
		$this->pdo->exec("INSERT INTO data_template_rrd (local_data_id, data_source_name) VALUES ($id, 'value')");
	}

	$this->pdo->exec("INSERT INTO poller_item (local_data_id, rrd_name) VALUES (1, 'value')");

	// get_rrdfile_names() keeps worker slices for the process. Every
	// worker test must see the same steps and source counts.
	$this->pdo->exec('UPDATE data_template_data SET rrd_step = 300 WHERE local_data_id IN (1, 3)');
	$this->pdo->exec('UPDATE data_template_data SET rrd_step = 60 WHERE local_data_id = 2');
	$this->pdo->exec("INSERT INTO data_template_rrd (local_data_id, data_source_name) VALUES (2, 'other')");
	$this->pdo->exec('UPDATE poller_item SET rrd_step = 30, rrd_num = 9 WHERE local_data_id = 1');
});

afterEach(function (): void {
	dsstats_test_restore();
});

test('a single worker includes Stream data sources without poller items', function (): void {
	$ids = array_map(function ($row) {
		return (int) $row['local_data_id'];
	}, get_rrdfile_names(1, 1));

	sort($ids);

	expect($ids)->toBe([1, 2, 3]);
});

test('the step and data source count come from the data source, not its poller items', function (): void {
	foreach ([1, 2] as $threads) {
		$rows = [];

		for ($thread = 1; $thread <= $threads; $thread++) {
			foreach (get_rrdfile_names($thread, $threads) as $row) {
				$rows[(int) $row['local_data_id']] = [(int) $row['rrd_step'], (int) $row['dsses']];
			}
		}

		ksort($rows);

		expect($rows)->toBe([1 => [300, 1], 2 => [60, 2], 3 => [300, 1]]);
	}
});

test('parallel workers include Stream data sources without poller items', function (): void {
	$ids = [];

	for ($thread = 1; $thread <= 2; $thread++) {
		foreach (get_rrdfile_names($thread, 2) as $row) {
			$ids[] = (int) $row['local_data_id'];
		}
	}

	sort($ids);

	expect($ids)->toBe([1, 2, 3]);
});
