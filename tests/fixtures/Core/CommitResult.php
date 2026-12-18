<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs one unchanged function that saves in a transaction, with database calls
 * that succeed and a commit that succeeds or fails.
 *
 * Arguments: the scenario, and 1 or 0 for the result of the commit, or
 * "no begin" when the transaction does not start. Prints the result, the
 * transaction calls, the raised messages and the deleted settings.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

$config       = ['base_path' => $root];
$transactions = [];
$raised       = [];
$deleted      = [];
$result       = null;
$struct_graph = $struct_graph_item = [];

/* the rows of the statements that have to find something, by a part of the statement */
$rows = [
	'name LIKE "debounce'        => ['data' => [['name' => 'debounce_poller_down:7', 'value' => '1700000000']]],
	'FROM graph_template_input ' => [['id' => 3, 'name' => 'Color', 'description' => '', 'column_name' => 'color_id']],
	'FROM graph_templates '      => ['id' => 5, 'name' => 'Traffic', 'multiple' => ''],
	'FROM graph_local'           => ['id' => 10, 'graph_template_id' => 5, 'host_id' => 1, 'snmp_query_id' => 0, 'snmp_query_graph_id' => 0, 'snmp_index' => ''],
	'FROM graph_templates_graph' => ['title' => 'Traffic', 'title_cache' => 'Traffic', 'graph_template_id' => 5, 'local_graph_template_graph_id' => 1],
];

function commit_result_rows(string $sql) : array {
	$sql = preg_replace('/\s+/', ' ', $sql);

	foreach ($GLOBALS['rows'] as $part => $found) {
		if (strpos($sql, $part) !== false) {
			return $found;
		}
	}

	return [];
}

function db_begin_transaction() : bool {
	$GLOBALS['transactions'][] = 'begin';

	return $GLOBALS['argv'][2] !== 'no begin';
}

function db_commit_transaction() : bool {
	$GLOBALS['transactions'][] = 'commit';

	return $GLOBALS['argv'][2] === '1';
}

function db_rollback_transaction() : bool {
	$GLOBALS['transactions'][] = 'rollback';

	return true;
}

function db_execute(string $sql) : bool {
	return true;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	return true;
}

function db_install_execute(string $sql, array $params = []) : int {
	if (strpos($sql, 'DELETE FROM settings') === 0) {
		$GLOBALS['deleted'][] = $params[0];
	}

	return DB_STATUS_SUCCESS;
}

function db_install_fetch_assoc(string $sql) : array {
	return commit_result_rows($sql);
}

function db_install_add_column(string $table, array $column) : int {
	return DB_STATUS_SUCCESS;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return commit_result_rows($sql);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return commit_result_rows($sql);
}

function db_fetch_cell(string $sql) : string {
	return '1';
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	if (strpos($sql, 'FROM graph_local') !== false) {
		return 5;
	}

	/* no Graph Item Input is invalid */
	if (strpos($sql, 'FROM graph_template_input_defs') !== false) {
		return 0;
	}

	return strpos($sql, 'COUNT(*)') !== false ? 1 : false;
}

function sql_save(array $save, string $table) : int {
	return 20;
}

/* the copy and save paths check graph permissions since #10065; the probe user may see every graph */
function is_graph_allowed($local_graph_id, $user_id = 0) {
	return true;
}

function cacti_sizeof(mixed $array) : int {
	return is_array($array) ? count($array) : 0;
}

function cacti_log(string $message) : void {
}

function __(string $text) : string {
	return $text;
}

function raise_message(mixed $id) : void {
	$GLOBALS['raised'][] = $id;
}

/* the graph and data source saves check permissions since #10065; the probe user may change every one */
function graph_management_require_allowed($local_graph_id, $host_id = 0) {
}

function is_error_message() : bool {
	return false;
}

function get_nfilter_request_var(string $name) : mixed {
	return $_REQUEST[$name] ?? '';
}

function get_request_var(string $name) : mixed {
	return $_REQUEST[$name] ?? '';
}

function get_filter_request_var(string $name) : mixed {
	return $_REQUEST[$name] ?? '';
}

function isset_request_var(string $name) : bool {
	return isset($_REQUEST[$name]);
}

function isempty_request_var(string $name) : bool {
	return empty($_REQUEST[$name]);
}

function form_input_validate(mixed $value) : mixed {
	return $value;
}

function array_rekey(array $array) : array {
	return $array;
}

function get_hash_graph_template(int $id) : string {
	return 'hash';
}

function graph_template_input_column_is_allowed(string $column) : bool {
	return true;
}

function graph_template_input_value_is_allowed(string $column, mixed $value) : bool {
	return true;
}

function graph_template_input_relationships_are_valid(int $id, int $graph_template_id, array $items) : bool {
	return true;
}

function update_graph_title_cache(int $local_graph_id) : void {
}

function set_config_option(string $name, mixed $value) : void {
}

function admin_notification_register_known() : void {
}

function admin_notifications_available(bool $reset = false) : bool {
	return true;
}

function admin_notification_known() : array {
	return [];
}

function admin_notification_find(string $id) : array {
	return ['id' => 4];
}

function admin_notification_hash(string $id) : string {
	return 'hash of ' . $id;
}

function csrf_require_post() : void {
}

function set_default_action() : void {
}

function snmpagent_graphs_action_bottom(mixed $action) : void {
}

function api_plugin_hook_function(string $name, mixed $value) : mixed {
	return $value;
}

function sanitize_unserialize_selected_items(mixed $items) : mixed {
	return $items;
}

function cacti_count(mixed $array) : int {
	return cacti_sizeof($array);
}

function parse_validate_graph_template_id(string $name) : array {
	return ['graph_template_id' => 0, 'output_type_id' => 0];
}

function snmpagent_enabled() : bool {
	return true;
}

function snmpagent_cache_uninstall() : void {
}

function snmpagent_cache_init() : void {
}

function api_plugin_hook(string $name) : void {
	$GLOBALS['raised'][] = $name;
}

/* form_save() ends the request */
register_shutdown_function(function () : void {
	global $result, $transactions, $raised, $deleted;

	print json_encode(['result' => $result, 'transactions' => $transactions, 'raised' => $raised, 'deleted' => $deleted]);
});

$_SERVER['REQUEST_METHOD'] = 'POST';

switch ($argv[1]) {
	case 'upgrade':
		cacti_fixture_source_function($root . '/install/upgrades/1_2_32.php', 'upgrade_1_2_32_admin_notifications', '');
		upgrade_1_2_32_admin_notifications();

		break;
	case 'input save':
		$_REQUEST = ['save_component_input' => 1, 'graph_template_input_id' => 3, 'graph_template_id' => 5, 'name' => 'Color', 'description' => '', 'column_name' => 'color_id'];
		cacti_fixture_source_function($root . '/graph_templates_inputs.php', 'form_save', '');
		form_save();

		break;
	case 'input remove':
		$_REQUEST = ['id' => 3, 'graph_template_id' => 5];
		cacti_fixture_source_function($root . '/graph_templates_inputs.php', 'input_remove', '');
		input_remove();

		break;
	case 'graph inputs':
		$_REQUEST = ['save_component_input' => 1, 'local_graph_id' => 10, 'host_id' => 1];
		cacti_fixture_source_function($root . '/graphs.php', 'graph_access_check', '');
		cacti_fixture_source_function($root . '/graphs.php', 'form_save', '');
		form_save();

		break;
	case 'duplicate':
		cacti_fixture_source_function($root . '/lib/api_graph.php', 'api_duplicate_graph', '');
		$result = api_duplicate_graph(10, 0, '<graph_title> (1)');

		break;
	case 'duplicate graphs':
	case 'duplicate templates':
		[$page, $action] = $argv[1] == 'duplicate graphs' ? ['graphs.php', '3'] : ['graph_templates.php', '2'];
		$_REQUEST        = ['selected_items' => [10, 11], 'drp_action' => $action, 'title_format' => '<graph_title> (1)'];
		cacti_fixture_source_function($root . '/lib/api_graph.php', 'api_duplicate_graph', '');
		cacti_fixture_source_function($root . '/' . $page, 'form_actions', '');
		form_actions();

		break;
	case 'rebuild the agent':
		/* the page includes its libraries from the current directory */
		$directory = sys_get_temp_dir() . '/cacti_commit_' . getmypid();
		mkdir($directory . '/include', 0700, true);
		mkdir($directory . '/lib', 0700);
		chdir($directory);

		foreach (['include/auth', 'lib/api_data_source', 'lib/boost', 'lib/rrd', 'lib/clog_webapi', 'lib/poller', 'lib/utility'] as $library) {
			touch($library . '.php');
		}

		require $root . '/lib/mib_cache.php';

		cacti_fixture_source_function($root . '/lib/snmpagent.php', 'snmpagent_cache_install', '');
		cacti_fixture_source_function($root . '/lib/snmpagent.php', 'snmpagent_cache_rebuilt', '');
		$_REQUEST = ['action' => 'rebuild_snmpagent_cache'];

		require $root . '/utilities.php';

		break;
	case 'mib':
		require $root . '/lib/mib_cache.php';

		$result = (new MibCache())->install($root . '/mibs/CACTI-BOOST-MIB');

		break;
	case 'snmp agent':
		require $root . '/lib/mib_cache.php';

		cacti_fixture_source_function($root . '/lib/snmpagent.php', 'snmpagent_cache_install', '');
		$result = snmpagent_cache_install();

		break;
}
