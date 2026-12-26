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
 * Renders the Automation matching Devices, Graphs and Tree items lists with
 * canned rows and prints the sort header urls, Graph Template cells and form
 * closes each produced as JSON.
 *
 * With argv[1] = 'invalid' the rule's items end in AND, and it prints the
 * HTML and the SQL each list produced, with each build of the rule's filter. With argv[1] = 'tree_fields' it renders
 * the Tree item list for a header field that is empty, valid or unknown, and
 * prints the SQL and the messages each produced.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('MAX_DISPLAY_PAGES', 5);
define('POLLER_VERBOSITY_HIGH', 4);
define('POLLER_VERBOSITY_DEBUG', 5);
define('MESSAGE_LEVEL_ERROR', 3);
define('TREE_ITEM_TYPE_GRAPH', 1);
define('TREE_ITEM_TYPE_HOST', 3);
define('AUTOMATION_RULE_TYPE_TREE_MATCH', 3);
define('AUTOMATION_RULE_TYPE_GRAPH_ACTION', 2);
define('AUTOMATION_OPER_NULL', 0);
define('AUTOMATION_OPER_AND', 1);
define('AUTOMATION_OPER_OR', 2);
define('AUTOMATION_OPER_LEFT_BRACKET', 3);
define('AUTOMATION_OPER_RIGHT_BRACKET', 4);

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

$GLOBALS['probe_req']   = array();
$GLOBALS['probe_seen']  = array('sort_urls' => array(), 'cells' => array(), 'form_end' => 0);
$GLOBALS['item_rows']   = array(10 => '10');

function __($text, ...$args) {
	return $text;
}

function __esc($text, ...$args) {
	return htmlspecialchars($text, ENT_QUOTES);
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function html_escape_request_var($name) {
	return html_escape(get_request_var($name));
}

function filter_value($value, $filter, $href = '') {
	return html_escape($value);
}

function title_trim($text, $length) {
	return $text;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = '', $level = '') {
	if ($environ === 'AUTOM8') {
		$GLOBALS['probe_messages'][] = $message;
	}
}

function raise_message(...$args) {
	$GLOBALS['probe_messages'][] = $args[0];
}

function read_config_option($name) {
	return ($name == 'num_rows_table' ? 10 : 80);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function set_request_var($name, $value) {
	$GLOBALS['probe_req'][$name] = $value;
}

function unset_request_var($name) {
	unset($GLOBALS['probe_req'][$name]);
}

function isset_request_var($name) {
	return isset($GLOBALS['probe_req'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['probe_req'][$name]);
}

function validate_store_request_vars($filters, $prefix) {
	foreach ($filters as $name => $filter) {
		if (!isset($GLOBALS['probe_req'][$name]) && isset($filter['default'])) {
			$GLOBALS['probe_req'][$name] = $filter['default'];
		}
	}
}

function db_qstr($value) {
	return "'" . addslashes($value) . "'";
}

function db_fetch_cell($sql, $col = '', $log = true) {
	$GLOBALS['probe_sql'][] = $sql;

	return 2;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return TREE_ITEM_TYPE_HOST;
}

function db_fetch_assoc($sql, $log = true) {
	$GLOBALS['probe_sql'][] = $sql;

	return $GLOBALS['probe_rows'];
}

/* the rule's items, as automation_rule_valid() reads them */
function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['probe_rule_items'];
}

function array_rekey($array, $key, $value) {
	return array();
}

function build_matching_objects_filter($rule_id, $rule_type) {
	$GLOBALS['probe_sql'][] = 'build_matching_objects_filter';

	return '1 = 1';
}

function cacti_validate_sort_column($column, $allowed, $default) {
	return in_array($column, $allowed, true) ? $column : $default;
}

function get_order_string() {
	return 'ORDER BY title_cache ASC';
}

function get_allowed_devices() {
	return array();
}

function get_allowed_graph_templates(...$args) {
	return array();
}

function get_colored_device_status($disabled, $status) {
	return 'Up';
}

function automation_function_with_pid($function) {
	return $function;
}

function automation_string_replace($search, $replace, $source) {
	return array($source);
}

function api_automation_column_exists($column, $tables) {
	return $column === 'ht.name';
}

function html_nav_bar(...$args) {
	return '';
}

function html_header_sort($display_text, $sort_column, $sort_direction, $form, $url) {
	$GLOBALS['probe_seen']['sort_urls'][] = $url;
}

function html_start_box(...$args) {
}

function html_end_box(...$args) {
}

function form_hidden_box(...$args) {
}

function form_alternate_row(...$args) {
}

function form_end_row() {
}

function form_selectable_cell($contents, $id, $width = '', $class = '') {
	$GLOBALS['probe_seen']['cells'][] = $contents;
}

function form_end() {
	$GLOBALS['probe_seen']['form_end']++;
}

foreach (array('display_matching_hosts', 'display_matching_graphs', 'display_matching_trees', 'automation_rule_valid',
	'automation_rule_items_valid', 'display_invalid_rule_items') as $function) {
	cacti_fixture_source_function($root . '/lib/api_automation.php', $function, '');
}

cacti_fixture_source_function($root . '/lib/html_utility.php', 'html_limit_offset', '');

$GLOBALS['probe_rule_items'] = array(array('operation' => AUTOMATION_OPER_NULL, 'field' => 'h.hostname'));
$GLOBALS['probe_messages']   = array();
$GLOBALS['probe_sql']        = array();

$mode   = $argv[1] ?? 'lists';
$result = array();

if ($mode === 'invalid') {
	$GLOBALS['probe_rule_items'][] = array('operation' => AUTOMATION_OPER_AND, 'field' => '');
	$GLOBALS['probe_rows']         = array();

	$lists = array(
		'hosts'  => fn () => display_matching_hosts(array('id' => 4), 1, 'automation_graph_rules.php?action=edit&id=4'),
		'graphs' => fn () => display_matching_graphs(array('id' => 5), 3, 'automation_tree_rules.php?action=edit&id=5'),
		'trees'  => fn () => display_matching_trees(6, 4, array('field' => 'ht.name', 'search_pattern' => '', 'replace_pattern' => ''), 'automation_tree_rules.php?action=item_edit&id=6'),
	);

	foreach ($lists as $name => $render) {
		$GLOBALS['probe_sql'] = array();
		$GLOBALS['probe_req'] = array();

		ob_start();
		$render();
		$html = ob_get_clean();

		/* only the list after the filter form */
		$result[$name] = array('html' => substr($html, strrpos($html, '</table>')), 'sql' => $GLOBALS['probe_sql']);
	}

	$result['messages'] = $GLOBALS['probe_messages'];

	print json_encode($result);
	exit;
}

if ($mode === 'tree_fields') {
	$GLOBALS['probe_rows'] = array();

	foreach (array('empty' => '', 'valid' => 'ht.name', 'unknown' => 'h.nonexistent') as $name => $field) {
		$GLOBALS['probe_sql']      = array();
		$GLOBALS['probe_messages'] = array();
		$GLOBALS['probe_req']      = array();

		ob_start();
		display_matching_trees(6, 4, array('field' => $field, 'search_pattern' => '', 'replace_pattern' => ''), 'automation_tree_rules.php?action=item_edit&id=6');
		ob_end_clean();

		$result[$name] = array('sql' => end($GLOBALS['probe_sql']), 'messages' => $GLOBALS['probe_messages']);
	}

	print json_encode($result);
	exit;
}

ob_start();

$GLOBALS['probe_req']  = array('paged' => '2');
$GLOBALS['probe_rows'] = array(
	array('host_id' => 1, 'hostname' => 'h1', 'description' => 'd1', 'disabled' => '', 'status' => 3, 'host_template_name' => 'Linux'),
);
display_matching_hosts(array('id' => 4), 1, 'automation_graph_rules.php?action=edit&id=4');
$result['hosts'] = $GLOBALS['probe_seen'];

$GLOBALS['probe_seen']  = array('sort_urls' => array(), 'cells' => array(), 'form_end' => 0);
$GLOBALS['probe_req']   = array('page' => '3');
$GLOBALS['probe_rows']  = array(
	array('host_id' => 1, 'hostname' => 'h1', 'description' => 'd1', 'disabled' => '', 'status' => 3, 'host_template_name' => 'Linux',
		'id' => 9, 'local_graph_id' => 9, 'height' => 1, 'width' => 1, 'title_cache' => 't', 'name' => 'In & Out'),
	array('host_id' => 1, 'hostname' => 'h1', 'description' => 'd1', 'disabled' => '', 'status' => 3, 'host_template_name' => 'Linux',
		'id' => 10, 'local_graph_id' => 10, 'height' => 1, 'width' => 1, 'title_cache' => 't', 'name' => ''),
);
display_matching_graphs(array('id' => 5), 2, 'automation_graph_rules.php?action=edit&id=5');
$result['graphs'] = $GLOBALS['probe_seen'];

$GLOBALS['probe_seen'] = array('sort_urls' => array(), 'cells' => array(), 'form_end' => 0);
$GLOBALS['probe_req']  = array('page' => '1');
$GLOBALS['probe_rows'] = array(
	array('host_id' => 1, 'hostname' => 'h1', 'description' => 'd1', 'disabled' => '', 'status' => 3, 'host_template_name' => 'Linux', 'source' => 'Linux'),
);
display_matching_trees(6, 3, array('field' => 'ht.name', 'search_pattern' => '', 'replace_pattern' => ''), 'automation_tree_rules.php?action=item_edit&id=6');
$result['trees'] = $GLOBALS['probe_seen'];

ob_end_clean();

print json_encode($result);
