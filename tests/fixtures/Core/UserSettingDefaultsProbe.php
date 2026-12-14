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
 * Runs the unchanged read_user_setting() of lib/functions.php, with the user
 * setting definitions taken unchanged from include/global_settings.php, and
 * the graph functions that use those settings. Only the database is faked:
 * the user's stored settings come from the scenario.
 *
 *   php UserSettingDefaultsProbe.php '{"mode":"preview","stored":{...},"config":{...}}'
 */

namespace CactiUserSettingDefaultsProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$GLOBALS['probe'] = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

foreach (array('read_user_setting', 'read_default_user_setting') as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

foreach (array('html_graph_validate_preview_request_vars', 'html_graph_validate_page_size', 'html_graph_validate_columns') as $function) {
	\cacti_fixture_source_function($root . '/lib/html_graph.php', $function, __NAMESPACE__);
}

foreach (array('html_graph_pagination', 'html_graph_normalize_filters') as $function) {
	\cacti_fixture_source_function($root . '/lib/html_utility.php', $function, __NAMESPACE__);
}

function get_request_var($name) {
	return $GLOBALS['probe']['filters'][$name]['default'];
}

function set_request_var($name, $value) {
}

function __($text) {
	return $text;
}

/* the Cacti filters lib/html_utility.php defines */
define('FILTER_VALIDATE_IS_REGEX', 99999);
define('FILTER_VALIDATE_IS_NUMERIC_ARRAY', 99998);
define('FILTER_VALIDATE_IS_NUMERIC_LIST', 99997);

function read_config_option($name) {
	return $GLOBALS['probe']['config'][$name] ?? '';
}

function read_user_group_setting($name, $user_id) {
	return false;
}

function db_table_exists($table) {
	return true;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return isset($GLOBALS['probe']['stored'][$params[0]]) ? array('value' => $GLOBALS['probe']['stored'][$params[0]]) : array();
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function validate_store_request_vars($filters, $session_prefix = '') {
	$GLOBALS['probe']['filters'] = $filters;
}

/* returns the unchanged $settings_user definition of a field from include/global_settings.php */
function settings_user_field($source, $name) {
	global $graphs_per_page, $dateformats, $datechar;

	$start = strpos($source, "\t\t'$name' => array(", strpos($source, '$settings_user = array('));
	$open  = strpos($source, '(', $start);
	$depth = 0;

	for ($offset = $open; $offset < strlen($source); $offset++) {
		if ($source[$offset] == '(') {
			$depth++;
		} elseif ($source[$offset] == ')' && --$depth == 0) {
			return eval('namespace ' . __NAMESPACE__ . '; return array' . substr($source, $open, $offset - $open + 1) . ';'); // NOSONAR: evaluates a literal read from a Cacti source file, not input
		}
	}
}

$settings = file_get_contents($root . '/include/global_settings.php');

$GLOBALS['graphs_per_page'] = array(4 => 4, 6 => 6, 8 => 8, 10 => 10, 14 => 14, 20 => 20, 24 => 24, 30 => 30);
$GLOBALS['dateformats']     = array();
$GLOBALS['datechar']        = array();
$GLOBALS['settings_user']   = array('general' => array());

foreach (array('preview_graphs_per_page', 'num_columns', 'thumbnail_sections', 'min_tree_width', 'max_tree_width', 'allow_graph_dates_in_future', 'default_date_format', 'default_datechar') as $field) {
	$GLOBALS['settings_user']['general'][$field] = settings_user_field($settings, $field);
}

$_SESSION = array('sess_user_id' => 7);

switch ($GLOBALS['probe']['mode']) {
	case 'preview':
		html_graph_validate_preview_request_vars();

		$filters = $GLOBALS['probe']['filters'];

		$result = array('graphs' => $filters['graphs']['default'], 'thumbnails' => $filters['thumbnails']['default']);

		break;
	case 'read':
		$result = array();

		foreach ($GLOBALS['probe']['names'] as $name) {
			$result[$name] = read_user_setting($name);
		}

		break;
	case 'future':
		/* the value of the hidden #future input that include/js/jquery.zoom.js reads */
		$result = array();

		foreach (array('lib/html_graph.php', 'lib/html_tree.php') as $file) {
			preg_match("/<input id='future' type='hidden' value='<\?php print (.*?);\?>'>/", file_get_contents($root . '/' . $file), $match);

			$result[$file] = eval('namespace ' . __NAMESPACE__ . '; return ' . $match[1] . ';'); // NOSONAR: evaluates an expression read from a Cacti source file, not input
		}

		break;
}

print json_encode($result);
