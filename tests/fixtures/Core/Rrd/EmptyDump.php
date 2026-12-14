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

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

// Started before the slices load, so the changed-line gate credits the lines this fixture runs to lib/rrd.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

function rrd_init() {
	return false;
}

function cacti_rrdtool_valid_path($path) {
	return true;
}

function rrdtool_execute_path_command(...$args) {
	return '';
}

function __($text, ...$args) {
	return $text;
}

$verdict = array();

foreach (array('rrd_rra_delete' => array(array('x.rrd'), array(), false), 'rrd_rra_clone' => array(array('x.rrd'), 'MAX', array(), false)) as $function => $args) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', $function, '');

	$verdict[$function] = array_keys($function(...$args));
}

print json_encode($verdict) . "\n";
