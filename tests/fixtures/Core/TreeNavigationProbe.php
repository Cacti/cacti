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
 * Runs the unchanged grow_dhtml_trees() of lib/html_tree.php with the given
 * user settings and tree permissions, and prints the page output.
 *
 *   php TreeNavigationProbe.php '{"settings":{...},"allowed":[...],"request":{...}}'
 */

namespace CactiTreeNavigationProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$GLOBALS['probe'] = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

/* grow_dhtml_trees() includes lib/data_query.php, which this probe does not need */
$library = sys_get_temp_dir() . '/cacti-tree-navigation-' . getmypid();
mkdir($library);
file_put_contents($library . '/data_query.php', '<?php ');

$GLOBALS['config'] = array('library_path' => $library);

\cacti_fixture_source_function($root . '/lib/html_tree.php', 'grow_dhtml_trees', __NAMESPACE__);

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function __($text) {
	return $text;
}

function html_validate_tree_vars() {
}

function read_user_setting($name, $default = false) {
	return $GLOBALS['probe']['settings'][$name] ?? $default;
}

function is_tree_allowed($tree_id) {
	return in_array((int) $tree_id, $GLOBALS['probe']['allowed'] ?? array(), true);
}

function isset_request_var($name) {
	return isset($GLOBALS['probe']['request'][$name]);
}

function get_tree_path() {
	return array('tree_anchor-2_anchor');
}

function create_dhtml_tree() {
	return array('tree');
}

function api_plugin_hook_function($name, $data = '') {
	return $data;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

/* the tree lookups grow_dhtml_trees() made before the Default Tree was used */
function db_fetch_row_prepared($sql, $params = array()) {
	return array('policy_trees' => 1);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 1;
}

function db_fetch_cell($sql) {
	return 1;
}

$_SESSION = array('sess_user_id' => 7);

ob_start();

grow_dhtml_trees();

$output = ob_get_clean();

unlink($library . '/data_query.php');
rmdir($library);

preg_match('/var nodes = [^;]*;(?:if \(localStorage[^\n]*\})?/', $output, $match);

print json_encode(array('nodes' => $match[0] ?? ''));
