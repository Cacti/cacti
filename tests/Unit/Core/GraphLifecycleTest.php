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

test('changing the device of a graph moves its data sources through the data source API', function () {
	$result = graph_lifecycle_probe('change_device');

	expect($result['missing_query'])->toBeFalse()
		->and($result['calls_after_missing'])->toBe([])
		->and($result['moved'])->toBeTrue()
		->and($result['host_id'])->toBe(2)
		->and($result['calls']['change_host'])->toBe([[[30, 31], 2]])
		->and($result['calls']['title'])->toBe([20]);
});

test('converting a graph to a template removes its aggregate and report memberships', function () {
	$result = graph_lifecycle_probe('to_template');

	expect($result['calls']['disassociate'])->toBe([[854, [40]]])
		->and($result['reports_items'])->toBe([41])
		->and($result['graph_local'])->toBe(0);
});

test('a graph template change does not log its expected item mismatch as a warning', function () {
	$result = graph_lifecycle_probe('retemplate');

	expect($result['items'])->toBe([3, 4, 5])
		->and($result['changed'])->toHaveCount(1)
		->and($result['changed'][0]['message'])->not->toContain('WARNING')
		->and($result['changed'][0]['level'])->toBe(POLLER_VERBOSITY_DEBUG)
		->and($result['repaired'])->toBe([['message' => 'WARNING: Graph Item Issue for Graph: 50, Template: 6, Items: 4/3', 'level' => '']])
		->and($result['repaired_items'])->toBe(3);
});
