<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

/*
 * rrdtool_graph_item_cf() picks the consolidation function a graph item's DEF
 * uses. The four GPRINT_* types (average, last, max, min) share one case that
 * takes the item's own function; every other type asks the data source for the
 * best function it holds. The production function runs here; the lookup of the
 * functions an RRD holds is a double.
 */

namespace RrdGprintCaseConsolidationFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

/** The RRD holds only function 9 here, so a lookup is told apart from the item's own function. */
function generate_graph_best_cf(mixed $local_data_id, mixed $requested_cf) : string {
	$GLOBALS['gprint_cf_lookups'][] = [$local_data_id, $requested_cf];

	return '9';
}

beforeAll(function () : void {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_graph_item_cf', __NAMESPACE__);
});

beforeEach(function () : void {
	$GLOBALS['gprint_cf_lookups'] = [];
});

afterEach(function () : void {
	unset($GLOBALS['gprint_cf_lookups']);
});

/** A graph item as rrdtool_function_graph() selects it. */
function gprint_cf_item(int $graphType, int $consolidationFunctionId) : array {
	return [
		'graph_type_id'             => $graphType,
		'consolidation_function_id' => $consolidationFunctionId,
		'local_data_id'             => 1,
		'data_source_name'          => 'traffic_in',
		'data_template_rrd_id'      => 7,
	];
}

test('a GPRINT_* item uses its own consolidation function without asking the data source', function (int $cf, int $type) : void {
	$last = [];

	expect(rrdtool_graph_item_cf(gprint_cf_item($type, $cf), $last))->toBe($cf)
		->and($GLOBALS['gprint_cf_lookups'])->toBe([])
		->and($last)->toBe([]);
})->with([1, 2, 3, 4, 5])->with([
	'GPRINT_AVERAGE' => [GRAPH_ITEM_TYPE_GPRINT_AVERAGE],
	'GPRINT_LAST'    => [GRAPH_ITEM_TYPE_GPRINT_LAST],
	'GPRINT_MAX'     => [GRAPH_ITEM_TYPE_GPRINT_MAX],
	'GPRINT_MIN'     => [GRAPH_ITEM_TYPE_GPRINT_MIN],
]);

test('all four GPRINT types produce identical results for the same function', function () : void {
	$last    = [];
	$results = array_map(
		fn (int $type) => rrdtool_graph_item_cf(gprint_cf_item($type, 2), $last),
		[GRAPH_ITEM_TYPE_GPRINT_AVERAGE, GRAPH_ITEM_TYPE_GPRINT_LAST, GRAPH_ITEM_TYPE_GPRINT_MAX, GRAPH_ITEM_TYPE_GPRINT_MIN]
	);

	expect($results)->toBe([2, 2, 2, 2]);
});

test('a line takes the function the data source holds and remembers it for a GPRINT', function () : void {
	$last = [];

	expect(rrdtool_graph_item_cf(gprint_cf_item(GRAPH_ITEM_TYPE_LINE1, 2), $last))->toBe('9')
		->and($GLOBALS['gprint_cf_lookups'])->toBe([[1, 2]])
		->and($last)->toBe(['traffic_in' => [7 => '9']]);
});

test('a plain GPRINT follows the function of the item drawn before it', function () : void {
	$last = ['traffic_in' => [7 => '3']];

	expect(rrdtool_graph_item_cf(gprint_cf_item(GRAPH_ITEM_TYPE_GPRINT, 2), $last))->toBe('3')
		->and($GLOBALS['gprint_cf_lookups'])->toBe([]);
});

test('a plain GPRINT with nothing drawn before it asks the data source', function () : void {
	$last = [];

	expect(rrdtool_graph_item_cf(gprint_cf_item(GRAPH_ITEM_TYPE_GPRINT, 2), $last))->toBe('9')
		->and($GLOBALS['gprint_cf_lookups'])->toBe([[1, 2]]);
});
