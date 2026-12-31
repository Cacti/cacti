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
 * Runs the unchanged request functions of aggregate_graphs.php, graphs_new.php
 * and graphs.php, with the permission functions of lib/auth.php, against a
 * disposable MariaDB database built from cacti.sql, and prints what the request
 * was allowed to do. The functions that change data are replaced by recorders.
 *
 *   php AggregateNewGraphsAccessMariaDb.php <user id> <page> <function> <json request>
 *
 * The functions are form_actions and form_save of the first two pages,
 * host_reload_query of graphs_new.php, the lists aggregate_graph and
 * aggregate_items, and form_actions of graphs.php. The function new_graphs_page
 * runs what graphs_new.php does without an action; the request value
 * session_host_id is the device its session remembers. The page "auth" answers
 * with lib/auth.php alone: manageable_graphs and new_aggregate_graph. The request
 * value graph_auth_method chooses the Graph Permission Method, Permissive (1)
 * without it.
 *
 *   PROCESS_DB_* or BOOST_DB_* (HOST, PORT, USER, PASSWORD)
 *
 * Every user hides disabled devices. Device 6 is disabled and device 4 is marked
 * as removed. Graph 11 is on device 3, graph 12 on device 2 with Graph Template
 * 7, graph 14 on device 4 and graph 16 on device 6. Aggregate Graph 21 holds
 * graph 11 and Aggregate Graph 22 holds graph 12; no user is allowed
 * Aggregate Graph 22 by a Graph permission. Aggregate Template 1 is for Graph Template 7.
 *
 * Users 1 and 9 may use everything. User 5 is denied by default and allowed
 * devices 3 and 6 and Aggregate Graph 21; user 7 has the same permissions
 * through group 1 only. User 8 is denied Graphs and Devices by default and
 * allowed Graph Templates by default. User 10 is allowed by default, without
 * graph 12. User 11 is allowed Graphs by default, without Aggregate Graph 22,
 * and denied Devices and Graph Templates by default.
 */

namespace CactiAggregateNewGraphsAccess;

if (PHP_SAPI !== 'cli' || $argc !== 5) {
	exit(2);
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/LifecycleDatabase.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';

$config = array('is_web' => false);

$GLOBALS['request'] = json_decode($argv[4], true);
$GLOBALS['out']     = array('applied' => array(), 'messages' => array(), 'headers' => array());

function get_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

function get_filter_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['request'][$name] ?? $default;
}

function isset_request_var($name) {
	return isset($GLOBALS['request'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['request'][$name]);
}

function set_request_var($name, $value) {
	$GLOBALS['request'][$name] = $value;
}

function validate_store_request_vars($filters, $prefix) {
	foreach ($filters as $name => $filter) {
		$value = $GLOBALS['request'][$name] ?? $_SESSION[$prefix . '_' . $name] ?? $filter['default'];

		$GLOBALS['request'][$name] = $value === '' ? $filter['default'] : $value;
	}
}

function input_validate_input_number($value) {
}

function csrf_require_post() {
}

function cacti_log($message) {
	$GLOBALS['logged'][] = $message;
}

function cacti_debug_backtrace($message) {
	throw new \RuntimeException('SQL failure: ' . implode(' | ', $GLOBALS['logged'] ?? array()));
}

function read_config_option($name) {
	return array('auth_method' => 1, 'graph_auth_method' => (int) ($GLOBALS['request']['graph_auth_method'] ?? 1), 'num_rows_table' => 30)[$name] ?? '';
}

function read_user_setting($name) {
	return $name == 'hide_disabled' ? 'on' : '';
}

function auth_valid_user($user_id) {
	return true;
}

function get_total_row_data($user_id, $sql, $sql_params = array()) {
	return db_fetch_cell_prepared($sql, $sql_params);
}

function api_plugin_hook($name) {
}

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function html_escape($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function header($line) {
	$GLOBALS['out']['headers'][] = $line;
}

function raise_message($id) {
	$GLOBALS['out']['messages'][] = $id;
}

function is_error_message() {
	return false;
}

function get_graph_title($local_graph_id) {
	return db_fetch_cell_prepared('SELECT title_cache FROM graph_templates_graph WHERE local_graph_id = ?', array($local_graph_id));
}

function cacti_unserialize($value) {
	return unserialize($value, array('allowed_classes' => false));
}

/* the parts of the page around the confirmation, which the checks do not use */
function top_header() {
}

function bottom_footer() {
}

function form_start($action) {
}

function form_end() {
}

function html_start_box($title) {
	$GLOBALS['titles'][] = $title;
}

function html_end_box() {
}

function escape_page_action($actions, $action) {
	return '';
}

function debug_log_clear($category) {
}

/* the parts of the page around the lists; a row is recorded by its checkbox */
final class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function get_order_string() {
	return 'ORDER BY title_cache';
}

function html_nav_bar($url) {
	return '';
}

function html_header_sort_checkbox($columns) {
}

function html_escape_request_var($name) {
	return html_escape(get_request_var($name));
}

function form_alternate_row($id) {
}

function form_selectable_cell($text, $id) {
}

function form_selectable_ecell($text, $id) {
}

function form_checkbox_cell($title, $id) {
	$GLOBALS['out']['listed'][] = $title;
}

function form_end_row() {
}

function form_hidden_box($name, $value, $default) {
}

function filter_value($text, $filter) {
	return $text;
}

function title_trim($text, $length) {
	return $text;
}

function validate_is_regex($regex) {
	return true;
}

function draw_actions_dropdown($actions) {
}

/* the Aggregate Templates a confirmation offers */
function html_create_list($rows, $name) {
	$GLOBALS['out']['templates'] = array_column($rows, $name);
}

/* the parts of graphs.php around the creation of an Aggregate Graph */
function form_input_validate($value) {
	return $value;
}

function aggregate_validate_graph_type($value) {
	return (int) $value;
}

function db_begin_transaction() {
	return true;
}

function db_rollback_transaction() {
	return true;
}

function cacti_redirect($url) {
	header('Location: ' . $url);

	exit;
}

/* what the request would have changed */
function applied(...$change) {
	$GLOBALS['out']['applied'][] = $change;

	return true;
}

function api_aggregate_remove_multi($local_graph_ids) {
	return applied('delete', $local_graph_ids);
}

function api_aggregate_convert_template($local_graph_ids) {
	return applied('migrate', $local_graph_ids);
}

function api_aggregate_create($name, $local_graph_ids) {
	return applied('create', $local_graph_ids);
}

function api_aggregate_convert_to_graph($local_graph_ids) {
	return applied('convert', $local_graph_ids);
}

function api_aggregate_associate($local_graph_id, $local_graph_ids) {
	return applied('associate', (int) $local_graph_id, $local_graph_ids);
}

function api_aggregate_disassociate($local_graph_id, $local_graph_ids) {
	return applied('disassociate', (int) $local_graph_id, $local_graph_ids);
}

function reports_add_graphs($report_id, $local_graph_id) {
	return applied('report', (int) $local_graph_id);
}

function api_tree_item_save($id, $tree_id, $type, $parent, $title, $local_graph_id) {
	return applied('tree', (int) $local_graph_id);
}

function aggregate_transaction($callback) {
	return applied('save', (int) get_nfilter_request_var('local_graph_id'));
}

function html_graph_new_graphs($page, $host_id) {
	return applied('form', (int) $host_id);
}

function create_save_graph($host_id, $form_type, $form_id1) {
	return applied('create', (int) $host_id, $form_type, (int) $form_id1);
}

function run_data_query($host_id, $snmp_query_id) {
	return applied('reindex', (int) $host_id, (int) $snmp_query_id);
}

/* graphs.php gives up when the new Aggregate Graph gets no id */
function aggregate_graph_save($local_graph_id, $graph_template_id, $title) {
	applied('create', $title);

	return 0;
}

/* the parts of graphs_new.php around the device it shows */
function html_host_filter($host_id) {
	$GLOBALS['out']['device'] = (int) $host_id;
}

function form_dropdown($name) {
}

function form_save_button($url) {
}

function load_current_session_value($name, $session, $default) {
}

function new_graphs_page() {
	cacti_fixture_source_block($GLOBALS['root'] . '/graphs_new.php', __NAMESPACE__, '/^\tdefault:\n(.*?)^\t\tbreak;/ms');
}

/* what lib/auth.php answers, for the tests that compare a page with it */
function manageable_graphs() {
	foreach (db_fetch_assoc('SELECT local_graph_id, title_cache FROM graph_templates_graph ORDER BY title_cache') as $graph) {
		if (is_graph_allowed($graph['local_graph_id'], 0, false)) {
			$GLOBALS['out']['listed'][] = $graph['title_cache'];
		}
	}
}

function new_aggregate_graph() {
	$GLOBALS['out']['applied'] = array('new' => is_new_aggregate_graph_allowed(), 'stored' => is_graph_allowed(22, 0, false));
}

/* lib/database.php calls some of these from outside the namespace */
foreach (array('cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey', 'sanitize_unserialize_selected_items') as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

foreach (array('is_graph_allowed', 'is_new_aggregate_graph_allowed', 'is_device_allowed', 'get_allowed_graphs', 'get_allowed_devices', 'get_simple_graph_perms',
	'get_simple_device_perms', 'get_fully_simple_perms', 'get_policies', 'get_policy_where') as $function) {
	cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

$pages = array(
	'aggregate_graphs' => array('form_actions', 'form_save', 'aggregate_graph', 'aggregate_items'),
	'graphs_new'       => array('form_save', 'host_reload_query', 'new_graphs_page'),
	'graphs'           => array('form_actions'),
	'auth'             => array('manageable_graphs', 'new_aggregate_graph'),
);

if (!isset($pages[$argv[2]]) || !in_array($argv[3], $pages[$argv[2]], true)) {
	exit(2);
}

/* the pages run their request when included, so load only their functions */
if ($argv[2] != 'auth') {
	cacti_fixture_source_functions_in_place($root . '/' . $argv[2] . '.php', __NAMESPACE__);
}

$db = lifecycle_db_open($root, array(
	'user_auth', 'user_auth_perms', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_perms',
	'host', 'host_template', 'host_graph', 'host_snmp_query', 'snmp_query', 'snmp_query_graph', 'graph_local', 'graph_templates', 'graph_templates_graph', 'graph_tree',
	'aggregate_graphs', 'aggregate_graphs_items', 'aggregate_graph_templates', 'aggregate_graph_templates_item',
));

$db->exec("INSERT INTO user_auth (id, username, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
	(1, 'admin', 1, 1, 1, 1), (5, 'operator', 2, 2, 2, 2), (7, 'grouped', 2, 2, 2, 2),
	(8, 'templates', 2, 2, 2, 1), (9, 'unrestricted', 1, 1, 1, 1), (10, 'excepted', 1, 1, 1, 1), (11, 'graphs', 1, 2, 2, 2)");
$db->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (5, 3, 3), (5, 6, 3), (5, 21, 1), (10, 12, 1), (11, 22, 1)');
$db->exec("INSERT INTO user_auth_group (id, name, description, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
	(1, 'operators', 'operators', 'on', 2, 2, 2, 2)");
$db->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 7)');
$db->exec('INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (1, 3, 3), (1, 6, 3), (1, 21, 1)');

$db->exec("INSERT INTO host (id, description, hostname, disabled) VALUES
	(2, 'OTHER-DEVICE', '192.0.2.2', ''), (3, 'OWN-DEVICE', '192.0.2.3', ''), (6, 'OWN-DISABLED-DEVICE', '192.0.2.6', 'on')");
$db->exec("INSERT INTO host (id, description, hostname, deleted) VALUES (4, 'REMOVED-DEVICE', '192.0.2.4', 'on')");
$db->exec('INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (11, 3, 0), (12, 2, 7), (14, 4, 0), (16, 6, 0), (21, 0, 0), (22, 0, 0)');
$db->exec("INSERT INTO graph_templates_graph (local_graph_id, title_cache) VALUES
	(11, 'OWN-GRAPH'), (12, 'OTHER-GRAPH'), (14, 'REMOVED-DEVICE-GRAPH'), (16, 'OWN-DISABLED-GRAPH'), (21, 'OWN-AGGREGATE'), (22, 'OTHER-AGGREGATE')");
$db->exec("INSERT INTO aggregate_graph_templates (id, name, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES
	(1, 'OTHER-AGGREGATE-TEMPLATE', 7, '', 0, 0, 0, '', 0, 1)");
$db->exec("INSERT INTO aggregate_graphs (id, aggregate_template_id, local_graph_id, title_format, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES
	(1, 0, 21, 'OWN-AGGREGATE', 0, '', 0, 0, 0, '', 0, 1), (2, 0, 22, 'OTHER-AGGREGATE', 0, '', 0, 0, 0, '', 0, 1)");
$db->exec('INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (1, 11, 1), (2, 12, 1)');

$_SESSION = array('sess_user_id' => (int) $argv[1]);

if (strpos($argv[3], 'aggregate_') === 0 || $argv[3] == 'manageable_graphs') {
	$GLOBALS['out']['listed'] = array();
}

if (isset($GLOBALS['request']['session_host_id'])) {
	$_SESSION['sess_grn_host_id'] = $GLOBALS['request']['session_host_id'];
}

$_POST = $GLOBALS['request'];

ob_start();

/* a request that ends in a redirect exits, so report on shutdown */
register_shutdown_function(static function () : void {
	$page = ob_get_clean();

	if (preg_match("/name='selected_items' value='([^']*)'/", $page, $match)) {
		preg_match_all('/<li>([^<]*)<\/li>/', $page, $titles);

		$GLOBALS['out']['offered'] = array($match[1] == '' ? array() : unserialize($match[1], array('allowed_classes' => false)), $titles[1]);
	}

	/* the title of the New Graphs page names its device */
	if (isset($GLOBALS['out']['device'])) {
		$GLOBALS['out']['title'] = $GLOBALS['titles'][0];
	}

	print json_encode($GLOBALS['out']);
});

(__NAMESPACE__ . '\\' . $argv[3])();
