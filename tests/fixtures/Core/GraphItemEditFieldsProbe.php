<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in block of item_edit() in graphs_items.php that builds the graph item
 * fields, for a theme, the autocomplete setting and a graph id, and prints each field's
 * method and value and the PHP warnings as JSON.
 *
 *   php GraphItemEditFieldsProbe.php <theme> <autocomplete_enabled> <local_graph_id>
 */

namespace GraphItemEditFieldsProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$GLOBALS['probe_theme']        = $argv[1];
$GLOBALS['probe_autocomplete'] = $argv[2];
$_REQUEST                      = array('local_graph_id' => $argv[3], 'host_id' => '0', 'data_template_id' => '0');
$GLOBALS['warnings']           = array();

set_error_handler(static function ($errno, $message) {
	$GLOBALS['warnings'][] = $message;

	return true;
});

function __($text, ...$args) {
	return $text;
}

function get_selected_theme() {
	return $GLOBALS['probe_theme'];
}

function read_config_option($name, $force = false) {
	return $name == 'autocomplete_enabled' ? $GLOBALS['probe_autocomplete'] : '';
}

function isempty_request_var($name) {
	return empty($_REQUEST[$name]);
}

function get_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
	return (int) ($_REQUEST[$name] ?? 0);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 'Probe DS (traffic_in)';
}

$struct_graph_item = array(
	'task_item_id' => array('method' => 'drop_sql', 'sql' => 'SELECT 1', 'default' => '0'),
	'color_id'     => array('method' => 'drop_color'),
	'text_format'  => array('method' => 'textbox'),
);

$template_item = array('id' => 7, 'task_item_id' => 12, 'color_id' => 3, 'text_format' => 'In');
$sql_where     = '';

$vars = cacti_fixture_source_block($root . '/graphs_items.php', __NAMESPACE__,
	"/^(\t\/\* by default, select the LAST DS chosen to make everyone's lives easier \*\/\n.*?\n\t\\\$form_array = array\(\);\n\n\tforeach \(\\\$struct_graph_item as .*?\n\t\}\n)/ms",
	array('struct_graph_item' => $struct_graph_item, 'template_item' => $template_item, 'sql_where' => $sql_where));

$fields = array();

foreach ($vars['form_array'] as $name => $field) {
	$fields[$name] = array('method' => $field['method'], 'value' => $field['value'] ?? null);
}

print json_encode(array('fields' => $fields, 'warnings' => $GLOBALS['warnings']));
