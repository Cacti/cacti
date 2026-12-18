<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real form_save() of graphs.php or data_sources.php against a fake
 * request and prints the saves, messages and redirect it produced as JSON.
 *
 *   php SaveFailureProbe.php <graphs|data_sources> '<json scenario>'
 *
 * Scenario keys: request (the form values), fail (tables whose sql_save()
 * returns false) and ids (table => id that sql_save() returns).
 */

namespace CactiSaveFailureProbe;

if (\PHP_SAPI !== 'cli') {
	exit;
}

$root = \dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

$GLOBALS['scenario'] = \json_decode($argv[2], true);
$GLOBALS['verdict']  = ['saves' => [], 'messages' => [], 'config' => [], 'calls' => [], 'location' => null];
$GLOBALS['errors']   = false;

function request_value($name) {
	return $GLOBALS['scenario']['request'][$name] ?? '';
}

function csrf_require_post() {
}

function isset_request_var($name) {
	return isset($GLOBALS['scenario']['request'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['scenario']['request'][$name]);
}

function get_request_var($name, $default = '') {
	return request_value($name);
}

function get_nfilter_request_var($name, $default = '') {
	return request_value($name);
}

function get_filter_request_var($name, $filter = false, $options = []) {
	return request_value($name);
}

function set_request_var($name, $value) {
	$GLOBALS['scenario']['request'][$name] = $value;
}

function parse_validate_graph_template_id($name) {
}

function template_row_belongs_to($table, $id, $owner, $allow_new = false) {
	return true;
}

function form_input_validate($value, $name, $regexp, $allow_nulls, $error_code) {
	return $value;
}

function is_error_message() {
	return $GLOBALS['errors'];
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['verdict']['messages'][] = $id;
}

/* the graph and data source saves check permissions since #10065; the probe user may change every one */
function graph_management_require_allowed($local_graph_id, $host_id = 0) {
}

function data_source_require_authorized($local_data_id, $host_id = 0) {
}

function sql_save($save, $table) {
	$GLOBALS['verdict']['saves'][] = $table;

	if (\in_array($table, $GLOBALS['scenario']['fail'] ?? [], true)) {
		return false;
	}

	return $GLOBALS['scenario']['ids'][$table] ?? 10;
}

function set_config_option($name, $value) {
	$GLOBALS['verdict']['config'][] = $name;
}

function db_fetch_cell_prepared($sql, $params = []) {
	return 0;
}

function db_fetch_assoc_prepared($sql, $params = []) {
	return [];
}

function db_execute_prepared($sql, $params = []) {
	return true;
}

function cacti_sizeof($array) {
	return is_array($array) ? \count($array) : 0;
}

function __($text) {
	return $text;
}

/* the saves run for a user who may change every graph */
function is_graph_allowed($local_graph_id, $user_id = 0) {
	return true;
}

foreach (['update_graph_title_cache', 'api_graph_change_device', 'change_graph_template', 'update_graph_data_query_cache',
	'change_data_template', 'update_data_source_title_cache', 'push_out_host', 'update_poller_cache',
	'generate_data_source_path', 'update_data_source_data_query_cache'] as $name) {
	eval('namespace ' . __NAMESPACE__ . '; function ' . $name . '(...$args) { $GLOBALS["verdict"]["calls"][] = "' . $name . '"; return true; }');
}

if ($argv[1] == 'graphs') {
	cacti_fixture_source_function($root . '/graphs.php', 'graph_access_check', __NAMESPACE__);
} else {
	cacti_fixture_source_function($root . '/data_sources.php', 'data_source_authorized', __NAMESPACE__);
	cacti_fixture_source_function($root . '/data_sources.php', 'data_source_denied_redirect', __NAMESPACE__);
}

cacti_fixture_source_function($root . '/' . $argv[1] . '.php', 'form_save', __NAMESPACE__);

\register_shutdown_function(static function () : void {
	$GLOBALS['verdict']['location'] = $GLOBALS['location'] ?? null;
	print \json_encode($GLOBALS['verdict']);
});

function header($value) {
	$GLOBALS['location'] = $value;
}

\ob_start();

form_save();
