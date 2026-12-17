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
 * data_query_remove() in data_queries.php deletes a data query and the rows
 * that belong to it.  The suggested values of its graph template
 * associations (snmp_query_graph_sv and snmp_query_graph_rrd_sv) must go
 * with it, or they are left behind as orphans.
 *
 * tests/Fixtures/Core/DataQueryRemove.php runs the real function in a child
 * process against a sqlite-backed FakeMySQLPDO and checks every table.
 */

test('removing a data query removes its suggested values and keeps other data queries', function () {
	$fixture = dirname(__DIR__, 4) . '/tests/Fixtures/Core/DataQueryRemove.php';

	$output = [];
	$status = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output))
		->and($output)->toContain('Data query remove passed');
});
