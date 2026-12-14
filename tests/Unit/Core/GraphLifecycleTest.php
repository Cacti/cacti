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

function graph_lifecycle_probe(string $scenario): array {
	if ((getenv('PROCESS_DB_HOST') ?: (getenv('BOOST_DB_HOST') ?: '')) === '') {
		test()->markTestSkipped('no disposable MariaDB server; set PROCESS_DB_* or BOOST_DB_* to run this test.');
	}

	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/GraphLifecycleProbe.php', [$scenario]);
}

test('a duplicated data query graph keeps its data query graph id', function () {
	expect(graph_lifecycle_probe('duplicate')['copy'])->toBe([
		'graph_template_id'   => 5,
		'host_id'             => 1,
		'snmp_query_id'       => 16,
		'snmp_query_graph_id' => 36,
		'snmp_index'          => '1',
	]);
});
