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
 * Runs one save, move or remove handler of a template, graph or data source page
 * against an SQLite copy of the tables that hold both template and live rows, and
 * of the tables whose rows belong to one parent, and prints what the handler
 * changed as JSON.
 *
 * argv: page, handler, JSON request variables.
 *
 * Rows 1 and 2 belong to templates 1 and 2. Rows 11 and 12 belong to graph and
 * data source 11 and 12, which use template 1. In the parent tables rows 1 and 2
 * belong to parents 1 and 2, match rule item 3 is a tree rule item of rule 1, and
 * color template item 3 is a second item of color template 1.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$request  = json_decode($argv[3], true);
$messages = array();
$saved    = array();
$created  = array();
$moved    = array();
$_SESSION = array();

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST                     = $request;

require $root . '/include/global_constants.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

foreach (array('graph_templates_graph' => 'local_graph_id, graph_template_id', 'graph_templates_item' => 'local_graph_id, graph_template_id', 'data_template_data' => 'local_data_id, data_template_id', 'data_template_rrd' => 'local_data_id, data_template_id') as $table => $owner) {
	$pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, " . str_replace(',', ' INTEGER,', $owner) . ' INTEGER,
		graph_type_id INTEGER DEFAULT 1, task_item_id INTEGER DEFAULT 0, local_graph_template_item_id INTEGER DEFAULT 0, local_data_template_rrd_id INTEGER DEFAULT 0, data_source_name TEXT, title TEXT)');
	$pdo->exec("INSERT INTO $table (id, $owner) VALUES (1, 0, 1), (2, 0, 2), (11, 11, 1), (12, 12, 1)");
}

/* graph and data source 11 use no template, 12 uses template 1 */
foreach (array('graph_local' => 'graph_template_id', 'data_local' => 'data_template_id') as $table => $template) {
	$pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, $template INTEGER, snmp_query_id INTEGER DEFAULT 0)");
	$pdo->exec("INSERT INTO $table (id, $template) VALUES (11, 0), (12, 1)");
}

$pdo->exec('CREATE TABLE data_template (id INTEGER PRIMARY KEY)');
$pdo->exec('INSERT INTO data_template VALUES (1), (2)');

foreach (array('color_template_items' => 'color_template_id', 'snmp_query_graph' => 'snmp_query_id', 'automation_graph_rule_items' => 'rule_id',
	'automation_match_rule_items' => 'rule_id', 'automation_tree_rule_items' => 'rule_id', 'graph_template_input' => 'graph_template_id',
	'cdef_items' => 'cdef_id', 'vdef_items' => 'vdef_id', 'data_source_profiles_rra' => 'data_source_profile_id', 'automation_snmp_items' => 'snmp_id',
	'snmp_query_graph_sv' => 'snmp_query_graph_id', 'snmp_query_graph_rrd_sv' => 'snmp_query_graph_id', 'data_input_fields' => 'data_input_id') as $table => $parent) {
	$key = $table === 'color_template_items' ? 'color_template_item_id' : 'id';

	$pdo->exec("CREATE TABLE $table ($key INTEGER PRIMARY KEY, $parent INTEGER, sequence INTEGER, input_output TEXT DEFAULT 'out', data_name TEXT, rule_type INTEGER DEFAULT " . AUTOMATION_RULE_TYPE_GRAPH_MATCH . ')');
	$pdo->exec("INSERT INTO $table ($key, $parent, sequence) VALUES (1, 1, 1), (2, 2, 2)");
}

$pdo->exec('INSERT INTO automation_match_rule_items (id, rule_id, rule_type) VALUES (3, 1, ' . AUTOMATION_RULE_TYPE_TREE_MATCH . ')');
$pdo->exec('INSERT INTO color_template_items (color_template_item_id, color_template_id, sequence) VALUES (3, 1, 3)');

register_shutdown_function(function () {
	global $messages, $saved, $created, $moved, $pdo;

	$gone = array();

	foreach (probe_rows() as $table => $left) {
		foreach (array_diff($GLOBALS['rows'][$table], $left) as $id) {
			$gone[] = $table . ':' . $id;
		}
	}

	print json_encode(array('messages' => $messages, 'saved' => $saved, 'created' => $created, 'moved' => $moved, 'gone' => $gone), JSON_THROW_ON_ERROR);
});

/* ---------- request and messages ---------- */

function isset_request_var($name) {
	return array_key_exists($name, $GLOBALS['request']);
}

function isempty_request_var($name) {
	return empty($GLOBALS['request'][$name]);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['request'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return get_request_var($name, $default);
}

function form_snmp_secret_value($field_name, $table, $record_id) {
	return (string) get_nfilter_request_var($field_name);
}

function get_filter_request_var($name, $filter = 0, $options = array()) {
	return get_request_var($name);
}

function set_request_var($name, $value) {
	$GLOBALS['request'][$name] = $value;
}

function csrf_require_post() {
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['messages'][] = $id;
}

/* the graph and data source saves check permissions since #10065; the probe user may change every one */
function graph_management_require_allowed($local_graph_id, $host_id = 0) {
}

function data_source_require_authorized($local_data_id, $host_id = 0) {
}

function is_error_message() {
	return false;
}

function form_input_validate($value, $name, $regexp, $allow_nulls, $message = 3) {
	return $value;
}

function __($text, ...$args) {
	return $text;
}

/* the data source pages check permissions since #10065; the probe user may see every data source */
function data_source_authorized($local_data_id) {
	return true;
}

/* the graph edit pages and saves check the graph too; the probe user may see every graph */
function graph_access_check($local_graph_id) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

/* ---------- database ---------- */

function probe_query($sql, $params) {
	$statement = $GLOBALS['pdo']->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function probe_rows() {
	$rows = array();

	foreach (array_keys($GLOBALS['tracked']) as $table) {
		$key          = $table === 'color_template_items' ? 'color_template_item_id' : 'id';
		$rows[$table] = $GLOBALS['pdo']->query("SELECT $key FROM $table")->fetchAll(PDO::FETCH_COLUMN);
	}

	return $rows;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	/* the lookups of other tables do not decide which row is changed */
	return preg_match('/FROM (' . implode('|', array_keys($GLOBALS['tracked'])) . '|graph_local|data_local)\b/', $sql) ? probe_query($sql, $params)->fetchColumn() : 0;
}

function db_fetch_row_prepared($sql, $params = array()) {
	$row = probe_query($sql, $params)->fetch(PDO::FETCH_ASSOC);

	return $row === false ? array() : $row;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return preg_match('/^SELECT id\s+FROM data_template_rrd\b/', $sql) ? probe_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC) : array();
}

function db_execute_prepared($sql, $params = array()) {
	if (preg_match('/^DELETE\s+FROM (' . implode('|', array_keys($GLOBALS['tracked'])) . ')\b/', $sql)) {
		probe_query($sql, $params);
	} elseif (preg_match('/^UPDATE (color_template_items|cdef_items|vdef_items|automation_snmp_items)\b/', $sql, $match)) {
		$changed = probe_query($sql, $params)->rowCount();

		if ($changed > 0) {
			$GLOBALS['moved'][] = (int) (preg_match('/AND color_template_item_id = \?$/', $sql) ? $params[2] : $params[1]);
		}
	} elseif (preg_match('/^INSERT INTO data_template_rrd\b/', $sql)) {
		$GLOBALS['created'][] = 'data_template_rrd:' . $params[0] . ':0';
	}

	return true;
}

function sql_save($save, $table, $key = 'id') {
	if ($save[$key] > 0 && isset($GLOBALS['tracked'][$table])) {
		$GLOBALS['saved'][] = $table . ':' . $save[$key];
	} elseif (preg_match('/^(graph|data)_template(s_graph|s_item|_data|_rrd)$/', $table, $match)) {
		$live = $match[1] === 'graph' ? 'local_graph_id' : 'local_data_id';

		$GLOBALS['created'][] = $table . ':' . (isset($save[$live]) ? $save[$live] : 0) . ':' . $save[$match[1] . '_template_id'];
	}

	return $save[$key] > 0 ? $save[$key] : 99;
}

/* ---------- helpers the handlers call ---------- */

function get_graph_group($id) {
	return array($id => true);
}

function get_graph_parent($id, $direction) {
	return 5;
}

function move_graph_group($id, $group, $target, $direction) {
	$GLOBALS['moved'][] = $id;
}

function move_item_down($table, $id, $group) {
	$GLOBALS['moved'][] = $id;
}

function move_item_up($table, $id, $group) {
	$GLOBALS['moved'][] = $id;
}

function data_input_save_message($id, $type) {
	raise_message(1);
}

function html_escape_request_var($name) {
	return get_request_var($name);
}

function api_data_query_errors($id, $post) {
	return false;
}

function cacti_automation_is_sensitive_host_field($field) {
	return false;
}

foreach (array('get_hash_cdef', 'get_hash_vdef', 'db_fetch_insert_id', 'get_hash_graph_template', 'get_hash_data_query', 'get_next_sequence', 'push_out_graph', 'update_graph_title_cache', 'parse_validate_graph_template_id',
	'db_column_exists', 'db_begin_transaction', 'db_commit_transaction', 'db_rollback_transaction', 'get_hash_data_template', 'get_sequence', 'set_config_option', 'push_out_host', 'push_out_data_source',
	'push_out_data_source_item', 'push_out_data_source_custom_data', 'update_data_source_data_query_cache', 'generate_data_source_path', 'change_data_template',
	'update_data_source_title_cache', 'update_poller_cache', 'resequence_graphs_simple', 'cacti_log', 'array_rekey', 'input_validate_input_number', 'push_out_graph_input', 'change_graph_template',
	'get_hash_data_input', 'update_replication_crc') as $function) {
	eval('function ' . $function . '(...$args) { return 1; }');
}

$tracked           = array_fill_keys(array('graph_templates_graph', 'graph_templates_item', 'data_template_data', 'data_template_rrd', 'color_template_items', 'snmp_query_graph',
	'automation_graph_rule_items', 'automation_match_rule_items', 'automation_tree_rule_items', 'graph_template_input', 'cdef_items', 'vdef_items', 'data_source_profiles_rra', 'automation_snmp_items',
	'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv', 'data_input_fields'), true);
$rows              = probe_rows();
$graph_item_types  = array(1 => 'COMMENT');
$graph_color_alpha = array('FF' => '100%');
$vdef_item_types   = array(1 => 'Function');
$vdef_functions    = array(1 => 'MAXIMUM');

/* the tests also have to run, and fail, on a tree without these helpers */
foreach (array('template_row_belongs_to' => 'lib/template.php', 'build_where_from_array' => 'lib/functions.php', 'item_belongs_to_parent' => 'lib/functions.php',
	'graph_item_dashes_regexp' => 'lib/functions.php', 'graph_item_value_regexp' => 'lib/functions.php',
	'automation_rule_item_belongs_to' => 'lib/api_automation.php', 'data_query_suggested_value_belongs_to' => 'data_queries.php') as $function => $file) {
	if (strpos(file_get_contents($root . '/' . $file), 'function ' . $function . '(') !== false) {
		cacti_fixture_source_function($root . '/' . $file, $function, '');
	}
}

cacti_fixture_source_function($root . '/lib/graph_template_input.php', 'graph_template_input_column_is_allowed', '');
cacti_fixture_source_function($root . '/lib/graph_template_input.php', 'graph_template_input_relationships_are_valid', '');
cacti_fixture_source_function($root . '/' . $argv[1], $argv[2], '');

$argv[2]();
