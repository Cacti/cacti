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

require_once dirname(__DIR__, 4) . '/lib/rrd.php';
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('only a Unit Grid Value that RRDtool accepts is a valid y-grid', function ($value, $valid) {
	expect(rrdtool_y_grid_is_valid($value))->toBe($valid);
})->with(array(
	'step and factor'  => array('10:1', true),
	'decimal step'     => array('0.5:2', true),
	'none'             => array('none', true),
	'zero'             => array('0', false),
	'step only'        => array('10', false),
	'zero step'        => array('0:1', false),
	'zero factor'      => array('10:0', false),
	'negative step'    => array('-1:1', false),
	'decimal factor'   => array('10:1.5', false),
	'three parts'      => array('1:2:3', false),
	'text'             => array('a:b', false),
	'empty'            => array('', false)
));

test('graph options leave out a y-grid that RRDtool refuses and keep a valid one', function () {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/YGridOptions.php');

	expect($result['y_grid'])->toBe(array('0' => 0, '10:1' => 2, '' => 0, 'none' => 2, '10:0' => 0, ' 10:1' => 2));
});

test('graph options pass the trimmed Unit Grid Value to RRDtool', function () {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/YGridOptions.php');

	expect($result['y_grid_argument'][' 10:1'])->toBe("'10:1'");
});

test('graph options keep a negative Unit Exponent Value', function () {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/YGridOptions.php');

	expect($result['units_exponent'])->toBe(array('3' => 2, '-6' => 2, '' => 0, 'k' => 0));
});
