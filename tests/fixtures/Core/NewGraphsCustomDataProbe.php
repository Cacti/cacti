<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in html_graph_custom_data() of lib/html_graph.php for a New Graphs
 * request naming a graph template, and prints the fields it drew, the field sections it
 * asked for and the PHP warnings it raised as JSON.
 *
 *   php NewGraphsCustomDataProbe.php <graph_template_id>
 */

namespace NewGraphsCustomDataProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root        = dirname(__DIR__, 3);
$template_id = (int) ($argv[1] ?? 0);

/* the one graph template this install has */
$GLOBALS['templates'] = array(5 => 'Probe Template');
$GLOBALS['probe']     = array('sections' => array(), 'warnings' => array());

set_error_handler(static function ($errno, $message) {
	$GLOBALS['probe']['warnings'][] = $message;

	return true;
});

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}

function html_escape($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function input_validate_input_number($value) {
}

function graph_template_has_override($graph_template_id) {
	return false;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return $GLOBALS['templates'][$params[0]] ?? false;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return array();
}

function db_fetch_row_prepared($sql, $params = array()) {
	return isset($GLOBALS['templates'][$params[0]]) ? array('graph_template_name' => $GLOBALS['templates'][$params[0]], 'graph_template_id' => $params[0]) : array();
}

function draw_nontemplated_fields_graph($graph_template_id, $values, $field_name_format, $header, $alternate_colors = true, $include_hidden_fields = true, $snmp_query_graph_id = 0) {
	$GLOBALS['probe']['sections'][] = $header;

	return 0;
}

function draw_nontemplated_fields_graph_item($graph_template_id, $local_graph_id, $field_name_format, $header, $alternate_colors = true, $locked = false) {
	$GLOBALS['probe']['sections'][] = $header;

	return 0;
}

cacti_fixture_source_function($root . '/lib/html_graph.php', 'html_graph_custom_data', __NAMESPACE__);

$fields = html_graph_custom_data(1, 1, 0, 'cg', $template_id, array($template_id => true));

print json_encode(array('fields' => $fields) + $GLOBALS['probe']);
