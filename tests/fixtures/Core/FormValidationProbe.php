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
 * Runs one form save or edit scenario, named by the first argument, with the
 * production code sliced into a namespace that owns header(), the real
 * form_input_validate() and is_error_message(), and a SQLite stand-in for the
 * database. Several saves end with exit, so the verdict is printed as JSON
 * from a shutdown function.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = $argv[1] ?? '';

require $root . '/include/global_constants.php';

$config = array('base_path' => __DIR__ . '/FormValidationNoLibrary', 'url_path' => '/');

$GLOBALS['probe'] = array('req' => array(), 'messages' => array(), 'headers' => array(), 'saves' => array(),
	'executes' => array(), 'warnings' => array(), 'out' => array());
$GLOBALS['probe_stop_on_box'] = false;
$GLOBALS['probe_stop_on_save'] = false;

class ProbeStop extends Exception {
}

set_error_handler(function ($errno, $errstr) {
	$GLOBALS['probe']['warnings'][] = $errstr;

	return true;
});

register_shutdown_function(function () {
	print json_encode(array(
		'messages' => $GLOBALS['probe']['messages'],
		'headers'  => $GLOBALS['probe']['headers'],
		'saves'    => $GLOBALS['probe']['saves'],
		'executes' => $GLOBALS['probe']['executes'],
		'warnings' => $GLOBALS['probe']['warnings'],
		'errors'   => array_keys($_SESSION['sess_error_fields'] ?? array()),
		'out'      => $GLOBALS['probe']['out'],
	), JSON_THROW_ON_ERROR);
});

/* ---------- framework stand-ins ---------- */

function __($text, ...$args) {
	return cacti_sizeof($args) ? vsprintf($text, $args) : $text;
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

function cacti_log($message, $output = false, $facility = '', $level = 0) {
}

function cacti_debug_backtrace($message = '') {
}

function read_config_option($name, $force = false) {
	return $name == 'poller_interval' ? 300 : '';
}

function read_poller_interval($force = false) {
	return 300;
}

function set_config_option($name, $value) {
}

function api_plugin_hook_function($name, $data = '') {
	return $data;
}

function api_plugin_hook($name) {
}

function csrf_require_post() {
}

function input_validate_input_number($value) {
}

function cacti_authorize_resource($user_id, $id, $type) {
	return true;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['probe']['messages'][] = $id;
}

/* the graph and data source saves check permissions since #10065; the probe user may change every one */
function graph_management_require_allowed($local_graph_id, $host_id = 0) {
}

function probe_header($location) {
	$GLOBALS['probe']['headers'][] = $location;
}

function cacti_header($location) {
	probe_header($location);
}

function isset_request_var($name) {
	return array_key_exists($name, $GLOBALS['probe']['req']);
}

function isempty_request_var($name) {
	return empty($GLOBALS['probe']['req'][$name]);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['probe']['req'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['req'][$name] ?? $default;
}

function form_snmp_secret_value($field_name, $table, $record_id) {
	return (string) get_nfilter_request_var($field_name);
}

function set_request_var($name, $value) {
	$GLOBALS['probe']['req'][$name] = $value;
}

function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
	$value = $GLOBALS['probe']['req'][$name] ?? '';

	if ($filter != FILTER_VALIDATE_INT) {
		return filter_var($value, $filter, $options);
	}

	if ($value !== '' && !is_numeric($value)) {
		throw new RuntimeException('validation error for ' . $name);
	}

	return $value;
}

function sql_save($save, $table, $key = 'id', $autoinc = true) {
	$GLOBALS['probe']['saves'][] = array('table' => $table, 'save' => $save);

	if ($GLOBALS['probe_stop_on_save']) {
		throw new ProbeStop('saved');
	}

	return 7;
}

function form_start($action, $id = '') {
	$GLOBALS['probe_form_action'] = $action;
}

function html_start_box($label, ...$args) {
	$GLOBALS['probe']['out']['header'] = $label;

	if ($GLOBALS['probe_stop_on_box']) {
		throw new ProbeStop('box');
	}
}

function inject_form_variables($fields, ...$args) {
	$GLOBALS['probe']['out']['injected'] = $args[0] ?? array();

	return $fields;
}

function draw_edit_form($form) {
	$GLOBALS['probe']['out']['fields'] = $form['fields'];

	throw new ProbeStop('form');
}

function null_out_substitutions($value) {
	return $value;
}

function array_rekey($array, $key, $key_value) {
	return array_column($array, $key_value, $key);
}

function db_table_exists($table) {
	return false;
}

/* ---------- a SQLite stand-in for the database helpers ---------- */

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function probe_query($sql, $params) {
	try {
		$statement = $GLOBALS['pdo']->prepare($sql);
		$statement->execute($params);

		return $statement->fetchAll(PDO::FETCH_ASSOC);
	} catch (PDOException $e) {
		return array();
	}
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return probe_query($sql, $params);
}

function db_fetch_row_prepared($sql, $params = array()) {
	$rows = probe_query($sql, $params);

	return cacti_sizeof($rows) ? $rows[0] : array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$row = db_fetch_row_prepared($sql, $params);

	return cacti_sizeof($row) ? reset($row) : false;
}

function db_fetch_cell($sql) {
	return db_fetch_cell_prepared($sql);
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe']['executes'][] = array(preg_replace('/\s+/', ' ', $sql), $params);

	return true;
}

/* production code is sliced into this namespace, whose header() records the redirect */
require __DIR__ . '/FormValidationProbeHeader.php';

function probe_load($file, $functions) {
	foreach ((array) $functions as $function) {
		cacti_fixture_source_function($GLOBALS['root'] . '/' . $file, $function, 'FormProbe');
	}
}

function probe_request(array $request) {
	$GLOBALS['probe']['req'] = $request;
	$_SESSION                = array('sess_user_id' => 1);
}

cacti_fixture_source_function($root . '/lib/functions.php', 'form_input_validate', '');
cacti_fixture_source_function($root . '/lib/functions.php', 'is_error_message', '');
cacti_fixture_source_function($root . '/lib/functions.php', 'graph_item_dashes_regexp', '');
cacti_fixture_source_function($root . '/lib/functions.php', 'graph_item_value_regexp', '');

/* ---------- scenarios ---------- */

$snmp_item = array('save_component_automation_snmp_item' => '1', 'item_id' => '4', 'id' => '2', 'sequence' => '1',
	'snmp_community' => 'public', 'snmp_version' => '3', 'snmp_username' => 'u', 'snmp_auth_protocol' => 'SHA',
	'snmp_password' => 'authpass1', 'snmp_password_confirm' => 'authpass1', 'snmp_priv_protocol' => 'AES',
	'snmp_priv_passphrase' => 'privpass1', 'snmp_priv_passphrase_confirm' => 'privpass1', 'snmp_context' => '',
	'snmp_engine_id' => '', 'snmp_port' => '161', 'snmp_timeout' => '500', 'snmp_retries' => '3', 'max_oids' => '10',
	'bulk_walk_size' => '-1');

$report = array('save_component_report' => '1', 'id' => '', 'name' => 'probe', 'email' => 'ops@example.com, Bob <bob@example.com>, root',
	'font_size' => '10', 'alignment' => '0', 'graph_columns' => '1', 'graph_width' => '300', 'graph_height' => '100',
	'intrvl' => '1', 'count' => '1', 'mailtime' => '2030-01-01 10:00', 'subject' => '', 'from_name' => '',
	'from_email' => 'cacti@example.com', 'bcc' => '', 'attachment_type' => '1');

$report_item = array('save_component_report_item' => '1', 'report_id' => '5', 'id' => '0', 'item_type' => '1',
	'local_graph_id' => '9', 'host_id' => '3', 'item_text' => 'heading');

$network = array('id' => '0', 'name' => 'probe', 'poller_id' => '1', 'site_id' => '1', 'subnet_range' => '192.168.1.0/24',
	'dns_servers' => '192.0.2.53 ns1.example.com', 'threads' => '1', 'run_limit' => '60', 'notification_email' => '',
	'notification_fromname' => '', 'notification_fromemail' => '', 'snmp_id' => '1', 'ping_method' => '1',
	'ping_port' => '23', 'ping_timeout' => '400', 'ping_retries' => '1', 'sched_type' => '2',
	'start_at' => '2030-01-01 01:00', 'orig_start_at' => '', 'orig_sched_type' => '2', 'recur_every' => '1');

$site = array('save_component_site' => '1', 'id' => '0', 'name' => 'probe', 'latitude' => '-38.88', 'longitude' => '-177.03',
	'zoom' => '23');

$device = array('snmp_version' => '2', 'snmp_port' => '161', 'snmp_timeout' => '500', 'ping_port' => '23',
	'ping_timeout' => '400', 'ping_retries' => '1', 'snmp_password' => '', 'snmp_auth_protocol' => '',
	'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '');

/* an SNMPv3 device with valid credentials, which each v3 case below changes one field of */
$device_v3 = array('snmp_version' => '3', 'snmp_password' => 'authpass1', 'snmp_auth_protocol' => 'SHA',
	'snmp_priv_passphrase' => 'privpass1', 'snmp_priv_protocol' => 'AES');

[$case, $variant] = array_pad(explode(':', $scenario, 2), 2, '');

try {
	switch ($case) {
		case 'tree_save':
			function tree_get_max_sequence() {
				return 1;
			}

			$pdo->exec('CREATE TABLE graph_tree (id INTEGER, sort_type INTEGER)');
			$pdo->exec('INSERT INTO graph_tree VALUES (3, 1)');

			probe_load('tree.php', 'form_save');

			if ($variant == 'sort') {
				function api_tree_sort_branch(...$args) {
					$GLOBALS['probe']['out']['sorted'][] = $args;
				}

				probe_request(array('save_component_tree' => '1', 'id' => '3', 'sequence' => '1', 'name' => 'probe', 'sort_type' => '2'));
			} else {
				probe_request(array('save_component_tree' => '1', 'id' => '3', 'sequence' => '1', 'name' => '', 'sort_type' => '1'));
			}

			\FormProbe\form_save();

			break;
		case 'tree_delete':
			function sanitize_unserialize_selected_items($items) {
				return array('5', '6');
			}

			probe_load('tree.php', 'form_actions');
			probe_request(array('selected_items' => 'x', 'drp_action' => '1'));
			\FormProbe\form_actions();

			break;
		case 'host_template':
			function get_hash_host_template($id) {
				return 'hash';
			}

			function sanitize_unserialize_selected_items($items) {
				return array('30');
			}

			function cacti_count($value) {
				return cacti_sizeof($value);
			}

			function api_device_template_sync_template($template) {
				$GLOBALS['probe']['out']['synced'][] = $template;
			}

			$GLOBALS['device_classes'] = array('linux' => 'Linux Related', 'unassigned' => 'Unassigned');

			$pdo->exec('CREATE TABLE graph_templates (id INTEGER)');
			$pdo->exec('CREATE TABLE snmp_query (id INTEGER)');
			$pdo->exec('CREATE TABLE host (id INTEGER, host_template_id INTEGER, status INTEGER)');
			$pdo->exec('INSERT INTO graph_templates VALUES (4)');
			$pdo->exec('INSERT INTO snmp_query VALUES (6)');
			$pdo->exec('INSERT INTO host VALUES (1, 30, 3), (2, 30, 0), (3, 30, 1), (4, 31, 0)');

			probe_load('host_templates.php', array('form_save', 'form_actions', 'template_item_add_gt', 'template_item_add_dq'));

			$runs = array(
				'class_bogus'  => array('form_save', array('save_component_template' => '1', 'id' => '30', 'name' => 'probe', 'class' => 'r3o_bogus<b>x</b>')),
				'class_linux'  => array('form_save', array('save_component_template' => '1', 'id' => '30', 'name' => 'probe', 'class' => 'linux')),
				'gt_empty'     => array('template_item_add_gt', array('host_template_id' => '30', 'graph_template_id' => '')),
				'gt_missing'   => array('template_item_add_gt', array('host_template_id' => '30', 'graph_template_id' => '99')),
				'gt_valid'     => array('template_item_add_gt', array('host_template_id' => '30', 'graph_template_id' => '4')),
				'dq_empty'     => array('template_item_add_dq', array('host_template_id' => '30', 'snmp_query_id' => '')),
				'dq_valid'     => array('template_item_add_dq', array('host_template_id' => '30', 'snmp_query_id' => '6')),
			);

			foreach ($runs as $name => $run) {
				probe_request($run[1]);
				$GLOBALS['probe']['messages'] = $GLOBALS['probe']['saves'] = $GLOBALS['probe']['executes'] = array();

				call_user_func('FormProbe\\' . $run[0]);

				$GLOBALS['probe']['out'][$name] = array(
					'messages' => $GLOBALS['probe']['messages'],
					'saves'    => array_column($GLOBALS['probe']['saves'], 'save'),
					'executes' => cacti_sizeof($GLOBALS['probe']['executes']),
					'errors'   => array_keys($_SESSION['sess_error_fields'] ?? array()),
				);
			}

			/* the sync action ends with exit, so it runs last */
			$GLOBALS['probe']['messages'] = array();
			probe_request(array('selected_items' => 'x', 'drp_action' => '3'));
			\FormProbe\form_actions();

			break;
		case 'field_remove_confirm':
			function html_end_box(...$args) {
			}

			function form_end(...$args) {
			}

			$pdo->exec('CREATE TABLE data_input_fields (id INTEGER, data_name TEXT, name TEXT)');
			$pdo->exec("INSERT INTO data_input_fields VALUES (9, 'load_1min', '1 Minute Average')");

			probe_load('data_input.php', 'field_remove_confirm');
			probe_request(array('id' => '9', 'data_input_id' => '63'));

			ob_start();
			\FormProbe\field_remove_confirm();
			$GLOBALS['probe']['out']['html'] = ob_get_clean();
			$GLOBALS['probe']['out']['form_action'] = $GLOBALS['probe_form_action'];

			break;
		case 'gt_item':
		case 'graph_item':
		case 'gt_input':
			function get_sequence($id, $field, $table, $where) {
				return 20;
			}

			function get_hash_graph_template($id, $type = '') {
				return 'hash';
			}

			function push_out_graph_item(...$args) {
			}

			function push_out_graph_input(...$args) {
			}

			function graph_template_input_column_is_allowed($column) {
				return true;
			}

			function graph_template_input_relationships_are_valid(...$args) {
				return true;
			}

			function db_fetch_insert_id() {
				return 8;
			}

			$GLOBALS['graph_item_types']  = array(4 => 'LINE1', 7 => 'AREA', 9 => 'GPRINT', 10 => 'LEGEND', 15 => 'LEGEND_CAMM');
			$GLOBALS['graph_color_alpha'] = array('FF' => '100%');

			/* item 380 belongs to graph template 40, item 11522 to template 380 and item 5 to graph 9 */
			$pdo->exec('CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER, local_graph_template_item_id INTEGER DEFAULT 0)');
			$pdo->exec('INSERT INTO graph_templates_item (id, graph_template_id, local_graph_id, task_item_id) VALUES (380, 40, 0, 1), (11522, 380, 0, 1), (5, 0, 9, 1)');

			$item = array('save_component_item' => '1', 'sequence' => '3', 'task_item_id' => '1', '_task_item_id' => '1',
				'color_id' => '0', 'alpha' => 'FF', 'graph_type_id' => '7', 'cdef_id' => '0', 'vdef_id' => '0',
				'consolidation_function_id' => '1', 'text_format' => 'probe', 'value' => '', 'gprint_id' => '2');

			$requests = array(
				'gt_item:error'      => array('graph_type_id' => '4', 'graph_template_item_id' => '11522', 'graph_template_id' => '380', 'dashes' => 'abc') + $item,
				'gt_item:mismatch'   => $item + array('graph_template_item_id' => '380', 'graph_template_id' => '0'),
				'gt_item:legend'     => array('graph_type_id' => '10', 'graph_template_item_id' => '11522', 'graph_template_id' => '380') + $item,
				'gt_item:new_legend' => array('graph_type_id' => '10', 'graph_template_item_id' => '0', 'graph_template_id' => '380') + $item,
				'graph_item:error'   => array('color_id' => 'x', 'graph_template_item_id' => '5', 'local_graph_id' => '9', 'graph_template_id' => '0', 'local_graph_template_item_id' => '0') + $item,
				'graph_item:legend'  => array('graph_type_id' => '15', 'graph_template_item_id' => '5', 'local_graph_id' => '9', 'graph_template_id' => '0', 'local_graph_template_item_id' => '0') + $item,
				'gt_input:error'     => array('save_component_input' => '1', 'graph_template_input_id' => '1001', 'graph_template_id' => '380', 'name' => ''),
			);

			$files = array('gt_item' => 'graph_templates_items.php', 'graph_item' => 'graphs_items.php', 'gt_input' => 'graph_templates_inputs.php');

			probe_load('lib/template.php', 'template_row_belongs_to');
			probe_load($files[$case], 'form_save');
			probe_request($requests[$scenario]);
			\FormProbe\form_save();

			break;
		case 'gt_item_edit':
			function validate_store_request_vars($filters, $prefix) {
			}

			$GLOBALS['struct_graph_item'] = array('graph_type_id' => array('method' => 'drop_array', 'array' => array(4 => 'LINE1', 10 => 'LEGEND', 15 => 'LEGEND_CAMM')),
				'task_item_id' => array('method' => 'drop_sql'));

			$pdo->exec('CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER, graph_type_id INTEGER, sequence INTEGER)');
			$pdo->exec('INSERT INTO graph_templates_item VALUES (11522, 380, 0, 1, 7, 1)');

			probe_load('graph_templates_items.php', 'item_edit');

			foreach (array('existing' => '11522', 'new' => '0') as $name => $id) {
				probe_request(array('id' => $id, 'graph_template_id' => '380'));

				try {
					\FormProbe\item_edit();
				} catch (ProbeStop $e) {
				}

				$GLOBALS['probe']['out'][$name] = array_keys($GLOBALS['probe']['out']['fields']['graph_type_id']['array']);
			}

			break;
		case 'graph_item_edit':
			function validate_store_request_vars($filters, $prefix) {
			}

			function validate_item_vars() {
			}

			function html_host_filter($host_id = '-1', $call_back = 'applyFilter', $sql_where = '', $noany = false, $nonone = false) {
				return '';
			}

			function load_current_session_value($name, $session, $default) {
			}

			function kill_session_var($name) {
			}

			function get_selected_theme() {
				return 'modern';
			}

			/* the user of this probe has no Device restrictions */
			function get_allowed_device_description($device_id, $column = 'description') {
				return 'device ' . $device_id;
			}

			function get_manageable_devices_where($column, $no_device = false) {
				return '';
			}

			function html_end_box(...$args) {
			}

			$GLOBALS['struct_graph_item'] = array('graph_type_id' => array('method' => 'drop_array', 'array' => array(4 => 'LINE1', 10 => 'LEGEND', 15 => 'LEGEND_CAMM')),
				'task_item_id' => array('method' => 'drop_sql'));

			/* item 5 of graph 9 uses data source item 21, item 6 of graph 10 data source item 22 */
			$pdo->exec('CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER, graph_type_id INTEGER, sequence INTEGER)');
			$pdo->exec('INSERT INTO graph_templates_item VALUES (5, 0, 9, 21, 7, 1)');
			$pdo->exec('INSERT INTO graph_templates_item VALUES (6, 0, 10, 22, 7, 1)');

			probe_load('graphs_items.php', 'item_edit');

			foreach (array('existing' => '5', 'missing' => '99999', 'other_graph' => '6') as $name => $id) {
				probe_request(array('id' => $id, 'local_graph_id' => '9', 'host_id' => '3', 'data_template_id' => '-1'));

				ob_start();

				try {
					\FormProbe\item_edit();
				} catch (ProbeStop $e) {
				}

				ob_end_clean();

				$GLOBALS['probe']['out'][$name] = $GLOBALS['probe']['out']['fields']['task_item_id']['sql'];
			}

			break;
		case 'new_graphs_custom':
			function graph_template_has_override($graph_template_id) {
				return false;
			}

			function draw_nontemplated_fields_graph($graph_template_id, ...$args) {
				$GLOBALS['probe']['out']['drawn'][] = 'graph ' . $graph_template_id;

				return 0;
			}

			function draw_nontemplated_fields_graph_item($graph_template_id, ...$args) {
				$GLOBALS['probe']['out']['drawn'][] = 'items ' . $graph_template_id;

				return 0;
			}

			/* graph template 40, used by graph 300 of data query 7 */
			$pdo->exec('CREATE TABLE graph_templates (id INTEGER, name TEXT)');
			$pdo->exec("INSERT INTO graph_templates VALUES (40, 'Traffic')");
			$pdo->exec('CREATE TABLE graph_templates_graph (graph_template_id INTEGER, local_graph_id INTEGER)');
			$pdo->exec('INSERT INTO graph_templates_graph VALUES (40, 0)');
			$pdo->exec('CREATE TABLE snmp_query (id INTEGER, name TEXT)');
			$pdo->exec("INSERT INTO snmp_query VALUES (7, 'Interfaces')");
			$pdo->exec('CREATE TABLE snmp_query_graph (id INTEGER, graph_template_id INTEGER)');
			$pdo->exec('INSERT INTO snmp_query_graph VALUES (300, 40)');

			probe_load('lib/html_graph.php', 'html_graph_custom_data');

			$posts = array(
				'template'         => array('cg', 40, array(40 => true)),
				'missing_template' => array('cg', 999, array(999 => true)),
				'query_graph'      => array('sg', 7, array(300 => array('hash' => true))),
				'missing_graph'    => array('sg', 7, array(999 => array('hash' => true))),
			);

			foreach ($posts as $name => [$type, $id1, $array2]) {
				$GLOBALS['probe']['out']['drawn'] = array();
				$before = cacti_sizeof($GLOBALS['probe']['warnings']);

				\FormProbe\html_graph_custom_data(1, 0, 0, $type, $id1, $array2);

				$GLOBALS['probe']['out'][$name] = array('drawn' => $GLOBALS['probe']['out']['drawn'], 'warnings' => cacti_sizeof($GLOBALS['probe']['warnings']) - $before);
			}

			unset($GLOBALS['probe']['out']['drawn']);

			break;
		case 'in_use':
			function sanitize_unserialize_selected_items($items) {
				return array('1', '2');
			}

			function cacti_count($value) {
				return cacti_sizeof($value);
			}

			function api_data_input_remove($id) {
				$GLOBALS['probe']['out']['removed'][] = $id;
			}

			function data_query_remove($id) {
				$GLOBALS['probe']['out']['removed'][] = $id;
			}

			/* item 1 is in use everywhere, item 2 nowhere */
			$pdo->exec('CREATE TABLE graph_templates_item (id INTEGER, gprint_id INTEGER, vdef_id INTEGER)');
			$pdo->exec('CREATE TABLE data_template_data (id INTEGER, data_source_profile_id INTEGER, data_input_id INTEGER)');
			$pdo->exec('CREATE TABLE graph_local (id INTEGER, snmp_query_id INTEGER)');
			$pdo->exec('INSERT INTO graph_templates_item VALUES (11523, 1, 1)');
			$pdo->exec('INSERT INTO data_template_data VALUES (5, 1, 1)');
			$pdo->exec('INSERT INTO graph_local VALUES (7, 1)');

			$pages = array(
				'gprint'   => array('gprint_presets.php', 'form_actions'),
				'profile'  => array('data_source_profiles.php', 'form_actions'),
				'vdef'     => array('vdef.php', 'vdef_form_actions'),
				'input'    => array('data_input.php', 'form_actions'),
				'query'    => array('data_queries.php', 'form_actions'),
			);

			probe_load($pages[$variant][0], $pages[$variant][1]);
			probe_request(array('selected_items' => 'x', 'drp_action' => '1'));
			call_user_func('FormProbe\\' . $pages[$variant][1]);

			break;
		case 'tree_rename':
			function api_tree_sort_branch(...$args) {
			}

			$pdo->exec('CREATE TABLE graph_tree_items (id INTEGER, graph_tree_id INTEGER, parent INTEGER, title TEXT)');
			$pdo->exec("INSERT INTO graph_tree_items VALUES (10, 1, 0, 'Servers'), (11, 1, 0, 'Network'), (12, 1, 10, 'Network')");

			probe_load('lib/api_tree.php', 'api_tree_rename_node');

			foreach (array('blank' => array(11, '  '), 'sibling' => array(11, 'Servers'), 'self' => array(11, 'Network'),
				'cousin' => array(10, 'Network'), 'fresh' => array(11, 'Routers')) as $name => $rename) {
				ob_start();
				\FormProbe\api_tree_rename_node(1, 'tbranch:' . $rename[0], $rename[1]);
				$GLOBALS['probe']['out'][$name] = json_decode(ob_get_clean(), true);
			}

			break;
		case 'snmp_item':
			$changes = array(
				'auth_mismatch' => array('snmp_password_confirm' => 'other1234'),
				'auth_short'    => array('snmp_password' => 'abc', 'snmp_password_confirm' => 'abc'),
				'priv_mismatch' => array('snmp_priv_passphrase_confirm' => 'p2p2p2p2'),
				'priv_short'    => array('snmp_priv_passphrase' => 'p1', 'snmp_priv_passphrase_confirm' => 'p1'),
				'no_auth'       => array('snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => '[None]', 'snmp_password' => 'x', 'snmp_priv_passphrase' => 'y'),
				'v2'            => array('snmp_version' => '2', 'snmp_password' => 'abc'),
				'valid'         => array(),
			);

			/* item 4 belongs to SNMP option 2 */
			$pdo->exec('CREATE TABLE automation_snmp_items (id INTEGER, snmp_id INTEGER)');
			$pdo->exec('INSERT INTO automation_snmp_items VALUES (4, 2)');

			probe_load('automation_snmp.php', 'form_automation_snmp_save');

			foreach ($changes as $name => $change) {
				probe_request(array_merge($snmp_item, $change));
				$GLOBALS['probe']['messages'] = $GLOBALS['probe']['saves'] = $GLOBALS['probe']['headers'] = array();
				\FormProbe\form_automation_snmp_save();
				$GLOBALS['probe']['out'][$name] = array('saved' => cacti_sizeof($GLOBALS['probe']['saves']),
					'messages' => $GLOBALS['probe']['messages'], 'errors' => array_keys($_SESSION['sess_error_fields'] ?? array()),
					'header' => $GLOBALS['probe']['headers'][0] ?? '');
			}

			break;
		case 'color':
			$pdo->exec('CREATE TABLE colors (id INTEGER, name TEXT, hex TEXT, read_only TEXT)');
			$pdo->exec("INSERT INTO colors VALUES (4, '', 'FAFD9E', '')");

			cacti_fixture_source_function($root . '/color.php', 'form_save', 'FormProbe');
			cacti_fixture_source_function($root . '/color_templates.php', 'aggregate_color_form_save', 'FormProbe');

			/* the color save ends with exit, so each variant runs alone */
			if ($variant == 'template') {
				probe_request(array('save_component_color' => '1', 'color_template_id' => '0', 'name' => 'Warm <b>&"'));
				\FormProbe\aggregate_color_form_save();
			} else {
				probe_request(array('save_component_color' => '1', 'id' => '4', 'name' => ($variant == 'blank' ? '' : 'Gold <b>&"'), 'hex' => 'FAFD9E'));
				\FormProbe\form_save();
			}

			break;
		case 'headers':
			$GLOBALS['probe_stop_on_box'] = true;

			$pdo->exec('CREATE TABLE poller (id INTEGER, name TEXT)');
			$pdo->exec("INSERT INTO poller VALUES (1, 'Main Poller')");
			$pdo->exec('CREATE TABLE color_templates (color_template_id INTEGER, name TEXT)');
			$pdo->exec("INSERT INTO color_templates VALUES (5, 'Warm')");
			$pdo->exec('CREATE TABLE color_template_items (color_template_item_id INTEGER, color_template_id INTEGER)');
			$pdo->exec('INSERT INTO color_template_items VALUES (8, 5)');

			probe_load('pollers.php', 'poller_edit');
			probe_load('color_templates_items.php', 'aggregate_color_item_edit');

			foreach (array(
				'poller_edit'     => array('poller_edit', array('id' => '1')),
				'poller_new'      => array('poller_edit', array('id' => '')),
				'color_item_edit' => array('aggregate_color_item_edit', array('color_template_id' => '5', 'color_template_item_id' => '8')),
				'color_item_new'  => array('aggregate_color_item_edit', array('color_template_id' => '5')),
			) as $name => $call) {
				probe_request($call[1]);

				try {
					call_user_func('FormProbe\\' . $call[0]);
				} catch (ProbeStop $e) {
				}

				$GLOBALS['probe']['out'][$name] = $GLOBALS['probe']['out']['header'];
			}

			unset($GLOBALS['probe']['out']['header']);

			break;
		case 'report_dropdown':
			function get_allowed_trees() {
				return array();
			}

			function get_reports_page() {
				return 'reports_admin.php';
			}

			function get_current_page() {
				return 'reports_admin.php';
			}

			function reports_tabs($id) {
			}

			function get_selected_theme() {
				return 'modern';
			}

			$item_types = $graph_timespans = $alignment = array();

			$pdo->exec('CREATE TABLE reports (id INTEGER, name TEXT, alignment INTEGER, font_size INTEGER)');
			$pdo->exec("INSERT INTO reports VALUES (5, 'probe', 0, 10)");

			/* the Site choices are covered by PermissionDisclosureTest */
			function reports_item_sites($site_id = 0) {
				return array(-1 => 'Any', 0 => 'None');
			}

			probe_load('lib/html_reports.php', 'reports_item_edit');
			cacti_fixture_source_function($root . '/lib/html_form.php', 'form_dropdown', '');
			cacti_fixture_source_function($root . '/lib/html.php', 'html_create_list', '');

			probe_request(array('id' => '5'));

			try {
				\FormProbe\reports_item_edit();
			} catch (ProbeStop $e) {
			}

			$field = $GLOBALS['probe']['out']['fields']['host_template_id'];
			unset($GLOBALS['probe']['out']['fields']);

			/* the rows the field SQL returns ahead of the Device Templates */
			ob_start();
			form_dropdown('host_template_id', array(array('id' => -1, 'name' => 'Any'), array('id' => 0, 'name' => 'None'), array('id' => 21, 'name' => 'Linux')),
				'name', 'id', '', $field['none_value'] ?? '', $field['default']);
			preg_match_all('/<option[^>]*>([^<]*)<\/option>/', ob_get_clean(), $options);
			$GLOBALS['probe']['out']['options'] = $options[1];

			break;
		case 'report_save':
		case 'report_item':
			function get_reports_page() {
				return 'reports_admin.php';
			}

			function reports_item_resequence($report_id) {
			}

			/* the probe user may view every graph, device, graph template and tree */
			function is_graph_allowed($id) {
				return true;
			}

			function is_device_allowed($id) {
				return true;
			}

			function is_graph_template_allowed($id) {
				return true;
			}

			function is_tree_allowed($id) {
				return true;
			}

			cacti_fixture_source_function($root . '/lib/functions.php', 'split_emaildetail', '');
			probe_load('lib/html_reports.php', array('reports_form_save', 'reports_item_object_allowed'));

			try {
				probe_load('lib/html_reports.php', 'reports_email_list_valid');
			} catch (RuntimeException $e) {
				/* a tree from before the address check, so the save shows what it accepts */
			}

			$changes = array(
				'bad_to'       => array('email' => 'ops@example.com, bad@'),
				'bad_name_to'  => array('email' => 'Bob <bob@>'),
				'spaced_to'    => array('email' => 'not an email'),
				'bad_from'     => array('from_email' => 'bad@'),
				'two_from'     => array('from_email' => 'a@example.com, b@example.com'),
				'bad_bcc'      => array('bcc' => 'audit@example.com,,x@'),
				'garbage_time' => array('mailtime' => 'garbage'),
				'blank_time'   => array('mailtime' => ''),
				'count_zero'   => array('count' => '0'),
				'intrvl_zero'  => array('intrvl' => '0'),
				'intrvl_other' => array('intrvl' => '12'),
				'valid'        => array(),
				'graph_none'   => array('local_graph_id' => '0'),
				'host_none'    => array('item_type' => '5', 'host_id' => '0'),
				'host_any'     => array('item_type' => '5', 'host_id' => '-1'),
				'text_blank'   => array('item_type' => '2', 'item_text' => ' '),
				'graph_ok'     => array(),
				'host_ok'      => array('item_type' => '5'),
				'text_ok'      => array('item_type' => '2'),
				'tree_ok'      => array('item_type' => '3', 'local_graph_id' => '0', 'host_id' => '0', 'item_text' => ''),
			);

			probe_request(array_merge($case == 'report_save' ? $report : $report_item, $changes[$variant]));
			\FormProbe\reports_form_save();

			break;
		case 'tree_rule':
			probe_load('automation_tree_rules.php', 'automation_tree_rules_form_save');

			foreach (array('blank' => '', 'named' => 'probe') as $name => $value) {
				probe_request(array('save_component_automation_tree_rule' => '1', 'id' => '0', 'name' => $value, 'tree_id' => '1'));
				$GLOBALS['probe']['saves'] = array();
				\FormProbe\automation_tree_rules_form_save();
				$GLOBALS['probe']['out'][$name] = cacti_sizeof($GLOBALS['probe']['saves']);
			}

			break;
		case 'tree_rule_edit':
			function load_current_session_value($name, $session, $default) {
			}

			function cacti_count($value) {
				return cacti_sizeof($value);
			}

			$fields_automation_tree_rules_edit1 = array();

			cacti_fixture_source_function($root . '/lib/functions.php', 'sanitize_search_string', '');
			probe_load('automation_tree_rules.php', 'automation_tree_rules_edit');

			if ($variant == 'tree') {
				$pdo->exec('CREATE TABLE graph_tree (id INTEGER, name TEXT)');
				$pdo->exec("INSERT INTO graph_tree VALUES (1, 'Default Tree')");

				foreach (array('deleted' => '5', 'present' => '1') as $name => $tree_id) {
					probe_request(array('id' => '', 'name' => 'probe', 'tree_id' => $tree_id));

					try {
						\FormProbe\automation_tree_rules_edit();
					} catch (ProbeStop $e) {
					}

					$GLOBALS['probe']['out'][$name] = $GLOBALS['probe']['out']['fields']['tree_id']['none_value'] ?? null;
				}

				break;
			}

			probe_request(array('id' => '', 'name' => 'Linux <b>&"Hosts"', 'tree_id' => '1'));

			try {
				\FormProbe\automation_tree_rules_edit();
			} catch (ProbeStop $e) {
			}

			$GLOBALS['probe']['out'] = array('name' => $GLOBALS['probe']['out']['injected']['name']);

			break;
		case 'network':
			function automation_calculate_total_ips($net) {
				return 254;
			}

			probe_load('automation_networks.php', 'api_networks_save');

			foreach (array(
				'garbage_start' => array('start_at' => 'garbage'),
				'bad_dns'       => array('dns_servers' => 'not-an-ip'),
				'bad_dns_list'  => array('dns_servers' => '192.0.2.53, bad_name.example'),
				'no_dns'        => array('dns_servers' => ''),
				'valid'         => array(),
			) as $name => $change) {
				probe_request(array());
				$GLOBALS['probe']['saves'] = array();
				\FormProbe\api_networks_save(array_merge($network, $change));
				$GLOBALS['probe']['out'][$name] = array('saved' => cacti_sizeof($GLOBALS['probe']['saves']),
					'errors' => array_keys($_SESSION['sess_error_fields'] ?? array()));
			}

			break;
		case 'sites':
			probe_load('sites.php', 'form_save');

			foreach (array(
				'latitude'  => array('latitude' => '200'),
				'longitude' => array('longitude' => '-500'),
				'zoom'      => array('zoom' => '99'),
				'edge'      => array('latitude' => '-90', 'longitude' => '180', 'zoom' => '0'),
				'blank'     => array('latitude' => '', 'longitude' => '', 'zoom' => ''),
				'valid'     => array(),
			) as $name => $change) {
				probe_request(array_merge($site, $change));
				$GLOBALS['probe']['saves'] = array();
				\FormProbe\form_save();
				$GLOBALS['probe']['out'][$name] = array('saved' => cacti_sizeof($GLOBALS['probe']['saves']),
					'errors' => array_keys($_SESSION['sess_error_fields'] ?? array()));
			}

			break;
		case 'aggregate':
			function aggregate_transaction($operation) {
				return $operation();
			}

			probe_load('aggregate_templates.php', array('aggregate_form_save', 'aggregate_template_save'));

			/* the save checks the graph type against the types global_arrays.php offers */
			$locals = cacti_fixture_source_block($root . '/include/global_arrays.php', 'ProbeAggregateTypes', "/^(\\\$agg_graph_types = array\(.*?\n\);)/ms");

			$GLOBALS['agg_graph_types'] = $locals['agg_graph_types'];

			cacti_fixture_source_function($root . '/lib/api_aggregate.php', 'aggregate_validate_graph_type', '');

			probe_request(array('save_component_template' => '1', 'id' => '0', 'name' => '', 'graph_template_id_prev' => '1',
				'gprint_prefix' => '', 'graph_type' => '8', 'total' => '0', 'total_type' => '0', 'order_type' => '0'));
			\FormProbe\aggregate_form_save();

			break;
		case 'device':
			function api_device_quick_save(&$save) {
				return false;
			}

			$GLOBALS['probe_stop_on_save'] = true;

			probe_load('lib/api_device.php', 'api_device_save');

			foreach (array(
				'snmp_port_high'    => array('snmp_port' => '99999'),
				'snmp_port_zero'    => array('snmp_port' => '0'),
				'snmp_timeout_high' => array('snmp_timeout' => '99999999'),
				'snmp_timeout_zero' => array('snmp_timeout' => '0'),
				'ping_port_high'    => array('ping_port' => '70000'),
				'ping_retries_high' => array('ping_retries' => '9999999999'),
				'ping_timeout_high' => array('ping_timeout' => '4294967296'),
				'no_snmp_zero'      => array('snmp_version' => '0', 'snmp_port' => '0', 'snmp_timeout' => '0'),
				'ping_blank'        => array('ping_port' => '', 'ping_timeout' => ''),
				'edges'             => array('snmp_port' => '65535', 'snmp_timeout' => '16777215', 'ping_port' => '65535', 'ping_retries' => '4294967295'),
				'valid'             => array(),
				'v3_valid'          => $device_v3,
				'v3_auth_short'     => array_merge($device_v3, array('snmp_password' => 'authpw7')),
				'v3_priv_short'     => array_merge($device_v3, array('snmp_priv_passphrase' => 'privpw7')),
				'v3_priv_eight'     => array_merge($device_v3, array('snmp_priv_passphrase' => 'privpw78')),
				'v3_priv_empty'     => array_merge($device_v3, array('snmp_priv_passphrase' => '')),
				'v3_priv_none'      => array_merge($device_v3, array('snmp_priv_passphrase' => 'p1', 'snmp_priv_protocol' => '[None]')),
			) as $name => $change) {
				$values = array_merge($device, $change);
				probe_request(array());
				$GLOBALS['probe']['saves'] = $GLOBALS['probe']['messages'] = array();

				try {
					\FormProbe\api_device_save(0, 0, 'probe', 'probe.example.com', 'public', $values['snmp_version'], 'probe', $values['snmp_password'],
						$values['snmp_port'], $values['snmp_timeout'], '', AVAIL_PING, PING_TCP, $values['ping_port'],
						$values['ping_timeout'], $values['ping_retries'], '', $values['snmp_auth_protocol'], $values['snmp_priv_passphrase'],
						$values['snmp_priv_protocol'], '', '', 10, 1, 1, 1, '', '', -1);
				} catch (ProbeStop $e) {
				}

				$GLOBALS['probe']['out'][$name] = array('saved' => cacti_sizeof($GLOBALS['probe']['saves']),
					'errors' => array_keys($_SESSION['sess_error_fields'] ?? array()));

				if (strpos($name, 'v3_') === 0) {
					$GLOBALS['probe']['out'][$name]['messages'] = $GLOBALS['probe']['messages'];
				}
			}

			break;
		case 'global_form':
			include $root . '/include/global_form.php';

			$lengths = array();

			foreach (array('fields_data_input_edit', 'struct_data_source_item', 'struct_graph', 'struct_graph_item',
				'fields_host_template_edit', 'fields_manager_edit', 'struct_aggregate', 'struct_aggregate_graph',
				'struct_aggregate_template') as $variable) {
				foreach ($$variable as $field => $definition) {
					if (isset($definition['max_length'])) {
						$lengths[$variable][$field] = (int) $definition['max_length'];
					}
				}
			}

			$GLOBALS['probe']['out'] = array('lengths' => $lengths, 'manager_fields' => array_keys($fields_manager_edit));

			break;
		default:
			throw new RuntimeException('unknown scenario ' . $scenario);
	}
} catch (ProbeStop $e) {
}
