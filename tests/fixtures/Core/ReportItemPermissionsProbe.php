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
 * Runs the unchanged report item code of lib/html_reports.php for a user who
 * may view graph 7, device 2, graph template 3 and tree 4, but not graph 1,
 * device 65, graph template 9 or tree 1.
 *
 *   save    - reports_form_save() for a report item with the "request"
 *   list    - display_reports_items() for the items in "items"
 *   choices - the Device, Graph Template and Graph fields of the item form,
 *             for the "theme"
 *   keep    - the tree and branch lists of the item form for the saved "item"
 *   reload  - the branch list that replaces the one in the item form when the
 *             user picks the tree "tree_id"
 *
 *   php ReportItemPermissionsProbe.php '{"mode":"...", ...}'
 */

namespace CactiReportItemPermissionsProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require $root . '/include/global_constants.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array('scenario' => $scenario, 'saved' => null, 'messages' => array());

$_SESSION = array('sess_user_id' => 5);

$GLOBALS['fixture'] = array(
	'graph'          => array(1 => 'Local Linux Machine - Polling Time', 7 => 'valma01 - Polling Time'),
	'device'         => array(2 => 'valma01', 65 => 'ascender'),
	'graph_template' => array(3 => 'Polling Time', 9 => 'Secret Template'),
	'tree'           => array(1 => 'Default Tree', 4 => 'r3p_tree'),
	'allowed'        => array('graph' => array(7), 'device' => array(2), 'graph_template' => array(3), 'tree' => array(4)),
	/* branch => tree; the user sees branches 5 and 10, branch 10 is in another tree */
	'branches'       => array(5 => 4, 6 => 4, 7 => 1, 10 => 2),
	'visible'        => array(5, 10),
);

function is_tree_item_allowed($id) {
	return in_array((int) $id, $GLOBALS['fixture']['visible'], true);
}

function fixture_allowed($type, $id) {
	return in_array((int) $id, $GLOBALS['fixture']['allowed'][$type], true);
}

function is_graph_allowed($id) {
	return fixture_allowed('graph', $id);
}

function is_device_allowed($id) {
	return fixture_allowed('device', $id);
}

function is_graph_template_allowed($id) {
	return fixture_allowed('graph_template', $id);
}

function is_tree_allowed($id) {
	return fixture_allowed('tree', $id);
}

function get_allowed_devices() {
	return array(array('id' => 2, 'description' => 'valma01'));
}

function get_allowed_graph_templates() {
	return array(array('id' => 3, 'name' => 'Polling Time'));
}

function get_allowed_graphs() {
	return array(array('local_graph_id' => 7, 'title_cache' => 'valma01 - Polling Time'));
}

function get_allowed_branches($sql_where = '') {
	$branches = array('gt.id=4' => array(array('id' => 5, 'name' => 'Branch')), '' => array(array('id' => 5, 'name' => 'Branch'), array('id' => 10, 'name' => 'Other Branch')));

	if (preg_match('/^gt\.id=(\d+) AND gti\.id=(\d+)$/', $sql_where, $match)) {
		$offered = ($GLOBALS['probe']['scenario']['offered'] ?? array()) === array((int) $match[1], (int) $match[2]);

		return $offered ? array(array('id' => (int) $match[2], 'name' => 'Empty Branch')) : array();
	}

	return $branches[$sql_where] ?? array();
}

function get_selected_theme() {
	return $GLOBALS['probe']['scenario']['theme'] ?? 'modern';
}

function read_config_option($name) {
	return '';
}

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	if (strpos($sql, 'FROM graph_tree_items') !== false) {
		return $GLOBALS['fixture']['branches'][(int) $params[0]] ?? false;
	}

	/* every tree of the fixture is published; tests/Unit/Security/Reports/ReportItemUnpublishedTreeTest.php covers the others */
	if (strpos($sql, 'SELECT enabled') !== false) {
		return isset($GLOBALS['fixture']['tree'][(int) $params[0]]) ? 'on' : false;
	}

	$tables = array('graph_templates_graph' => 'graph', 'host' => 'device', 'graph_templates' => 'graph_template', 'graph_tree' => 'tree');

	if (preg_match('/FROM (\w+)/', $sql, $match) && isset($tables[$match[1]])) {
		return $GLOBALS['fixture'][$tables[$match[1]]][(int) $params[0]] ?? false;
	}

	return strpos($sql, 'cformat') !== false ? '' : 1;
}

function db_fetch_row_prepared($sql, $params = array()) {
	if (!isset($GLOBALS['fixture']['branches'][(int) $params[0]])) {
		return array();
	}

	return array('id' => $params[0], 'host_id' => $params[0] == 6 ? 65 : 0, 'title' => $params[0] == 5 ? 'Branch' : 'Secret Branch ' . $params[0]);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['probe']['scenario']['items'] ?? array();
}

function csrf_require_post() {
}

function isset_request_var($name) {
	return isset($GLOBALS['probe']['scenario']['request'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['probe']['scenario']['request'][$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['scenario']['request'][$name] ?? $default;
}

function get_request_var($name, $default = '') {
	return get_nfilter_request_var($name, $default);
}

function get_filter_request_var($name) {
	return get_nfilter_request_var($name);
}

function cacti_authorize_resource($user_id, $id, $type) {
	return true;
}

function sql_save($save, $table) {
	$GLOBALS['probe']['saved'] = $save;

	return 11;
}

function reports_item_resequence($report_id) {
}

function get_reports_page() {
	return 'reports_user.php';
}

function header($header) {
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['probe']['messages'][] = $id;
}

function html_header($columns, $last = 1) {
}

function form_alternate_row($id = '', $light = false) {
}

foreach (array('form_input_validate', 'is_error_message') as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

foreach (array('reports_item_object_allowed', 'reports_item_object_name', 'reports_item_branch_exists', 'reports_item_branch_allowed') as $function) {
	\cacti_fixture_source_function($root . '/lib/html_reports.php', $function, __NAMESPACE__);
}

$result = null;

ob_start();

register_shutdown_function(static function () use (&$result) : void {
	$output = (string) ob_get_clean();

	print json_encode(array(
		'result'   => $result ?? $output,
		'saved'    => $GLOBALS['probe']['saved'],
		'messages' => $GLOBALS['probe']['messages'],
		'errors'   => array_values($_SESSION['sess_error_fields'] ?? array()),
	), JSON_THROW_ON_ERROR);
});

switch ($scenario['mode']) {
	case 'save':
		\cacti_fixture_source_function($root . '/lib/html_reports.php', 'reports_form_save', __NAMESPACE__);

		reports_form_save();

		break;
	case 'list':
		\cacti_fixture_source_function($root . '/lib/html_reports.php', 'display_reports_items', __NAMESPACE__);

		$GLOBALS['item_types']      = array(REPORTS_ITEM_GRAPH => 'Graph', REPORTS_ITEM_HOST => 'Device', REPORTS_ITEM_TREE => 'Tree');
		$GLOBALS['alignment']       = array(REPORTS_ALIGN_LEFT => 'Left');
		$GLOBALS['graph_timespans'] = array(GT_LAST_DAY => 'Last Day');

		display_reports_items(3);

		break;
	case 'choices':
		/* the Site choices are covered by PermissionDisclosureTest */
		function reports_item_sites($site_id = 0) {
			return array(-1 => 'Any', 0 => 'None');
		}

		$vars = \cacti_fixture_source_block($root . '/lib/html_reports.php', __NAMESPACE__,
			'/^(\t\/\* the classic theme lists every choice.*?^\t\$fields_reports_item_edit = array\(\n.*?^\t\);\n)/ms',
			array(
				'report_item'                => array('host_id' => -1, 'graph_template_id' => -1, 'local_graph_id' => 0),
				'item_types'                 => array(),
				'trees'                      => array(),
				'branches'                   => array(),
				'graph_timespans'            => array(),
				'alignment'                  => array(),
				'host_description'           => '',
				'graph_template_description' => '',
				'title_cache'                => '',
			));

		$result = array();

		foreach (array('host_id', 'graph_template_id', 'local_graph_id') as $field) {
			$result[$field] = $vars['fields_reports_item_edit'][$field]['sql'];
		}

		break;
	case 'keep':
		$vars = \cacti_fixture_source_block($root . '/lib/html_reports.php', __NAMESPACE__,
			'/^(\t\/\* keep a saved tree or branch.*?^\t\}\n)/ms',
			array('report_item' => $scenario['item'], 'trees' => array(4 => 'r3p_tree'), 'branches' => array(5 => 'Branch')));

		$result = array($vars['trees'], $vars['branches']);

		break;
	case 'reload':
		\cacti_fixture_source_function($root . '/lib/functions.php', 'array_rekey', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/lib/html_reports.php', 'reports_get_branch_select', __NAMESPACE__);

		$result = reports_get_branch_select($scenario['tree_id']);

		break;
	case 'prefill':
		$vars = \cacti_fixture_source_block($root . '/lib/html_reports.php', __NAMESPACE__,
			'/^(\t\/\/ Initialize for AutoComplete Values from existing Report Item\n.*?\$title_cache = __\(\'None\'\);\n\t\}\n)/ms',
			array('report_item' => $scenario['item']));

		$result = array($vars['host_description'], $vars['graph_template_description'], $vars['title_cache']);

		break;
}