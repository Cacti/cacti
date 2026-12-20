<?php

// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

/* A graph item with no data source has a NULL data_source_name, data_template_rrd_id and
 * local_data_id. PHP 8.5 deprecates NULL as an array key, so lib/rrd.php has to look those
 * items up under an empty key, which is the key PHP always gave them. */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/** Run the real lib/rrd.php functions in their own process, with fake settings and database rows. */
function nullDataSourceOffsetResults() : array {
	static $results = null;

	return $results ??= cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/NullDataSourceOffset.php');
}

test('graph items without a data source use no NULL array key', function (): void {
	expect(nullDataSourceOffsetResults()['offsets'])->toBe([]);
});

test('a GPRINT follows the CF of the drawn item that has no data source', function (): void {
	$results = nullDataSourceOffsetResults();

	expect($results['line_cf'])->toBe(3)
		->and($results['gprint_cf'])->toBe(3)
		->and($results['other_cf'])->toBe(4)
		->and($results['remembered'])->toBe(['' => ['' => 3]]);
});

test('an export names the columns of items without a data source as before', function (): void {
	expect(nullDataSourceOffsetResults()['export'])->toBe([
		"DEF:a='RRD':'value':AVERAGE:step=1",
		"DEF:b='RRD':'value':AVERAGE:step=1",
		"DEF:c='RRD':'value':AVERAGE:step=1",
		"XPORT:'a':col1",
		"XPORT:'b':col2",
		"XPORT:'c':col3",
		"XPORT:'':col4",
		"XPORT:'':col5",
		"XPORT:'':col6",
		"XPORT:'':col7",
		"XPORT:'':col8",
		'',
	]);
});

test('a graph without a legend draws items without a data source as before', function (): void {
	expect(nullDataSourceOffsetResults()['no_legend'])->toBe([
		"DEF:a='RRD':'value':AVERAGE:step=1",
		"DEF:b='RRD':'value':AVERAGE:step=1",
		"DEF:c='RRD':'value':AVERAGE:step=1",
		"AREA:a:'Value (AVERAGE)'",
		"AREA:b:'Value (AVERAGE)':STACK",
		"LINE1:c:'Value (AVERAGE)'",
		"LINE2::''",
		"AREA::''",
		"AREA::'':STACK",
		"LINE1::''",
		'',
		"LINE1::''",
		"LINE1::'':STACK",
	]);
});
