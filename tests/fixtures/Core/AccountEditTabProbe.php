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
 * Runs the unchanged tab selection of user_edit() in user_admin.php or
 * group_edit() in user_group_admin.php, with the tab last viewed kept in the
 * session, and prints the tab the page then shows.
 *
 *   php AccountEditTabProbe.php '{"page":"user|group","id":"","last_tab":"settings"}'
 */

namespace CactiAccountEditTabProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['request'] = array('id' => $scenario['id']);

function load_current_session_value($name, $session, $default) {
	$GLOBALS['request'][$name] = $GLOBALS['request'][$name] ?? $GLOBALS['probe_last_tab'];
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['request'][$name] ?? $default;
}

function isempty_request_var($name) {
	return empty($GLOBALS['request'][$name]);
}

function set_request_var($name, $value) {
	$GLOBALS['request'][$name] = $value;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

$GLOBALS['probe_last_tab'] = $scenario['last_tab'];

$pages = array('user' => array('user_admin.php', 'sess_user_admin_tab'), 'group' => array('user_group_admin.php', 'sess_ugroup_tab'));
$page  = $pages[$scenario['page']];

/* an existing group, or none for a new one */
$group = !empty($scenario['id']) ? array('id' => $scenario['id']) : array();

$vars = \cacti_fixture_source_block($root . '/' . $page[0], __NAMESPACE__,
	'/^(\s*load_current_session_value\(\'tab\', \'' . $page[1] . '\', \'general\'\);\n.*?^\tif \(isempty_request_var\(\'id\'\)(?: \|\| !cacti_sizeof\(\$group\))?\) \{\n.*?^\t\}\n)/ms', array('group' => $group));

print json_encode(array('current_tab' => $vars['current_tab'], 'tab' => $GLOBALS['request']['tab']), JSON_THROW_ON_ERROR);
