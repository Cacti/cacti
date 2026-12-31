<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs one graphs.php, graphs_new.php, aggregate_graphs.php or data_sources.php request through
 * the unchanged action switch, form_save(), form_actions() and item functions of the page, with the
 * unchanged permission functions of lib/auth.php reading an SQLite database.
 * The pages, saves and bulk functions behind the checks only record that the
 * request reached them. A refused request ends the process, so the verdict is
 * printed on shutdown.
 *
 *   php ManagementAccessProbe.php '{"page": "graphs.php", "user": 3, "request": {...}}'
 *
 * With "serve" as the second argument the first one holds only the keys that
 * decide which functions exist (page, write, template, draw_item and list). The probe
 * loads them once, then reads one request a line from the standard input and
 * forks for each, so a request that exits ends only its fork. That needs the
 * pcntl and posix extensions.
 *
 * Devices: 10 permitted, 11 permitted and disabled, 20 not permitted, 30
 * deleted; 99 has no row. Graphs 1, 2, 3, 5 and 6 and data sources 1, 2, 3, 5
 * and 6 are on devices 10, 20, 11, 30 and 99. Graph 4 and data source 4 have no
 * device, and graph 7 is an aggregate graph without a device. User 1 is an
 * administrator, user 3 may use only devices 10 and 11 and graph 7, and user 5
 * is allowed everything by a group. User 6 is allowed everything but device 20
 * and graph 2.
 *
 * Data source items 21 to 24 and 28 belong to data sources 1 to 4 and 8, where 8
 * is on device 20, and item 29 belongs to a data template. Graph 1 holds item 21
 * and graph 2 item 22. Data source 9 is on device 12, which has no graphs and
 * which user 3 may use.
 *
 * Aggregate graph 7 is row 70 of the aggregate graphs. The tests add others with "sql".
 *
 * The scenario adds rows with "sql", lets a save go on to the rows it writes with
 * "write", runs the template change of lib/template.php with "template", offers the
 * graph template in "output_type" on the Change Graph Template confirmation, and
 * makes every query that contains the text in "fail" fail. With "saved_host" a save
 * also records its device. With "list" the aggregate graph lists and the New Graphs page run
 * up to the rows or the title they show.
 */

namespace CactiManagementAccessProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

define('CACTI_PATH_URL', '/');

$serving   = false;
$linesFile = '';

/* a line that no request ran must stay in the report as uncovered */
function merge_line_hits(array $report, string $file, array $hits) : array {
	foreach ($hits as $line => $hit) {
		$report[$file][$line] = max($hit, $report[$file][$line] ?? -2);
	}

	return $report;
}

/* registered before the coverage helper, which must not write a report for every fork */
register_shutdown_function(static function () : void {
	if ($GLOBALS['serving'] === 'parent') {
		return;
	}

	if (isset($GLOBALS['scenario']['fail'])) {
		$GLOBALS['out']['cached'] = $_SESSION[SESS_SIMPLE_PERMS] ?? [];
	}

	while (ob_get_level() > 0) {
		ob_end_clean();
	}

	if ($GLOBALS['serving'] === false) {
		print json_encode($GLOBALS['out'], JSON_THROW_ON_ERROR);

		return;
	}

	$map   = $GLOBALS['cacti_fixture_source_map'] ?? [];
	$lines = [];

	if (getenv('CACTI_PR_RAW_COVERAGE')) {
		foreach (xdebug_get_code_coverage() as $file => $hits) {
			if (!str_contains($file, "eval()'d")) {
				$lines = merge_line_hits($lines, $map[$file] ?? $file, $hits);
			}
		}
	}

	foreach (array_filter(array_keys($map), is_file(...)) as $file) {
		unlink($file);
	}

	$error = error_get_last();
	$fatal = $error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR));

	file_put_contents($GLOBALS['linesFile'], json_encode($lines, JSON_THROW_ON_ERROR));
	fwrite(STDOUT, json_encode($fatal ? ['error' => $error['message']] : ['verdict' => $GLOBALS['out']], JSON_THROW_ON_ERROR) . "\n");

	/* the shutdown functions that follow belong to the parent */
	posix_kill(getmypid(), SIGKILL);
});

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require $root . '/include/global_constants.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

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

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false) : bool {
	reached(strtok(trim($sql), " \n") . ($db_conn === false ? '' : ' on ' . $db_conn), array_map('intval', $params));

	return true;
}

function read_config_option(string $name) : string {
	return ['auth_method' => '1', 'graph_auth_method' => (string) ($GLOBALS['scenario']['method'] ?? 1)][$name] ?? '';
}

function read_user_setting(string $name, mixed $default = '', bool $force = false, int $user = 0) : mixed {
	return $name === 'hide_disabled' ? ($GLOBALS['scenario']['hide_disabled'] ?? 'on') : $default;
}

function raise_message(mixed $id, string $message = '', int $level = 0) : void {
	$GLOBALS['out']['messages'][] = $id;
}

function header(string $line) : void {
	$GLOBALS['out']['location'] = $line;
}

function cacti_redirect(string $path, array $params = []) : never {
	header('Location: ' . $path . ($params === [] ? '' : '?' . http_build_query($params)));

	exit;
}

function db_qstr(mixed $value) : string {
	return $GLOBALS['db']->quote((string) $value);
}

function get_total_row_data(int $user_id, string $sql, array $params = [], string $class = '') : int {
	return (int) db_fetch_cell_prepared($sql, $params);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_count(mixed $value) : int {
	return cacti_sizeof($value);
}

function api_plugin_hook_function(string $name, mixed $data = null) : mixed {
	/* a plugin reads the selection from the request again */
	if (str_starts_with((string) grv('drp_action'), 'plugin_')) {
		reached($name, gnrv('selected_items'));
	}

	return $data;
}

function array_rekey(array $rows, string $key, mixed $column) : array {
	return is_array($column) ? array_column($rows, null, $key) : array_column($rows, $column, $key);
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

function __n(string $singular, string $plural, int $number) : string {
	return $singular;
}

function htmle(mixed $text) : string {
	return (string) $text;
}

function get_graph_title(int $id) : string {
	return 'Graph ' . $id;
}

function get_data_source_title(int $id) : string {
	return 'Data Source ' . $id;
}

function get_common_graph_templates(array $graph) : string {
	return "SELECT '" . ($GLOBALS['scenario']['output_type'] ?? '1') . "' AS id, 'Template' AS name";
}

function form_continue_confirmation(array $form_data) : void {
	reached('confirm', $form_data['general']['item_array'], $form_data['general']['item_list']);

	if (gnrv('drp_action') == '1' && isset($form_data['options'][1]['extra'])) {
		$type = $form_data['options'][1]['extra']['delete_type'];

		reached('delete types', array_map(intval(...), isset($type['items']) ? array_values(array_column($type['items'], 'radio_value')) : array_keys($type['options'])));
	}
}

/* the saves go on to these functions, which end the request */
if (empty($scenario['write'])) {
	function parse_validate_graph_template_id(string $variable) : string {
		reached('save');

		exit;
	}
} else {
	\cacti_fixture_source_function($root . '/graphs.php', 'parse_validate_graph_template_id', __NAMESPACE__);
}

if ($scenario['page'] === 'aggregate_graphs.php') {
	\cacti_fixture_source_function($root . '/lib/template.php', 'template_row_belongs_to', __NAMESPACE__);
} else {
	function template_row_belongs_to(string $table, int $id, int $object_id, bool $live) : bool {
		if (!empty($GLOBALS['scenario']['write']) || str_starts_with(grv('action'), 'item_') || grv('action') === 'rrd_remove') {
			return true;
		}

		reached('save');

		exit;
	}
}

function sql_save(array $save, string $table) : int {
	if (!empty($GLOBALS['scenario']['write'])) {
		if ($table === 'graph_templates_item') {
			reached('item', (int) $save['id'], (int) $save['task_item_id']);
		} elseif ($table === 'graph_local' && (int) $save['id'] === 0) {
			reached('graph', (int) $save['host_id'], (int) $save['graph_template_id']);

			return 50;
		}

		return (int) $save['id'] ?: 1;
	}

	reached('save', ...(isset($GLOBALS['scenario']['saved_host']) ? [(int) $save['host_id']] : []));

	exit;
}

function create_complete_graph_from_template(int $graph_template_id, int $host_id) : array {
	reached('graph', $host_id, $graph_template_id);

	return ['local_graph_id' => 50, 'local_data_id' => [1]];
}

function html_graph_new_graphs(string $page, int $host_id, int $host_template_id, array $selected) : void {
	reached('form', $host_id, $selected);
}

function create_save_graph(int $host_id, string $form_type, int $form_id, array $selected, array $values) : void {
	reached('graph', $host_id, $form_type, $form_id);
}

function cacti_js_encode(mixed $value) : string {
	return '';
}

/* the connection to a remote data collector is its number */
function poller_push_to_remote_db_connect(int $device_or_poller, bool $is_poller = false) : string|false {
	return $is_poller ? 'poller ' . $device_or_poller : false;
}

if (empty($scenario['template'])) {
	function change_graph_template(int $local_graph_id, int|string $graph_template_id, bool $force = false) : bool {
		return true;
	}
} else {
	$struct_graph = $struct_graph_item = [];

	function db_get_table_column_types(string $table) : array {
		return array_fill_keys(['id', 'local_graph_id', 'graph_template_id', 'sequence', 'task_item_id', 'local_graph_template_item_id'], ['type' => 'int']);
	}

	function resequence_graphs(int $graph_template_id, int $local_graph_id = 0, bool $force = false) : bool {
		return true;
	}

	foreach (['change_graph_template', 'parse_graph_template_id', 'update_graph_data_source_output_type'] as $function) {
		\cacti_fixture_source_function($root . '/lib/template.php', $function, __NAMESPACE__);
	}
}

function is_error_message() : bool {
	return false;
}

function db_begin_transaction() : bool {
	return true;
}

function db_commit_transaction() : bool {
	return true;
}

/* form_save() names these classes through the imports of the page */
class CactiValidator {
	public static function validateInput(mixed $value, mixed ...$rules) : mixed {
		return $value;
	}

	public static function validateRrdGraphAxisInput(mixed $value, string $field) : mixed {
		return $value;
	}
}

eval('namespace ' . __NAMESPACE__ . '\\Assert; class Regex { public function __construct(string $pattern) {} } class NotBlank {}');

function form_input_validate(mixed $value, mixed ...$rules) : mixed {
	return $value;
}

function get_graph_group(int|string $id) : array {
	return [$id => [$id]];
}

function get_graph_parent(int|string $id, string $direction) : int {
	return 1;
}

function aggregate_prune_graphs(int $local_graph_id = 0) : void {
}

/* these functions only record that the request reached them */
foreach ([
	'top_header', 'bottom_footer', 'csrf_require_post', 'add_tree_names_to_actions_array', 'input_validate_input_number',
	'snmpagent_graphs_action_bottom', 'snmpagent_data_source_action_bottom', 'update_graph_title_cache', 'update_data_source_title_cache',
	'object_cache_get_totals', 'object_cache_update_totals', 'set_config_option', 'update_graph_data_query_cache', 'debug_log_insert', 'push_out_host', 'cacti_log', 'cacti_debug_backtrace', 'debug_log_clear',
] as $name) {
	eval('namespace ' . __NAMESPACE__ . '; function ' . $name . '(mixed ...$args) : void {}');
}

foreach ([
	'item', ...(empty($scenario['draw_edit']) ? ['graph_edit'] : []), 'move_graph_group', 'api_delete_graphs', 'api_graph_change_device', 'api_reapply_suggested_graph_title',
	'data_edit', 'ds_edit', 'data_sources', 'api_data_source_remove_multi', 'api_data_source_change_host', 'api_data_source_enable',
	'api_data_source_disable', 'api_reapply_suggested_data_source_data', 'api_graph_remove_multi', 'api_duplicate_graph',
	'api_aggregate_remove_multi', 'api_aggregate_convert_template', 'api_aggregate_create', 'api_aggregate_convert_to_graph',
	'api_aggregate_associate', 'api_aggregate_disassociate', 'reports_add_graphs', 'api_tree_item_save', 'run_data_query',
	'aggregate_graph_templates_graph_save', 'push_out_aggregates',
] as $name) {
	eval('namespace ' . __NAMESPACE__ . '; function ' . $name . '(mixed ...$args) : bool { reached(\'' . $name . '\', ...$args); return true; }');
}

function db_fetch_insert_id() : int {
	return 1;
}

if (!empty($scenario['write']) || !empty($scenario['draw_item'])) {
	function __esc(string $text, mixed ...$args) : string {
		return $text;
	}
}

if (empty($scenario['list'])) {
	foreach (['graphs', 'aggregate_graph', 'aggregate_items'] as $name) {
		eval('namespace ' . __NAMESPACE__ . '; function ' . $name . '() : void { reached(\'' . $name . '\'); }');
	}
} else {
	foreach (['draw_aggregate_filter', 'form_start', 'form_end', 'html_start_box', 'html_end_box', 'html_header_sort_checkbox', 'form_alternate_row', 'form_end_row', 'form_selectable_cell', 'form_selectable_ecell', 'draw_actions_dropdown', 'purge_old_graphs', 'validate_store_request_vars', 'form_hidden_box'] as $name) {
		eval('namespace ' . __NAMESPACE__ . '; function ' . $name . '(mixed ...$args) : void {}');
	}

	foreach (['get_order_string', 'title_trim', 'filter_value', 'validate_is_regex'] as $name) {
		eval('namespace ' . __NAMESPACE__ . '; function ' . $name . '(mixed ...$args) : string { return \'\'; }');
	}

	function __esc(string $text, mixed ...$args) : string {
		return vsprintf($text, $args);
	}

	function html_nav_bar(string $url, int $pages, int $page, int $rows, int $total_rows, mixed ...$args) : string {
		reached('rows', $total_rows);

		return '';
	}

	function form_checkbox_cell(string $title, int $id) : void {
		reached('row', $id);
	}

	/* the New Graphs page names its device in the title of the filter */
	function draw_graphs_new_filter(bool $render, string $label, mixed $host, array $queries) : never {
		reached('title', $label);

		exit;
	}

	class CactiTableFilter {
		public function __construct(mixed ...$args) {
		}

		public function set_filter_array(array $filters) : void {
		}

		public function render() : void {
		}
	}
}

/* the item editor itself runs when the scenario asks for it, up to the form it draws */
if (empty($scenario['draw_item'])) {
	function item_edit() : void {
		reached('item_edit');
	}
} else {
	$struct_graph_item = ['task_item_id' => []];

	function draw_item_filter(mixed ...$args) : void {
	}

	function validate_item_vars() : void {
	}

	function load_current_session_value(string $name, string $session, string $default) : void {
	}

	function kill_session_var(string $name) : void {
	}

	function form_start(string $action, string $id) : void {
	}

	function html_start_box(mixed ...$args) : void {
	}

	function draw_edit_form(array $form) : void {
		$field = $form['fields']['task_item_id'];

		reached('item_form', $field['form_id'], (string) strstr(preg_replace('/\s+/', ' ', $field['sql']), 'WHERE'));

		exit;
	}

	\cacti_fixture_source_function($root . '/graphs.php', 'item_edit', __NAMESPACE__);
}

$slices = [
	'lib/html_utility.php' => ['grv', 'gfrv', 'gnrv', 'srv', 'isrv', 'ierv', 'get_request_var', 'get_filter_request_var', 'get_nfilter_request_var', 'set_request_var', 'isset_request_var', 'isempty_request_var'],
	'lib/auth.php'         => ['is_graph_allowed', 'get_allowed_graphs', 'get_allowed_devices', 'get_allowed_devices_where', 'get_policies', 'get_policy_where', 'get_simple_graph_perms', 'get_simple_device_perms', 'get_fully_simple_perms', 'auth_valid_user', 'get_manageable_graphs', 'get_manageable_graphs_after_change', 'get_manageable_devices', 'get_manageable_data_sources'],
	'lib/functions.php'    => ['sanitize_unserialize_selected_items', 'cacti_unserialize'],
	'lib/database.php'     => ['db_in_params', 'array_to_sql_or'],
	'lib/graph_template_input.php' => ['graph_template_input_column_is_allowed', 'graph_template_input_value_is_allowed'],
	'graphs.php'           => ['get_current_graph_template', 'form_save', 'form_actions', 'item_movedown', 'item_moveup', 'item_remove', 'graph_management_allowed', 'graph_management_require_allowed', 'graph_management_require_save', 'graph_management_with_data_sources', 'graph_management_selected_items', 'graph_management_require_data_sources'],
	'graphs_new.php'       => ['form_save', 'host_new_graphs_save', 'store_get_selected_dq_index', 'new_graphs_require_allowed', 'new_graphs_require_device', 'new_graphs_get_default_device', 'host_reload_query', ...(empty($scenario['list']) ? [] : ['graphs'])],
	'aggregate_graphs.php' => ['form_save', 'form_save_aggregate', 'form_actions', 'item_movedown', 'item_moveup', 'item_remove', 'aggregate_graph_require_allowed', 'aggregate_graph_get_local_id', 'aggregate_graph_require_save', 'aggregate_graph_selected_items', 'aggregate_graph_where', ...(empty($scenario['list']) ? [] : ['aggregate_graph', 'aggregate_items']), ...(empty($scenario['draw_edit']) ? [] : ['graph_edit'])],
	'data_sources.php'     => ['form_save', 'form_actions', 'ds_rrd_add', 'ds_rrd_remove', 'ds_enable', 'ds_disable', 'data_source_authorized', 'data_source_require_authorized', 'data_sources_with_manageable_graphs'],
];

if (!empty($scenario['draw_edit'])) {
	array_push($slices['lib/html_utility.php'], 'validate_redirect_url', 'cacti_redirect_host_key');
	array_push($slices['lib/functions.php'], 'is_urlencoded', 'sanitize_uri');
}

foreach (array_diff(['graphs.php', 'graphs_new.php', 'aggregate_graphs.php', 'data_sources.php'], [$scenario['page']]) as $page) {
	unset($slices[$page]);
}

foreach ($slices as $file => $functions) {
	foreach ($functions as $function) {
		\cacti_fixture_source_function($root . '/' . $file, $function, __NAMESPACE__);
	}
}

if (($argv[2] ?? '') === 'serve') {
	$serving   = 'parent';
	$linesFile = tempnam(sys_get_temp_dir(), 'cacti-lines-');

	while (($line = fgets(STDIN)) !== false) {
		$child = pcntl_fork();

		if ($child === 0) {
			$serving  = 'child';
			$scenario = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

			break;
		}

		if ($child < 0) {
			throw new \RuntimeException('Cannot fork for a request');
		}

		pcntl_waitpid($child, $status);

		/* RequestCoverage.php adds these lines to the report of this process */
		foreach (json_decode((string) file_get_contents($linesFile), true) ?: [] as $file => $lines) {
			$cacti_fixture_request_coverage = merge_line_hits($cacti_fixture_request_coverage ?? [], $file, $lines);
		}
	}

	if ($serving === 'parent') {
		unlink($linesFile);

		exit;
	}
}

$out      = ['reached' => [], 'messages' => [], 'location' => ''];
$db       = new \PDO('sqlite::memory:');

$_CACTI_REQUEST = [];
$_REQUEST       = array_map(static fn (mixed $value) : mixed => is_int($value) ? (string) $value : $value, $scenario['request']);

/* the tests give the selection as JSON, and the form sends it serialized */
if (isset($_REQUEST['selected_items'])) {
	$_REQUEST['selected_items'] = serialize(array_map(strval(...), json_decode($_REQUEST['selected_items'], true, 512, JSON_THROW_ON_ERROR)));
}

if (isset($scenario['referer'])) {
	$_SERVER['SERVER_NAME']  = 'cacti.example';
	$_SERVER['HTTP_REFERER'] = $scenario['referer'];
}

$_POST          = $_REQUEST;
$_SESSION       = [SESS_USER_ID => $scenario['user']] + ($scenario['session'] ?? []);
$actions        = $agg_item_actions = [];
$struct_aggregate = $alignment = $graph_timespans = [];
$graph_item_types = [4 => 'AREA'];

$db->sqliteCreateFunction('IF', static fn (mixed $test, mixed $yes, mixed $no) : mixed => $test ? $yes : $no, 3);
$db->sqliteCreateFunction('CONCAT_WS', static fn (string $glue, mixed ...$parts) : string => implode($glue, array_filter($parts, static fn (mixed $part) : bool => $part !== null)));

foreach ([
	"CREATE TABLE host (id INTEGER, description TEXT, hostname TEXT DEFAULT '', disabled TEXT DEFAULT '', deleted TEXT DEFAULT '', site_id INTEGER DEFAULT 0, location TEXT, host_template_id INTEGER DEFAULT 0, poller_id INTEGER DEFAULT 1)",
	"INSERT INTO host (id, description, disabled, deleted) VALUES (10, 'own', '', ''), (11, 'own disabled', 'on', ''), (12, 'own without graphs', '', ''), (20, 'other', '', ''), (30, 'gone', '', 'on')",
	'CREATE TABLE graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER DEFAULT 0, snmp_query_id INTEGER DEFAULT 0, snmp_index TEXT)',
	'INSERT INTO graph_local (id, host_id) VALUES (1, 10), (2, 20), (3, 11), (4, 0), (5, 30), (6, 99), (7, 0)',
	'CREATE TABLE graph_templates_graph (local_graph_id INTEGER, title_cache TEXT, width INTEGER, height INTEGER, id INTEGER DEFAULT 1, graph_template_id INTEGER DEFAULT 0, local_graph_template_graph_id INTEGER DEFAULT 1)',
	"INSERT INTO graph_templates_graph (local_graph_id, title_cache, width, height) SELECT id, CONCAT_WS('', 'Graph ', id), 1, 1 FROM graph_local",
	'CREATE TABLE graph_templates_item (id INTEGER, local_graph_id INTEGER, graph_template_id INTEGER, sequence INTEGER, task_item_id INTEGER, local_graph_template_item_id INTEGER DEFAULT 0)',
	'INSERT INTO graph_templates_item (id, local_graph_id, graph_template_id, sequence, task_item_id) VALUES (101, 1, 0, 9, 21), (102, 2, 0, 9, 22)',
	'CREATE TABLE data_template_data (local_data_id INTEGER, name_cache TEXT, id INTEGER DEFAULT 0, data_input_id INTEGER DEFAULT 0, data_template_id INTEGER DEFAULT 0, name TEXT)',
	'CREATE TABLE data_template_rrd (id INTEGER, local_data_id INTEGER, data_source_name TEXT)',
	'INSERT INTO data_template_rrd (id, local_data_id) VALUES (21, 1), (22, 2), (23, 3), (24, 4), (28, 8), (29, 0)',
	'CREATE TABLE data_input_fields (id INTEGER, data_input_id INTEGER, input_output TEXT, type_code TEXT, sequence INTEGER)',
	'CREATE TABLE data_input_data (data_template_data_id INTEGER, data_input_field_id INTEGER, value TEXT)',
	'CREATE TABLE snmp_query (id INTEGER, name TEXT)',
	'CREATE TABLE host_snmp_query (host_id INTEGER, snmp_query_id INTEGER)',
	'CREATE TABLE snmp_query_graph (id INTEGER, snmp_query_id INTEGER, graph_template_id INTEGER)',
	'INSERT INTO snmp_query_graph VALUES (77, 1, 5), (78, 1, 6)',
	'CREATE TABLE aggregate_graphs (id INTEGER, local_graph_id INTEGER, aggregate_template_id INTEGER DEFAULT 0, graph_template_id INTEGER DEFAULT 0, title_format TEXT)',
	'INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (70, 7)',
	'CREATE TABLE aggregate_graphs_items (aggregate_graph_id INTEGER, local_graph_id INTEGER)',
	'CREATE TABLE aggregate_graph_templates (id INTEGER, name TEXT)',
	'CREATE TABLE graph_template_input (id INTEGER, graph_template_id INTEGER, column_name TEXT)',
	"INSERT INTO graph_template_input VALUES (51, 5, 'task_item_id'), (61, 6, 'task_item_id')",
	'CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER)',
	'INSERT INTO graph_template_input_defs VALUES (51, 501), (61, 501)',
	'CREATE TABLE data_local (id INTEGER, host_id INTEGER, data_template_id INTEGER DEFAULT 0)',
	'INSERT INTO data_local (id, host_id) SELECT id, host_id FROM graph_local WHERE id < 7',
	'INSERT INTO data_local (id, host_id) VALUES (8, 20), (9, 12)',
	'CREATE TABLE graph_templates (id INTEGER, name TEXT)',
	'CREATE TABLE host_template (id INTEGER, name TEXT)',
	'CREATE TABLE sites (id INTEGER, name TEXT)',
	'CREATE TABLE graph_tree (id INTEGER, name TEXT)',
	'CREATE TABLE data_template (id INTEGER, name TEXT)',
	'CREATE TABLE user_auth (id INTEGER, policy_graphs INTEGER, policy_trees INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)',
	'INSERT INTO user_auth VALUES (1, 1, 1, 1, 1), (3, 2, 2, 2, 2), (5, 2, 2, 2, 2), (6, 1, 1, 1, 1)',
	'CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)',
	'INSERT INTO user_auth_perms VALUES (3, 10, 3), (3, 11, 3), (3, 12, 3), (3, 7, 1), (6, 20, 3), (6, 2, 1)',
	'CREATE TABLE user_auth_group (id INTEGER, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_trees INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)',
	'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
	'CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)',
	"INSERT INTO user_auth_group VALUES (1, 'all', 'on', 1, 1, 1, 1)",
	'INSERT INTO user_auth_group_members VALUES (1, 5)',
	...$scenario['sql'] ?? [],
] as $sql) {
	$db->exec($sql);
}

/* the lists print around their rows, and the verdict must stay the only output */
if (!empty($scenario['list'])) {
	ob_start(static fn () : string => '');
}

/* graph_edit() draws the Items tab after the rest of its page */
if (grv('action') === 'list_items') {
	aggregate_items();

	exit;
}

\cacti_fixture_source_block($root . '/' . $scenario['page'], __NAMESPACE__, "/^(switch \\(grv\\('action'\\)\\) \\{\n.*?^\\}\n)/ms");
