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
 * A TICK item's value is its fraction of the y-axis. The column defaults to an
 * empty string and the item editor does not require it. RRDtool 1.7 rejects an
 * empty fraction field, and a float cast would draw zero-length ticks, so an
 * unset value falls back to RRDtool's documented default of 0.1.
 */

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

test('a numeric fraction is kept', function ($value, $fraction) {
	expect(rrd_graph_item_tick_fraction($value))->toBe($fraction);
})->with(array(
	'half'     => array('0.5', ':0.5'),
	'zero'     => array('0', ':0'),
	'negative' => array('-0.25', ':-0.25'),
));

test('an unset or unusable fraction uses the RRDtool default', function ($value) {
	expect(rrd_graph_item_tick_fraction($value))->toBe(':0.1');
})->with(array(
	'empty'        => array(''),
	'null'         => array(null),
	'command text' => array('0.5:DEF:x=/etc/passwd:a:AVERAGE'),
));

test('the graph command uses the checked fraction', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');
	$start  = strpos($source, "case GRAPH_ITEM_TYPE_TIC:\n\t\t\t\t\t\$_fraction");
	$case   = substr($source, $start, strpos($source, 'break;', $start) - $start);

	expect($case)->toContain("rrd_graph_item_tick_fraction(\$graph_item['value'])")
		->and($case)->not->toContain("':' . floatval(\$graph_item['value'])");
});
