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
 * Runs one template, data or graph form save with the real form_input_validate()
 * and prints the saves, messages and red fields it produced as JSON.
 *
 * argv: case name, JSON request variables, JSON map of SQL fragment => result.
 * Several saves end with exit, so the verdict is printed from a shutdown hook.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('MESSAGE_LEVEL_NONE', 0);
define('MESSAGE_LEVEL_INFO', 1);
define('MESSAGE_LEVEL_WARN', 2);
define('MESSAGE_LEVEL_ERROR', 3);
define('CVDEF_ITEM_TYPE_STRING', 6);

$case                  = $argv[1];
$GLOBALS['probe_req']  = json_decode($argv[2] ?? '{}', true);
$GLOBALS['probe_db']   = json_decode($argv[3] ?? '{}', true);
$GLOBALS['probe_out']  = array();
$GLOBALS['probe_calls'] = array();
$GLOBALS['config']     = array('base_path' => $root);
$_SESSION              = array('sess_user_id' => 1);

register_shutdown_function(function () {
	if (ob_get_level()) {
		ob_end_clean();
	}

	print json_encode(array(
		'calls'  => $GLOBALS['probe_calls'],
		'errors' => array_keys($_SESSION['sess_error_fields'] ?? array()),
		'out'    => $GLOBALS['probe_out'],
	), JSON_THROW_ON_ERROR);
});

function probe_call($call) {
	$GLOBALS['probe_calls'][] = $call;
}

/* ---------- general helpers ---------- */

function cacti_log($message, $output = false, $facility = '', $level = 0) {
}

function cacti_debug_backtrace($entry = '') {
}

function read_config_option($name) {
	return '';
}

function set_config_option($name, $value) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __($text, ...$args) {
	return cacti_sizeof($args) ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function array_rekey($array, $key, $key_value) {
	/* only the aggregate case reads rows it rekeys, the graph template items */
	if (empty($GLOBALS['probe_rekey'])) {
		return array();
	}

	$out = array();

	foreach ((array) $array as $row) {
		$out[$row[$key]] = is_array($key_value) ? array_intersect_key($row, array_flip($key_value)) : $row[$key_value];
	}

	return $out;
}

/* ---------- request and messages ---------- */

function isset_request_var($name) {
	return array_key_exists($name, $GLOBALS['probe_req']);
}

function isempty_request_var($name) {
	return empty($GLOBALS['probe_req'][$name]);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function get_filter_request_var($name, $filter = 0, $options = array()) {
	return $GLOBALS['probe_req'][$name] ?? '';
}

function set_request_var($name, $value) {
	$GLOBALS['probe_req'][$name] = $value;
}

function csrf_require_post() {
}

function raise_message($id, $message = '', $level = MESSAGE_LEVEL_NONE) {
	probe_call('raise_message:' . $id);
}

function raise_message_html($id, $message = '', $level = MESSAGE_LEVEL_NONE) {
	raise_message($id, $message, $level);
}

function cacti_redirect($url = '', $default = 'index.php', $status = 302) {
	probe_call('cacti_redirect:' . $url);

	exit;
}

function kill_session_var($name) {
}

/* ---------- database ---------- */

function probe_lookup($sql, $default) {
	foreach ($GLOBALS['probe_db'] as $fragment => $result) {
		if (strpos($sql, $fragment) !== false) {
			return $result;
		}
	}

	return $default;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return probe_lookup($sql, '');
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return probe_lookup($sql, array());
}

function db_fetch_row_prepared($sql, $params = array()) {
	return probe_lookup($sql, array());
}

function db_execute($sql) {
	probe_call('db_execute');

	return true;
}

function db_execute_prepared($sql, $params = array()) {
	probe_call('db_execute_prepared');

	return true;
}

function sql_save($save, $table, $key = 'id', $autoinc = true) {
	probe_call('sql_save:' . $table);
	$GLOBALS['probe_out']['saved'][$table] = $save;

	return 7;
}

function db_begin_transaction() {
	probe_call('db_begin_transaction');

	return true;
}

function db_rollback_transaction() {
	probe_call('db_rollback_transaction');
}

/* ---------- domain helpers the saves call after validation ---------- */

function get_hash_data_input($id, $type = '') {
	return 'hash';
}

function get_hash_data_template($id, $type = '') {
	return 'hash';
}

function get_hash_data_source_profile($id) {
	return 'hash';
}

function get_hash_graph_template($id, $type = '') {
	return 'hash';
}

function get_hash_gprint($id) {
	return 'hash';
}

function get_hash_data_query($id, $type = '') {
	return 'hash';
}

function get_hash_cdef($id, $type = '') {
	return 'hash';
}

function get_sequence($id, $field, $table, $where) {
	return 1;
}

function sanitize_unserialize_selected_items($items) {
	return array(1, 2);
}

function aggregate_graph_save(...$args) {
	probe_call('aggregate_graph_save');

	return 0;
}

function aggregate_sql_save(...$args) {
	probe_call('aggregate_sql_save');

	return 0;
}

function data_input_save_message($id, $type = 'input') {
	probe_call('data_input_save_message');
}

function generate_data_input_field_sequences($string, $id) {
}

function update_replication_crc($poller_id, $variable) {
}

function input_validate_input_number($value) {
}

function push_out_data_source($id) {
}

function push_out_data_source_item($id) {
}

function push_out_data_source_custom_data($id) {
}

function push_out_host($host_id, $local_data_id = 0, $data_template_id = 0) {
}

function push_out_graph($id, $push_title = true) {
}

function change_data_template($local_data_id, $data_template_id) {
}

function update_data_source_data_query_cache($local_data_id) {
}

function generate_data_source_path($local_data_id) {
}

function update_data_source_title_cache($local_data_id) {
}

function template_row_belongs_to($table, $id, $object_id, $live) {
	return true;
}

function update_poller_cache($local_data_id, $commit = false) {
}

function data_query_update_input_method($snmp_query_id, $previous, $current) {
}

/* ---------- page drawing ---------- */

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function form_start($action, $id = '') {
}

function html_start_box($title, ...$args) {
	$GLOBALS['probe_out']['header'] = $title;
}

function html_end_box(...$args) {
}

function inject_form_variables($form, $row = array()) {
	$GLOBALS['probe_out']['shown_name'] = $row['name'] ?? null;

	return $form;
}

function draw_edit_form($array) {
}

function form_hidden_box(...$args) {
}

function form_save_button(...$args) {
}

/* ---------- the production code under test ---------- */

cacti_fixture_source_function($root . '/lib/functions.php', 'form_input_validate', '');
cacti_fixture_source_function($root . '/lib/functions.php', 'is_error_message', '');
cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_path_is_within', '');
cacti_fixture_source_function($root . '/lib/functions.php', 'sanitize_search_string', '');

$sources = array(
	'aggregate'          => array('graphs.php', 'form_actions'),
	'data_input_field'   => array('data_input.php', 'form_save'),
	'data_template'      => array('data_templates.php', 'form_save'),
	'data_source'        => array('data_sources.php', 'form_save'),
	'profile'            => array('data_source_profiles.php', 'form_save'),
	'profile_rra_header' => array('data_source_profiles.php', 'item_edit'),
	'graph_rule'         => array('automation_graph_rules.php', 'automation_graph_rules_edit'),
	'graph_template'     => array('graph_templates.php', 'form_save'),
	'gprint'             => array('gprint_presets.php', 'form_save'),
	'data_query'         => array('data_queries.php', 'form_save'),
	'cdef'               => array('cdef.php', 'form_save'),
);

if ($case === 'line_width_template' || $case === 'line_width_graph') {
	/* the line width statement alone, the rest of the item save is unchanged */
	$file   = $root . ($case === 'line_width_template' ? '/graph_templates_items.php' : '/graphs_items.php');
	$locals = cacti_fixture_source_block($file, 'ProbeLineWidth', "/^(\t+\\\$save\['line_width'\]\s*= form_input_validate\([^\n]*\n)/m", array('item' => array()));

	$GLOBALS['probe_out']['line_width'] = $locals['save']['line_width'];

	exit;
}

if ($case === 'graph_item_fields' || $case === 'graph_template_item_fields') {
	foreach (array('HRULE' => 2, 'VRULE' => 3, 'LINE1' => 4, 'LINE2' => 5, 'LINE3' => 6, 'AREA' => 7, 'STACK' => 8, 'LINESTACK' => 20, 'TIC' => 30) as $type => $id) {
		define('GRAPH_ITEM_TYPE_' . $type, $id);
	}

	cacti_fixture_source_function($root . '/lib/functions.php', 'graph_item_dashes_regexp', '');
	cacti_fixture_source_function($root . '/lib/functions.php', 'graph_item_value_regexp', '');

	$file = $root . ($case === 'graph_item_fields' ? '/graphs_items.php' : '/graph_templates_items.php');
	$save = array('graph_type_id' => get_nfilter_request_var('graph_type_id'));

	/* the statements from the dashes to the hard return, without the save */
	cacti_fixture_source_block($file, 'ProbeGraphItemFields', "/^(\t+\\\$save\['dashes'\].*?\\\$save\['hard_return'\][^\n]*\n)/ms", array('item' => array(), 'save' => $save));

	exit;
}

if ($case === 'cdef_item_redirect' || $case === 'vdef_item_redirect') {
	/* the address that an item save returns to after a validation error */
	require __DIR__ . '/ProbeRedirectHeader.php';

	define('CVDEF_ITEM_TYPE_FUNCTION', 1);
	define('CVDEF_ITEM_TYPE_SPEC_DS', 4);

	$GLOBALS['cdef_item_types']               = array(1 => 'Function', 2 => 'Operator', 4 => 'Special Data Source', 5 => 'Another CDEF', 6 => 'Custom String');
	$GLOBALS['vdef_item_types']               = array(1 => 'Function', 4 => 'Special Data Source', 6 => 'Custom String');
	$GLOBALS['vdef_functions']                = array(1 => 'Maximum');
	$GLOBALS['custom_vdef_data_source_types'] = array('CURRENT_DATA_SOURCE' => 'Current Data Source');

	if ($case === 'cdef_item_redirect') {
		cacti_fixture_source_function($root . '/cdef.php', 'form_save', 'ProbeRedirect');
		\ProbeRedirect\form_save();
	} else {
		cacti_fixture_source_function($root . '/vdef.php', 'vdef_form_save', 'ProbeRedirect');
		\ProbeRedirect\vdef_form_save();
	}

	$GLOBALS['probe_out']['value'] = $_SESSION['sess_field_values']['value'] ?? null;

	exit;
}

if (isset($sources[$case])) {
	cacti_fixture_source_function($root . '/' . $sources[$case][0], $sources[$case][1], '');
}

$GLOBALS['fields_automation_graph_rules_edit1'] = array();
$GLOBALS['fields_profile_rra_edit']             = array('steps' => array());
$GLOBALS['aggregation_levels']                  = array();

if ($case === 'aggregate' || $case === 'aggregate_graph_type') {
	/* the aggregate graph types that the forms offer, as global_arrays.php lists them, and the totalling modes */
	preg_match_all("/^define\('((?:AGGREGATE_GRAPH_TYPE|AGGREGATE_TOTAL|GRAPH_ITEM_TYPE)_\w+)',\s*(\d+)\);/m", file_get_contents($root . '/include/global_constants.php'), $constants, PREG_SET_ORDER);

	foreach ($constants as $constant) {
		if (!defined($constant[1])) {
			define($constant[1], (int) $constant[2]);
		}
	}

	$locals = cacti_fixture_source_block($root . '/include/global_arrays.php', 'ProbeAggregateTypes', "/^(\\\$agg_graph_types = array\(.*?\n\);)/ms");

	$GLOBALS['agg_graph_types'] = $locals['agg_graph_types'];

	cacti_fixture_source_function($root . '/lib/api_aggregate.php', 'aggregate_validate_graph_type', '');
	cacti_fixture_source_function($root . '/lib/api_aggregate.php', 'aggregate_validate_graph_items', '');
	cacti_fixture_source_function($root . '/lib/api_aggregate.php', 'aggregate_graph_item_is_copied', '');
	cacti_fixture_source_function($root . '/lib/api_aggregate.php', 'aggregate_graph_items_draw_any', '');

	/* the graph template has a line item, which nothing posted skips */
	$GLOBALS['probe_db'] += array('FROM graph_templates_item' => array(array('id' => 1, 'sequence' => 1, 'graph_type_id' => GRAPH_ITEM_TYPE_LINE1, 'text_format' => '')));
	$GLOBALS['probe_rekey'] = true;

	/* the Skip and Total boxes are read from the posted form */
	$_POST = $GLOBALS['probe_req'];
}

if ($case === 'aggregate_graph_type') {
	/* the graph type statements of the aggregate template and aggregate graph saves */
	$template = cacti_fixture_source_block($root . '/aggregate_templates.php', 'ProbeAggregateTemplate', "/^(\t+\\\$save1\['graph_type'\][^\n]*\n)/m");
	$graph    = cacti_fixture_source_block($root . '/aggregate_graphs.php', 'ProbeAggregateGraph', "/^(\t+\\\$save\['total'\]\s.*?\n\t+if \(is_error_message\(\)\) \{\n\t+return false;\n\t+\})/ms");

	$GLOBALS['probe_out'] = array('template' => $template['save1']['graph_type'], 'graph' => $graph['save']['graph_type']);

	exit;
}

ob_start();
call_user_func($sources[$case][1]);
