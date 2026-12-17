<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Nth percentile and bandwidth variables on a graph. A base value of 1024 uses
 * exact binary units, and a Data Source that is drawn twice counts once.
 */

namespace GraphVariableValuesFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function number_format_i18n($number, $decimals = null) {
	return number_format($number, (int) $decimals, '.', '');
}

function nth_percentile($local_data_ids, $start, $end, $percentile = 95, $resolution = 0, $peak = false) {
	$GLOBALS['graph_variable_resolution'] = $resolution;

	return count($local_data_ids) ? ['in' => 1073741824, 'nth_percentile_sum' => 1048576] : [];
}

function bandwidth_summation($local_data_id, $start, $end, $rra_steps, $ds_steps) {
	$GLOBALS['graph_variable_reads'][] = $local_data_id;

	return ['in' => 1073741824 * $local_data_id, 'out' => 1];
}

beforeAll(function () {
	$file = dirname(__DIR__, 4) . '/lib/graph_variables.php';

	foreach (['is_graphable_item', 'variable_nth_percentile', 'variable_bandwidth_summation'] as $function) {
		\cacti_fixture_source_function($file, $function, __NAMESPACE__);
	}
});

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('graph_item_types', 'graph_variable_reads', 'graph_variable_resolution');
});

beforeEach(function () {
	$GLOBALS['graph_item_types']     = [4 => 'LINE1', 7 => 'AREA', 9 => 'GPRINT'];
	$GLOBALS['graph_variable_reads'] = [];
});

function graph_variable_items() {
	$items = [];

	foreach ([[1, 7], [1, 4], [1, 9], [2, 7]] as $item) {
		$items[] = ['local_data_id' => $item[0], 'data_template_rrd_id' => 1, 'data_source_name' => 'in', 'graph_type_id' => $item[1]];
	}

	return $items;
}

test('the Nth percentile uses the base value of the graph', function ($base_value, $power, $type, $expected) {
	$match = ['', '95', 'bytes', $power, $type, '2'];
	$graph = ['base_value' => $base_value];
	$items = graph_variable_items();

	expect((float) variable_nth_percentile($match, $graph, $items[0], $items, -300, 0, 60))->toBe($expected)
		->and($GLOBALS['graph_variable_resolution'])->toBe(60);
})->with([
	[1024, '9', 'current', 1.0],
	[1024, '6', 'current', 1024.0],
	[1024, '3', 'total', 1024.0],
	[1024, '0', 'total', 1048576.0],
	[1000, '6', 'current', 1073.74],
]);

test('the Nth percentile of a graph without items is zero', function () {
	$match = ['', '95', 'bits', '6', 'current', '2'];
	$graph = ['base_value' => 1000];
	$item  = ['local_data_id' => 0, 'data_source_name' => ''];
	$items = [];

	expect((float) variable_nth_percentile($match, $graph, $item, $items, -300, 0))->toBe(0.0);
});

test('the total bandwidth counts and reads each Data Source once', function ($base_value, $power, $expected) {
	$match = ['', $power, 'total', '2', 'now'];
	$graph = ['base_value' => $base_value];
	$items = graph_variable_items();

	expect(trim(variable_bandwidth_summation($match, $graph, $items[0], $items, -300, 0, 1, 300)))->toBe($expected)
		->and($GLOBALS['graph_variable_reads'])->toBe([1, 2]);
})->with([
	[1024, '9', '3.00'],
	[1024, 'auto', '3.00 GiB'],
	[1000, '9', '3.22'],
]);

afterEach(function () : void {
	$this->restoreGlobals();
});
