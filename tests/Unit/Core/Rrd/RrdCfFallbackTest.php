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
 * Tests for the consolidation function an item of a graph is drawn with.
 *
 * The first loop of rrdtool_function_graph() picks a consolidation function for
 * each item, remembers it as 'cf_reference' and writes a DEF for it. The second
 * loop builds the CDEF, VDEF and item lines, which name a DEF by data source and
 * consolidation function. An RRDfile without the requested function only draws
 * when both loops agree, so the second loop has to end on a function that has a
 * DEF.
 */

namespace RrdCfFallbackTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

const RRD_SOURCE = __DIR__ . '/../../../../lib/rrd.php';

function generate_graph_best_cf($local_data_id, $requested_cf, $ds_step = 60) {
	$available = $GLOBALS['rrd_cf_available'];

	return in_array($requested_cf, $available, true) ? $requested_cf : $available[0];
}

\cacti_fixture_source_function(RRD_SOURCE, 'rrdtool_graph_item_cf', __NAMESPACE__);

/**
 * Run the items through the function selection of both loops.
 *
 * @param array $available The consolidation functions of the RRDfile
 * @param array $items     The graph item type and requested function of each item
 *
 * @return array The functions that have a DEF and the function each item ends on
 */
function graph_item_functions(array $available, array $items) {
	$GLOBALS['rrd_cf_available'] = $available;

	$last_graph_cf = array();
	$cf_ds_cache   = array();
	$graph_items   = array();

	foreach ($items as $item) {
		$item = array(
			'graph_type_id'              => $item[0],
			'consolidation_function_id'  => $item[1],
			'local_data_id'              => 5,
			'data_template_rrd_id'       => 9,
			'data_source_name'           => 'traffic_in',
			'local_data_template_rrd_id' => 3,
		);

		$item['cf_reference'] = rrdtool_graph_item_cf($item, 300, $last_graph_cf);

		$cf_ds_cache[9][$item['cf_reference']] = '0';

		$graph_items[] = $item;
	}

	$selected = array();

	foreach ($graph_items as $item) {
		$result = \cacti_fixture_source_block(
			RRD_SOURCE,
			__NAMESPACE__,
			'#(/\* hack around RRDtool behavior in first RRA \*/.*?)/\* \+{23} GRAPH ITEMS: CDEF START#s',
			array('graph_item' => $item, 'dtr_id' => 9, 'cf_ds_cache' => $cf_ds_cache, 'rra_seconds' => 300)
		);

		$selected[] = $result['cf_id'];
	}

	return array('defs' => array_keys($cf_ds_cache[9]), 'selected' => $selected);
}

test('every item ends on a consolidation function that has a DEF', function (array $available, array $items, array $expected) {
	$result = graph_item_functions($available, $items);

	expect($result['selected'])->toBe($expected);

	foreach ($result['selected'] as $cf_id) {
		expect($result['defs'])->toContain($cf_id);
	}
})->with(array(
	'the requested function exists' => array(array(1, 3), array(array(GRAPH_ITEM_TYPE_AREA, 1), array(GRAPH_ITEM_TYPE_LINE1, 3)), array(1, 3)),
	'LAST is missing, AVERAGE is drawn' => array(array(1, 3), array(array(GRAPH_ITEM_TYPE_AREA, 4)), array(1)),
	'AVERAGE and LAST are missing, MAX is drawn' => array(array(3), array(array(GRAPH_ITEM_TYPE_AREA, 1), array(GRAPH_ITEM_TYPE_LINE1, 4)), array(3, 3)),
	'only MIN exists' => array(array(2), array(array(GRAPH_ITEM_TYPE_AREA, 1)), array(2)),
	'a legend value follows the line before it' => array(array(1, 3), array(array(GRAPH_ITEM_TYPE_LINE1, 3), array(GRAPH_ITEM_TYPE_GPRINT, 1)), array(3, 3)),
	'a legend value names its own function' => array(array(1, 3), array(array(GRAPH_ITEM_TYPE_LINE1, 1), array(GRAPH_ITEM_TYPE_GPRINT_MAX, 3)), array(1, 3)),
));

test('an item without a data source falls back to AVERAGE', function () {
	$result = \cacti_fixture_source_block(
		RRD_SOURCE,
		__NAMESPACE__,
		'#(/\* hack around RRDtool behavior in first RRA \*/.*?)/\* \+{23} GRAPH ITEMS: CDEF START#s',
		array('graph_item' => array('local_data_id' => 0, 'consolidation_function_id' => 4), 'dtr_id' => '', 'cf_ds_cache' => array(), 'rra_seconds' => 300)
	);

	expect($result['cf_id'])->toBe(1);
});

test('the first loop writes a DEF for the function it remembers', function () {
	$source = file_get_contents(RRD_SOURCE);

	expect($source)->toContain("\$graph_items[\$key]['cf_reference'] = \$graph_cf")
		->and($source)->toContain('$cf_ds_cache[$dtr_id][$graph_cf] = "$i";');
});
