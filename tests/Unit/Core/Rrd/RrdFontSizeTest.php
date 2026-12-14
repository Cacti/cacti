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

beforeEach(function () {
	$this->saved = $GLOBALS['config'];

	$GLOBALS['config']['cacti_server_os'] = 'unix';

	$GLOBALS['config']['config_options_array']['font_method'] = 1;
});

afterEach(function () {
	$GLOBALS['config'] = $this->saved;
});

test('an unusable font size falls back to the default for its type', function ($type, $size, $no_legend, $expected) {
	expect(rrdtool_function_set_font($type, $no_legend, array($type => array('font' => 'Arial', 'size' => $size))))->toStartWith('--font ' . $expected . ':');
})->with(array(
	'title'                => array('title', '12', '', 'TITLE:12'),
	'title, no legend'     => array('title', '12', '1', 'TITLE:8.4'),
	'empty, no legend'     => array('title', '', '1', 'TITLE:8.4'),
	'text, no legend'      => array('title', 'big', '1', 'TITLE:8.4'),
	'too small, no legend' => array('title', '3', '1', 'TITLE:8.4'),
	'smallest, no legend'  => array('title', '5', '1', 'TITLE:3.5'),
	'axis'                 => array('axis', '9', '', 'AXIS:9'),
	'axis, empty'          => array('axis', '', '', 'AXIS:8')
));
