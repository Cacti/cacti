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

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

test('an unusable font size falls back to the default for its type', function (string $type, mixed $size, string $no_legend, string $expected): void {
	$previous = $GLOBALS['config'][OPTIONS_CLI]['font_method'] ?? null;

	$GLOBALS['config'][OPTIONS_CLI]['font_method'] = 1;

	try {
		expect(rrdtool_function_set_font($type, $no_legend, [$type => ['font' => 'Arial', 'size' => $size]]))->toStartWith('--font ' . $expected . ':');
	} finally {
		$GLOBALS['config'][OPTIONS_CLI]['font_method'] = $previous;
	}
})->with([
	'title'                  => ['title', '12', '', 'TITLE:12'],
	'title, no legend'       => ['title', '12', '1', 'TITLE:8.4'],
	'empty, no legend'       => ['title', '', '1', 'TITLE:8.4'],
	'text, no legend'        => ['title', 'big', '1', 'TITLE:8.4'],
	'too small, no legend'   => ['title', '3', '1', 'TITLE:8.4'],
	'smallest, no legend'    => ['title', '5', '1', 'TITLE:3.5'],
	'axis'                   => ['axis', '9', '', 'AXIS:9'],
	'axis, empty'            => ['axis', '', '', 'AXIS:8']
]);
