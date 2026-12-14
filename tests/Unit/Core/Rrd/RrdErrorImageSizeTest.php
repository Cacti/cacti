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

if (!defined('CACTI_CLI')) {
	define('CACTI_CLI', true);
}

if (!function_exists('__')) {
	function __() {
		$args   = func_get_args();
		$format = array_shift($args);

		return $args ? vsprintf($format, $args) : $format;
	}
}

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

beforeEach(function () {
	$this->config = $GLOBALS['config'];
	$this->dejavu = $GLOBALS['dejavu_paths'] ?? array();

	$GLOBALS['config']['base_path']       = dirname(__DIR__, 4);
	$GLOBALS['config']['cacti_server_os'] = 'unix';
	$GLOBALS['dejavu_paths']              = array();

	$GLOBALS['config']['config_options_array']['selected_theme'] = 'modern';
});

afterEach(function () {
	$GLOBALS['config']       = $this->config;
	$GLOBALS['dejavu_paths'] = $this->dejavu;
});

test('the error image has the requested size, or its own when that cannot be drawn', function ($width, $height, $size) {
	$image = getimagesizefromstring(rrdtool_create_error_image('ERROR: sample', $width, $height));

	expect(array($image[0], $image[1]))->toBe($size);
})->with(array(
	'requested'   => array('300', '100', array(300, 100)),
	'scaled'      => array(212.5, 62.5, array(212, 62)),
	'default'     => array('', '', array(450, 200)),
	'zero'        => array('0', '0', array(450, 200)),
	'negative'    => array('-5', '100', array(450, 200)),
	'not numeric' => array('wide', '100', array(450, 200)),
	'too large'   => array('1000000', '1000000', array(450, 200))
));

test('a file error is shown without control characters', function () {
	expect(rrdtool_parse_error("ERROR: opening '/missing/a.rrd': No such file or directory"))->not->toMatch('/[\x00-\x09\x0b-\x1f]/');
});
