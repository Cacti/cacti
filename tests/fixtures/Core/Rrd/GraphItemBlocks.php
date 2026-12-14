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

namespace CactiFixture\Rrd;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

// Started before the slices load, so the changed-line gate credits the lines this fixture runs to lib/rrd.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

$GLOBALS['config'] = array();

function html_escape($text) {
	return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function rrd_area_uses_gradient($color) {
	return false;
}

function cacti_escapeshellarg($argument) {
	return escapeshellarg($argument);
}

define('RRD_NL', " \\\n");

if (!defined('CHECKED')) {
	define('CHECKED', 'on');
}

$source = dirname(__DIR__, 4) . '/lib/rrd.php';

foreach (array('rrdtool_escape_string', 'rrdtool_escape_gprint_text') as $function) {
	cacti_fixture_source_function($source, $function, __NAMESPACE__);
}

$item   = array('graph_type_id' => GRAPH_ITEM_TYPE_AREA, 'shift' => '', 'value' => '', 'gprint_text' => '%8.2lf', 'vdef_id' => '0');
$locals = array(
	'graph_item_id'          => 1,
	'graph_item_types'       => array(GRAPH_ITEM_TYPE_AREA => 'AREA'),
	'pad_number'             => 0,
	'hardreturn'             => array(1 => ''),
	'data_source_name'       => 'a',
	'graph_item_color_code'  => '#000000FF',
	'graph_variables'        => array('text_format' => array(1 => '50% of ')),
	'graph_data_array'       => array(),
	'txt_graph_items'        => ''
);
$verdict = array();

foreach (array('AVERAGE', 'LAST', 'MAX', 'MIN') as $cf) {
	$block = cacti_fixture_source_block($source, __NAMESPACE__, '/case GRAPH_ITEM_TYPE_GPRINT_' . $cf . ':\n(\t+if \(!isset.*?)\n\n\t+break;/s', $locals + array('graph_item' => $item));

	$verdict['gprint'][] = $block['txt_graph_items'];
}

foreach (array('', '0', '300', '-300') as $value) {
	$shifted = array('shift' => CHECKED, 'value' => $value) + $item;
	$block   = cacti_fixture_source_block($source, __NAMESPACE__, '/case GRAPH_ITEM_TYPE_AREA:\n(\t+\$text_format.*?)\n\n\t+break;/s', $locals + array('graph_item' => $shifted));

	$verdict['shift'][] = strpos($block['txt_graph_items'], 'SHIFT:a:' . $value) !== false;
}

print json_encode($verdict) . "\n";
