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
 * Runs the unchanged External Link save block of links.php for each submitted
 * form and prints the row it would save and the errors it raised as JSON.
 */

namespace CactiExternalLinkSaveProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('MESSAGE_LEVEL_ERROR', 3);

$GLOBALS['probe_req']      = array();
$GLOBALS['probe_messages'] = array();

function isset_request_var($name) {
	return isset($GLOBALS['probe_req'][$name]);
}

function get_filter_request_var($name) {
	return $GLOBALS['probe_req'][$name] ?? '';
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function form_input_validate($value, $name, $regex, $allow_nulls, $message) {
	return $value;
}

function raise_message($id, $text = '', $level = 0) {
	$GLOBALS['probe_messages'][] = $id;
}

function __($text) {
	return $text;
}

function db_fetch_cell($sql) {
	// the highest sortorder of the existing links
	return '4';
}

$block = '/^(\t\$save\[\'id\'\] .*?\n\t\$save\[\'extendedstyle\'\] = \$extendedstyle;\n)/ms';

$result = array();

foreach (array(
	'new_url'      => array('filename' => '0', 'fileurl' => 'https://example.com/r2a?a=1&b=2'),
	'edit_url'     => array('id' => '3', 'filename' => '0', 'fileurl' => 'https://example.com/'),
	'edit_file'    => array('id' => '3', 'filename' => 'my page.php'),
	'empty_url'    => array('id' => '3', 'filename' => '0', 'fileurl' => ''),
	'not_a_url'    => array('id' => '3', 'filename' => '0', 'fileurl' => 'not a url'),
	'javascript'   => array('id' => '3', 'filename' => '0', 'fileurl' => 'javascript:alert(1)//http://x'),
) as $case => $request) {
	$GLOBALS['probe_req']      = $request + array('title' => 'Link', 'style' => 'TAB', 'refresh' => '0');
	$GLOBALS['probe_messages'] = array();
	$_SESSION                  = array();

	$vars = \cacti_fixture_source_block($root . '/links.php', __NAMESPACE__, $block);

	$result[$case] = array(
		'contentfile' => $vars['save']['contentfile'] ?? null,
		'sortorder'   => $vars['save']['sortorder'] ?? null,
		'messages'    => $GLOBALS['probe_messages'],
		'error_field' => array_keys($_SESSION['sess_error_fields'] ?? array()),
	);
}

print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
