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

namespace CactiFixture\RealtimeImageFormat;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

// Started before the block loads, so the changed-line gate credits the lines this fixture runs to graph_realtime.php.
require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['request'] = array();

function isset_request_var($name) {
	return isset($GLOBALS['request'][$name]);
}

function get_nfilter_request_var($name) {
	return $GLOBALS['request'][$name];
}

function get_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

function db_fetch_cell_prepared($sql, $params) {
	/* the graph itself is stored as SVG */
	return '3';
}

$source  = dirname(__DIR__, 3) . '/graph_realtime.php';
$verdict = array();

foreach (array('png', 'svg', 'gif', null) as $format) {
	$GLOBALS['request'] = array('local_graph_id' => 1);

	if ($format !== null) {
		$GLOBALS['request']['image_format'] = $format;
	}

	$block = cacti_fixture_source_block($source, __NAMESPACE__, '/\t(\/\/ Determine the graph type of the output\n.*?\$graph_data_array\[\'image_format\'\] = \$gtype;)/s', array('graph_data_array' => array()));

	$verdict[$format === null ? 'stored' : $format] = $block['graph_data_array']['image_format'];
}

print json_encode($verdict) . "\n";
