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
 * Runs one host.php request through the unchanged action switch and handlers of the page, with
 * the unchanged permission functions of lib/auth.php reading an SQLite database. The device
 * functions behind the checks only record that the request reached them. A refused request ends
 * the process, so the verdict is printed on shutdown.
 *
 *   php DevicePagePermissionsProbe.php '{"user": 3, "request": {...}}'
 *
 * Devices: 10 permitted, 11 permitted and disabled, 12 permitted without graphs, 13 permitted
 * with one graph of a graph template that is not, 20 and 21 not permitted, 30 deleted; 99 has no
 * row. User 1 is an administrator, user 3 may use devices 10 to 13 and graph template 5, user 4
 * the same through a group, user 5 is allowed everything by a group, and user 6 everything but
 * device 20 and graph 2.
 *
 * "method" is the graph permission method, "fail" makes every query that contains the text fail,
 * "new_id" is the id a created device gets, and "ajax" marks a request of the page's scripts.
 */

namespace CactiDevicePagePermissionsProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require $root . '/include/global_constants.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$out      = ['reached' => [], 'messages' => [], 'location' => '', 'status' => ''];

ob_start();

register_shutdown_function(static function () : void {
	$GLOBALS['out']['output'] = ob_get_clean();

	print json_encode($GLOBALS['out'], JSON_THROW_ON_ERROR);
});

function reached(string $name, mixed ...$args) : void {
	$GLOBALS['out']['reached'][] = [$name, ...$args];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array|false {
	if (isset($GLOBALS['scenario']['fail']) && str_contains($sql, $GLOBALS['scenario']['fail'])) {
		return false;
	}

	$query = $GLOBALS['db']->prepare($sql);
	$query->execute($params);

	return $query->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_cell(string $sql) : mixed {
	return db_fetch_cell_prepared($sql);
}

function db_fetch_assoc(string $sql) : array|false {
	return db_fetch_assoc_prepared($sql);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array|false {
	$rows = db_fetch_assoc_prepared($sql, $params);

	return $rows === false ? false : ($rows[0] ?? []);
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return array_values(db_fetch_row_prepared($sql, $params) ?: [])[0] ?? false;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	reached(strtok(trim($sql), " \n"), ...array_map('intval', $params));

	return true;
}

function read_config_option(string $name) : string {
	return ['auth_method' => '1', 'graph_auth_method' => (string) ($GLOBALS['scenario']['method'] ?? 1)][$name] ?? '';
}

function read_user_setting(string $name, mixed $default = '', bool $force = false, int $user = 0) : mixed {
	return $name === 'hide_disabled' ? 'on' : $default;
}

function raise_message(mixed $id, string $message = '', int $level = 0) : void {
	$GLOBALS['out']['messages'][] = $id;
}

function header(string $line) : void {
	if (str_starts_with($line, 'HTTP/')) {
		$GLOBALS['out']['status'] = $line;
	} elseif (str_starts_with($line, 'Location: ')) {
		$GLOBALS['out']['location'] = substr($line, 10);
	}
}

function cacti_redirect(string $path) : never {
	header('Location: ' . $path);

	exit;
}

function htmle(mixed $text) : string {
	return (string) $text;
}

function form_continue_confirmation(array $form_data) : void {
	reached('confirm', $form_data['general']['item_array'], $form_data['general']['item_list']);
}

// the device form accepts every value
final class CactiForm {
	public function __construct(array $fields) {
	}

	public function named(string $name) : self {
		return $this;
	}

	public function submit() : object {
		return (object) ['error' => null, 'messages' => [], 'values' => ['snmp_version' => '2', 'description' => '', 'hostname' => '', 'disabled' => '', 'notes' => '', 'external_id' => '']];
	}
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

function __esc(string $text, mixed ...$args) : string {
	return $text;
}

function api_plugin_hook_function(string $name, mixed $data = null) : mixed {
	// a plugin reads the selection from the request again
	if ($name === 'device_action_execute') {
		reached($name, get_nfilter_request_var('selected_items'));
	}

	return $data;
}

function api_device_save(mixed $id) : int {
	reached('api_device_save', (int) $id);

	return (int) $id ?: (int) $GLOBALS['scenario']['new_id'];
}

function reports_add_devices(mixed $report_id, array $device_ids) : bool {
	reached('reports_add_devices', $device_ids);

	return true;
}

function get_device_records(mixed &$total_rows, int $rows) : array|false {
	return db_fetch_assoc("SELECT id, description FROM host WHERE deleted = '' ORDER BY id");
}

function shell_exec(string $command) : string {
	reached('reindex');

	return '';
}

// these functions do nothing the test looks at
foreach ([
	'top_header', 'bottom_footer', 'csrf_require_post', 'input_validate_input_number', 'add_tree_names_to_actions_array', 'snmpagent_device_action_bottom',
	'cacti_log', 'cacti_debug_backtrace', 'object_cache_get_totals', 'object_cache_update_totals', 'draw_hosts_filter', 'host_validate_vars', 'form_start',
	'cacti_escapeshellcmd', 'cacti_escapeshellarg', 'form_snmp_secret_value', 'automation_log', 'escape_page_action',
] as $name) {
	eval('namespace ' . __NAMESPACE__ . '; function ' . $name . '(mixed ...$args) : mixed { return ""; }');
}

// these functions record that the request reached them
foreach ([
	'host_edit', 'host', 'api_device_ping_device', 'enable_device_debug', 'disable_device_debug', 'push_out_host', 'run_data_query',
	'api_device_dq_add', 'api_device_dq_remove', 'api_device_dq_change', 'api_device_gt_remove', 'automation_hook_graph_template', 'automation_update_device',
	'api_device_enable_devices', 'api_device_disable_devices', 'api_device_change_options', 'api_device_clear_statistics',
	'api_device_sync_device_templates', 'api_device_remove_multi', 'api_tree_item_save',
] as $name) {
	eval('namespace ' . __NAMESPACE__ . '; function ' . $name . '(mixed ...$args) : mixed { reached(\'' . $name . '\', ...$args); return true; }');
}

$slices = [
	'lib/html_utility.php' => ['grv', 'gfrv', 'gnrv', 'srv', 'isrv', 'ierv', 'get_request_var', 'get_filter_request_var', 'get_nfilter_request_var', 'set_request_var', 'isset_request_var', 'isempty_request_var'],
	'lib/auth.php'         => ['get_manageable_devices', 'get_allowed_devices', 'get_allowed_devices_where', 'auth_valid_user', 'get_policies', 'get_policy_where', 'get_simple_device_perms', 'get_fully_simple_perms'],
	'lib/functions.php'    => ['sanitize_unserialize_selected_items', 'is_page_ajax', 'raise_ajax_permission_denied', 'cacti_strtolower', 'cacti_csv_needs_formula_guard'],
	'lib/database.php'     => ['db_in_params'],
	'host.php'             => ['form_save', 'form_actions', 'host_export', 'host_reindex', 'host_add_query', 'host_reload_query', 'host_remove_query', 'host_change_query', 'host_add_gt', 'host_remove_gt', 'host_denied_devices', 'host_require_manageable'],
];

foreach ($slices as $file => $functions) {
	foreach ($functions as $function) {
		\cacti_fixture_source_function($root . '/' . $file, $function, __NAMESPACE__);
	}
}

define('CACTI_PATH_CLI', '/cli');

$db = new \PDO('sqlite::memory:');

foreach ([
	"CREATE TABLE host (id INTEGER, description TEXT, disabled TEXT DEFAULT '', deleted TEXT DEFAULT '', host_template_id INTEGER DEFAULT 0)",
	"INSERT INTO host (id, description, disabled, deleted) VALUES (10, 'own', '', ''), (11, 'own disabled', 'on', ''), (12, 'own without graphs', '', ''), (13, 'own other template', '', ''), (20, 'other', '', ''), (21, 'other new', '', ''), (30, 'gone', '', 'on')",
	'CREATE TABLE graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER)',
	'INSERT INTO graph_local VALUES (1, 10, 5), (2, 20, 6), (3, 11, 5), (4, 13, 6), (5, 30, 5)',
	'CREATE TABLE graph_templates (id INTEGER)',
	'CREATE TABLE host_template (id INTEGER)',
	'CREATE TABLE graph_tree (id INTEGER, name TEXT)',
	'CREATE TABLE reports (id INTEGER, name TEXT, user_id INTEGER)',
	'CREATE TABLE host_snmp_cache (host_id INTEGER)',
	'CREATE TABLE host_snmp_query (host_id INTEGER, snmp_query_id INTEGER)',
	'INSERT INTO host_snmp_query SELECT id, 7 FROM host',
	'INSERT INTO host_snmp_query VALUES (99, 7)',
	'CREATE TABLE user_auth (id INTEGER, policy_graphs INTEGER, policy_trees INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)',
	'INSERT INTO user_auth VALUES (1, 1, 1, 1, 1), (3, 2, 2, 2, 2), (4, 2, 2, 2, 2), (5, 2, 2, 2, 2), (6, 1, 1, 1, 1)',
	'CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)',
	'INSERT INTO user_auth_perms VALUES (3, 10, 3), (3, 11, 3), (3, 12, 3), (3, 13, 3), (3, 30, 3), (3, 5, 4), (6, 20, 3), (6, 2, 1), (6, 6, 4)',
	'CREATE TABLE user_auth_group (id INTEGER, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_trees INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)',
	"INSERT INTO user_auth_group VALUES (1, 'all', 'on', 1, 1, 1, 1), (2, 'some', 'on', 2, 2, 2, 2)",
	'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
	'INSERT INTO user_auth_group_members VALUES (1, 5), (2, 4)',
	'CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)',
	'INSERT INTO user_auth_group_perms VALUES (2, 10, 3), (2, 11, 3), (2, 12, 3), (2, 13, 3), (2, 30, 3), (2, 5, 4)',
] as $sql) {
	$db->exec($sql);
}

$_CACTI_REQUEST = [];
$_REQUEST       = array_map(static fn (mixed $value) : mixed => is_int($value) ? (string) $value : $value, $scenario['request']) + ['action' => ''];

// the tests give the selection as a list, and the form sends it serialized
if (isset($_REQUEST['selected_items'])) {
	$_REQUEST['selected_items'] = serialize(array_map('strval', $_REQUEST['selected_items']));
}

$_POST    = $_REQUEST;
$_SESSION = ['sess_user_id' => $scenario['user']];

if (!empty($scenario['ajax'])) {
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
}

$actions = $fields_host_edit = $alignment = $graph_timespans = [];

\cacti_fixture_source_block($root . '/host.php', __NAMESPACE__, "/^(switch \\(grv\\('action'\\)\\) \\{\n.*?^\\}\n)/ms");
