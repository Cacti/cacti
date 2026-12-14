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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function data_source_lifecycle_probe(string $scenario): array {
	if ((getenv('PROCESS_DB_HOST') ?: (getenv('BOOST_DB_HOST') ?: '')) === '') {
		test()->markTestSkipped('no disposable MariaDB server; set PROCESS_DB_* or BOOST_DB_* to run this test.');
	}

	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/DataSourceLifecycleProbe.php', [$scenario]);
}

test('deleting data sources with their graph items finds the remote collectors without a SQL error', function () {
	$result = data_source_lifecycle_probe('delete_graph_items');

	expect($result['calls']['remote'])->toBe([[2, true]])
		->and($result['calls']['remove'])->toBe([[30, 31]])
		->and($result['items'])->toBe([
			['local_graph_id' => 0, 'task_item_id' => 100],
			['local_graph_id' => 20, 'task_item_id' => 102],
		]);
});

test('a data source moved to another data template has its items linked to that template', function () {
	$result = data_source_lifecycle_probe('change_template');

	expect($result['changed'])->toBe([
		['id' => 2473, 'local_data_template_rrd_id' => 2481, 'data_template_id' => 433, 'rrd_maximum' => '100', 'rrd_minimum' => '1', 'rrd_heartbeat' => 1200],
		['id' => 2474, 'local_data_template_rrd_id' => 999, 'data_template_id' => 318, 'rrd_maximum' => 'U', 'rrd_minimum' => '0', 'rrd_heartbeat' => 600],
	])->and($result['saved_again'][0]['rrd_minimum'])->toBe('5');
});

test('a data template item added to a template in use gets a valid name and the template defaults', function () {
	$items = data_source_lifecycle_probe('rrd_add')['items'];

	expect(array_column($items, 'data_source_name'))->toBe(['ds_1', 'ds_1', 'ds_1', 'ds_2', 'ds_2', 'ds_2'])
		->and(array_unique(array_column($items, 'rrd_maximum')))->toBe(['U'])
		->and(array_column($items, 'rrd_heartbeat'))->toBe([1200, 120, 1200, 1200, 120, 1200]);

	foreach (array_unique(array_column($items, 'data_source_name')) as $name) {
		expect(preg_match('/^[a-zA-Z0-9_]{1,19}$/', $name))->toBe(1);
	}
});

test('a single output data source writes to its graphed item, not one added to the template later', function () {
	expect(data_source_lifecycle_probe('single_output'))->toBe([
		'graphed'   => 2473,
		'ungraphed' => 2500,
		'missing'   => false,
		'mapped'    => 2510,
	]);
});

test('a data source moved to another collector is removed from its old remote collector', function () {
	expect(data_source_lifecycle_probe('change_host'))->toBe([
		'host_ids'       => [4, 4, 4],
		'remote_items'   => [33],
		'remote_sources' => [33],
		'crc'            => ['poller_replicate_data_source_cache_crc_2', 'poller_replicate_data_source_cache_crc_3'],
		'messages'       => ['poller_down_3'],
		'push_out_host'  => [[4, 30], [4, 31], [4, 32]],
	]);
});