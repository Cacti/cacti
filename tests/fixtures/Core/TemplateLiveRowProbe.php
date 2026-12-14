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
 * prints what the handler changed as JSON.
 *
 * argv: page, handler, JSON request variables.
 *
 * Rows 1 and 2 belong to templates 1 and 2. Rows 11 and 12 belong to graph and
 * data source 11 and 12, which use template 1.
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
$moved    = array();
$_SESSION = array();

require $root . '/include/global_constants.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

foreach (array('graph_templates_item' => 'local_graph_id, graph_template_id', 'data_template_data' => 'local_data_id, data_template_id', 'data_template_rrd' => 'local_data_id, data_template_id') as $table => $owner) {
	$pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, " . str_replace(',', ' INTEGER,', $owner) . ' INTEGER,
		graph_type_id INTEGER DEFAULT 1, task_item_id INTEGER DEFAULT 0, local_graph_template_item_id INTEGER DEFAULT 0, local_data_template_rrd_id INTEGER DEFAULT 0, data_source_name TEXT)');
	$pdo->exec("INSERT INTO $table (id, $owner) VALUES (1, 0, 1), (2, 0, 2), (11, 11, 1), (12, 12, 1)");
}

register_shutdown_function(function () {
	global $messages, $saved, $moved, $pdo;

	$gone = array();

	foreach (array('graph_templates_item', 'data_template_data', 'data_template_rrd') as $table) {
		$left = $pdo->query("SELECT id FROM $table")->fetchAll(PDO::FETCH_COLUMN);

		foreach (array_diff(array(1, 2, 11, 12), $left) as $id) {
			$gone[] = $table . ':' . $id;
		}
	}

	print json_encode(array('messages' => $messages, 'saved' => $saved, 'moved' => $moved, 'gone' => $gone), JSON_THROW_ON_ERROR);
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

function is_error_message() {
	return false;
}

function form_input_validate($value, $name, $regexp, $allow_nulls, $message = 3) {
	return $value;
}

function __($text, ...$args) {
	return $text;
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

function db_fetch_cell_prepared($sql, $params = array()) {
	/* the lookups of other tables do not decide which row is changed */
	return preg_match('/FROM (graph_templates_item|data_template_data|data_template_rrd)\b/', $sql) ? probe_query($sql, $params)->fetchColumn() : 0;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return preg_match('/^SELECT id\s+FROM data_template_rrd\b/', $sql) ? probe_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC) : array();
}

function db_execute_prepared($sql, $params = array()) {
	if (preg_match('/^DELETE FROM (graph_templates_item|data_template_rrd)\b/', $sql)) {
		probe_query($sql, $params);
	}

	return true;
}

function sql_save($save, $table) {
	if ($save['id'] > 0 && isset($GLOBALS['tracked'][$table])) {
		$GLOBALS['saved'][] = $table . ':' . $save['id'];
	}

	return $save['id'] > 0 ? $save['id'] : 99;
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

foreach (array('get_hash_data_template', 'get_sequence', 'set_config_option', 'push_out_host', 'push_out_data_source',
	'push_out_data_source_item', 'push_out_data_source_custom_data', 'update_data_source_data_query_cache', 'generate_data_source_path', 'change_data_template',
	'update_data_source_title_cache', 'update_poller_cache', 'resequence_graphs_simple', 'cacti_log', 'array_rekey') as $function) {
	eval('function ' . $function . '(...$args) { return 1; }');
}

$tracked           = array('graph_templates_item' => true, 'data_template_data' => true, 'data_template_rrd' => true);
$graph_item_types  = array(1 => 'COMMENT');
$graph_color_alpha = array('FF' => '100%');

if (strpos(file_get_contents($root . '/lib/template.php'), 'function template_row_belongs_to(') !== false) {
	cacti_fixture_source_function($root . '/lib/template.php', 'template_row_belongs_to', '');
}

cacti_fixture_source_function($root . '/' . $argv[1], $argv[2], '');

$argv[2]();
