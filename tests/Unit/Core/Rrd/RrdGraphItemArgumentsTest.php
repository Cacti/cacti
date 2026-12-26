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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function rrd_graph_item_regions() : array {
	static $result = null;

	return $result ??= cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/GraphItemRegions.php');
}

test('a legend name is escaped when the graph has no legend', function (): void {
	expect(rrd_graph_item_regions()['legend'])->toBe("AREA:a#000000FF:'In\\: 5 &amp; up'");
});

test('a stacked area and the line types escape a legend name and record it for an export', function (): void {
	expect(rrd_graph_item_regions()['drawn'])->toBe([
		'stack'     => ["AREA:a#000000FF:'In\\: 5 &amp; up':STACK", ['legend' => ['In 5 amp up' => '#000000FF']]],
		'line'      => ["LINE2:a#000000FF:'In\\: 5 &amp; up'", ['legend' => ['In 5 amp up' => '#000000FF']]],
		'linestack' => ["LINE2:a#000000FF:'In\\: 5 &amp; up':STACK", ['legend' => ['In 5 amp up' => '#000000FF']]]
	]);
});

test('a shifted item without a numeric shift is drawn unshifted', function (): void {
	expect(rrd_graph_item_regions()['shift'])->toBe(['.' => false, '0.' => false, '300.' => true, '-300.' => true]);
});

test('a percent sign in GPRINT text does not add a second conversion', function (): void {
	expect(rrd_graph_item_regions()['gprint'])->toBe([
		"GPRINT:a:AVERAGE:'50%% of %8.2lf' ",
		"GPRINT:a:LAST:'50%% of %8.2lf' ",
		"GPRINT:a:MAX:'50%% of %8.2lf' ",
		"GPRINT:a:MIN:'50%% of %8.2lf' "
	]);
});

test('a VDEF item without a data source reads an unknown value', function (): void {
	expect(rrd_graph_item_regions()['vdef_none'])->toBe(['nodatae,MAXIMUM', "CDEF:nodatae=a,POP,UNKN \\\n"]);
});

test('least squares variables use the DEF of their own item', function (): void {
	expect(rrd_graph_item_regions()['lsl'])->toBe([
		'SLOPE'    => ['vdefdslope', "VDEF:vdefdslope=d,LSLSLOPE \\\n"],
		'INT'      => ['vdefdint', "VDEF:vdefdint=d,LSLINT \\\n"],
		'CORREL'   => ['vdefdcorrel', "VDEF:vdefdcorrel=d,LSLCORREL \\\n"],
		'FUNCTION' => ['d,POP,COUNT,vdefdslope,*,vdefdint,+', "VDEF:vdefdslope=d,LSLSLOPE \\\nVDEF:vdefdint=d,LSLINT \\\n"]
	]);
});

test('a CDEF can combine least squares variables', function (): void {
	expect(rrd_graph_item_regions()['lsl_pair'])->toBe('vdefaslope,COUNT,*,vdefaint,+');
});

test('a MAX line does not reuse the CDEF or VDEF of a Max average GPRINT', function (): void {
	expect(rrd_graph_item_regions()['peak'])->toBe([
		'line_average' => ['a', 'a'],
		'gprint_max'   => ['a', 'a'],
		'line_max'     => ['b', 'b'],
		'gprint_peak'  => ['b', 'b']
	]);
});
