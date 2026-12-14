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

require_once dirname(__DIR__, 4) . '/tests/Helpers/IsolatedProbe.php';

beforeAll(function () {
	$GLOBALS['rrd_create_items'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdCreateItemsProbe.php');
});

test('a graphed data source creates its rrd from the graphed items only', function () {
	expect($GLOBALS['rrd_create_items']['10'])->toContain('DS:load_1min:GAUGE:600:0:U')
		->not->toContain('load_spare');
});

test('a templated data source no graph uses yet still creates its rrd with every item', function () {
	expect($GLOBALS['rrd_create_items']['11'])->toContain('DS:load_1min:GAUGE:600:0:U');
});

test('a data source without a data template keeps every item', function () {
	expect($GLOBALS['rrd_create_items']['12'])->toContain('DS:value:GAUGE:600:0:U');
});

test('a data source without items is refused instead of creating an rrd with no data source', function () {
	expect($GLOBALS['rrd_create_items']['13'])->toBeFalse()
		->and($GLOBALS['rrd_create_items']['log'])->toBe(['ERROR: There are no Data Source items for local_data_id: 13.']);
});
