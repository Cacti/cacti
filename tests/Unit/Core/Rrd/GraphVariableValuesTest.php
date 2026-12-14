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

	return count($local_data_ids) ? array('in' => 1073741824, 'nth_percentile_sum' => 1048576) : array();
}

function bandwidth_summation($local_data_id, $start, $end, $rra_steps, $ds_steps) {
	$GLOBALS['graph_variable_reads'][] = $local_data_id;

	return array('in' => 1073741824 * $local_data_id, 'out' => 1);
}

beforeAll(function () {
	$file = dirname(__DIR__, 4) . '/lib/graph_variables.php';

	foreach (array('is_graphable_item', 'variable_nth_percentile', 'variable_bandwidth_summation') as $function) {
		\cacti_fixture_source_function($file, $function, __NAMESPACE__);
	}
});

beforeEach(function () {
	$GLOBALS['graph_item_types']     = array(4 => 'LINE1', 7 => 'AREA', 9 => 'GPRINT');
	$GLOBALS['graph_variable_reads'] = array();
});

function graph_variable_items() {
	$items = array();

	foreach (array(array(1, 7), array(1, 4), array(1, 9), array(2, 7)) as $item) {
		$items[] = array('local_data_id' => $item[0], 'data_template_rrd_id' => 1, 'data_source_name' => 'in', 'graph_type_id' => $item[1]);
	}

	return $items;
}

test('the Nth percentile uses the base value of the graph', function ($base_value, $power, $type, $expected) {
	$match = array('', '95', 'bytes', $power, $type, '2');
	$graph = array('base_value' => $base_value);
	$items = graph_variable_items();

	expect((float) variable_nth_percentile($match, $graph, $items[0], $items, -300, 0, 60))->toBe($expected)
		->and($GLOBALS['graph_variable_resolution'])->toBe(60);
})->with(array(
	array(1024, '9', 'current', 1.0),
	array(1024, '6', 'current', 1024.0),
	array(1024, '3', 'total', 1024.0),
	array(1024, '0', 'total', 1048576.0),
	array(1000, '6', 'current', 1073.74),
));

test('the Nth percentile of a graph without items is zero', function () {
	$match = array('', '95', 'bits', '6', 'current', '2');
	$graph = array('base_value' => 1000);
	$item  = array('local_data_id' => 0, 'data_source_name' => '');
	$items = array();

	expect((float) variable_nth_percentile($match, $graph, $item, $items, -300, 0))->toBe(0.0);
});

test('the total bandwidth counts and reads each Data Source once', function ($base_value, $power, $expected) {
	$match = array('', $power, 'total', '2', 'now');
	$graph = array('base_value' => $base_value);
	$items = graph_variable_items();

	expect(trim(variable_bandwidth_summation($match, $graph, $items[0], $items, -300, 0, 1, 300)))->toBe($expected)
		->and($GLOBALS['graph_variable_reads'])->toBe(array(1, 2));
})->with(array(
	array(1024, '9', '3.00'),
	array(1024, 'auto', '3.00 GiB'),
	array(1000, '9', '3.22'),
));
