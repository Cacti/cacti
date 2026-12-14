<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The RRD Cleaner rescan stores each RRA file name as a bound value. A line of
 * the remote storage listing is split from the right, so a comma in the path
 * stays with the path, and the numeric fields are cast.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('the rescan stores the RRA file name unchanged in both branches', function () {
	$scan = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdCleanerInventory.php');

	expect($scan['local']['listed'])->toContain("host's file.rrd")
		->and($scan['proxy'])->toContain('a,b.rrd', "it's.rrd");
});

test('the proxy listing rejects malformed records', function () {
	$scan = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdCleanerInventory.php');

	expect($scan['proxy'])->toHaveCount(3);
});
