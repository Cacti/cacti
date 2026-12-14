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
