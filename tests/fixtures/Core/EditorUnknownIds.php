<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Runs the real host, site, color and CDEF editors for an id that does not exist,
// and the device bulk actions that lift the execution time limit.

namespace CactiEditorUnknownIdsFixture;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

$GLOBALS['cacti_fixture_contract'] = [
	'name'      => 'editor-unknown-ids', 'complete' => false, 'assertions' => 0,
	'producers' => ['tests/fixtures/Core/EditorUnknownIds.php', 'tests/Helpers/FixtureCoverage.php', 'tests/Helpers/RequestCoverage.php'],
];

// Any notice or warning is a failure: the editors used to log "Undefined array key".
set_error_handler(static function (int $number, string $message) : bool {
	throw new RuntimeException('PHP reported: ' . $message);
});

class Redirect extends RuntimeException {
}

class CactiTableFilter {
	public function __construct(...$arguments) {
		$GLOBALS['trace']['filter_label'] = $arguments[0];
	}

	public function set_filter_array(array $filters) : void {
	}

	public function render() : void {
	}
}

class CactiForm {
	public function __construct(array $fields) {
	}

	public function named(string $name) : static {
		return $this;
	}

	public function withValues(array $values) : static {
		$GLOBALS['trace']['values'] = $values;

		return $this;
	}

	public function withoutFormTag() : static {
		return $this;
	}

	public function render() : void {
	}
}

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function __esc(string $text, mixed ...$args) : string {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES, 'UTF-8');
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function isrv(string $name) : bool {
	return isset($_REQUEST[$name]);
}

function ierv(string $name) : bool {
	return !isset($_REQUEST[$name]) || $_REQUEST[$name] === '' || $_REQUEST[$name] === '0';
}

function grv(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}

function gnrv(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}

function gfrv(string $name, int $filter = FILTER_VALIDATE_INT, array $options = []) : mixed {
	return isset($_REQUEST[$name]) ? filter_var($_REQUEST[$name], $filter, $options) : null;
}

function srv(string $name, mixed $value) : void {
	$_REQUEST[$name] = $value;
}

function read_config_option(string $name) : string {
	return '';
}

function db_fetch_row_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['trace']['lookups'][] = $params;

	return $GLOBALS['answer'];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}

function html_start_box(string $title, ...$arguments) : void {
	$GLOBALS['trace']['box_title'] ??= $title;
}

function html_end_box(...$arguments) : void {
}

function html_header(...$arguments) : void {
}

function form_start(...$arguments) : void {
}

function form_alternate_row(...$arguments) : void {
}

function form_end_row() : void {
}

function form_dropdown(...$arguments) : void {
}

function device_reindex_methods() : array {
	return [];
}

function htmle(mixed $text) : string {
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function form_save_button(...$arguments) : void {
}

function draw_cdef_preview(mixed $id) : void {
}

function inject_form_variables(array $fields, array $values) : array {
	$GLOBALS['trace']['values'] = $values;

	return $fields;
}

function draw_edit_form(array $form) : void {
}

function api_plugin_hook(string $hook) : void {
}

function snmp_auth_protocol_options(string $selected) : array {
	return [];
}

function snmp_priv_protocol_options(string $selected) : array {
	return [];
}

function snmp_md5_des_enabled() : bool {
	return true;
}

function device_javascript(bool $existing) : void {
	$GLOBALS['trace']['existing'] = $existing;
}

// Typed like the production function that raised the TypeError for a missing id.
function is_device_debug_enabled(int $host_id) : bool {
	return false;
}

function create_host_edit_filter(array $host, string $content = '') : array {
	$GLOBALS['trace']['filter_host'] = $host;
	is_device_debug_enabled($host['id']);

	return [];
}

// The device bulk actions.
function csrf_require_post() : void {
}

function sanitize_unserialize_selected_items(string $items) : array {
	return [1, 2];
}

function api_device_change_options(array $items, array $post) : void {
	$GLOBALS['trace']['limit'][] = ini_get('max_execution_time');
}

function api_device_sync_device_templates(array $items) : void {
	$GLOBALS['trace']['limit'][] = ini_get('max_execution_time');
}

function api_device_remove_multi(array $items, mixed $type) : void {
	$GLOBALS['trace']['limit'][] = ini_get('max_execution_time');
}

function snmpagent_device_action_bottom(array $arguments) : void {
}

function api_plugin_hook_function(string $hook, mixed $data = null) : mixed {
	return $data;
}

function header(string $value) : void {
	throw new Redirect($value);
}

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}

	$GLOBALS['cacti_fixture_contract']['assertions']++;
}

// Open an editor and return what it drew; a null or empty row is the answer for an id that does not exist.
function open(callable $editor, array $request, mixed $row) : array {
	$_REQUEST            = $request;
	$_SESSION            = [];
	$GLOBALS['answer']   = $row;
	$GLOBALS['trace']    = [];

	ob_start();

	try {
		$editor();
	} finally {
		ob_end_clean();
	}

	return $GLOBALS['trace'];
}

// Run a bulk action and return the execution time limit it saw.
function bulk(string $action) : array {
	$_REQUEST         = ['drp_action' => $action, 'selected_items' => serialize([1, 2])];
	$_POST            = [];
	$GLOBALS['trace'] = [];
	ini_set('max_execution_time', '30');

	try {
		form_actions();
	} catch (Redirect $redirect) {
		check($redirect->getMessage() === 'Location: host.php', 'bulk action ' . $action . ' returns to the device list');
	}

	return $GLOBALS['trace']['limit'] ?? [];
}

$GLOBALS['fields_site_edit']  = [];
$GLOBALS['fields_color_edit'] = [];
$GLOBALS['fields_cdef_edit']  = [];
$GLOBALS['cdef_item_types']   = [];
$GLOBALS['fields_host_edit']  = ['snmp_auth_protocol' => [], 'snmp_priv_protocol' => [], 'host_template_id' => []];

\cacti_fixture_source_function($root . '/lib/html_form.php', 'form_snmp_secret_fields', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html_form.php', 'form_snmp_secret_forget', __NAMESPACE__);
\cacti_fixture_source_function($root . '/host.php', 'host_edit', __NAMESPACE__);
\cacti_fixture_source_function($root . '/host.php', 'form_actions', __NAMESPACE__);
\cacti_fixture_source_function($root . '/sites.php', 'site_edit', __NAMESPACE__);
\cacti_fixture_source_function($root . '/color.php', 'color_edit', __NAMESPACE__);
\cacti_fixture_source_function($root . '/cdef.php', 'cdef_edit', __NAMESPACE__);

// An unknown device is the empty new device form, not a null id handed to the filter.
$trace = open(host_edit(...), ['id' => '99999999'], []);
check($trace['filter_host']['id'] === 0 && $trace['existing'] === false, 'unknown device opens as a new device');
check($_SESSION['cur_device_id'] === 0 && $trace['lookups'] === [['99999999']], 'unknown device is looked up and not remembered');
check($trace['filter_label'] === 'Device [new]', 'unknown device is labelled as new');

$trace = open(host_edit(...), ['id' => '99999999'], false);
check($trace['filter_host']['id'] === 0 && $_SESSION['cur_device_id'] === 0, 'a failed device lookup opens as a new device');

$trace = open(host_edit(...), [], []);
check($trace['filter_host']['id'] === 0 && !isset($trace['lookups']), 'device without an id opens as a new device');

$trace = open(host_edit(...), ['id' => '7'], ['id' => 7, 'description' => 'Core Router', 'snmp_version' => 2, 'availability_method' => AVAIL_SNMP]);
check($trace['filter_host']['id'] === 7 && $trace['existing'] === true && $_SESSION['cur_device_id'] === 7, 'known device opens for editing');
check($trace['filter_label'] === 'Device [edit: Core Router]', 'known device is labelled with its name');

foreach ([
	'site_edit'  => ['Site [new]', 'Site [edit: Main]', ['id' => 3, 'name' => 'Main']],
	'color_edit' => ['Colors [new]', 'Colors [edit: 00FF00]', ['id' => 3, 'hex' => '00FF00']],
	'cdef_edit'  => ['CDEF [new]', 'CDEF [edit: Total]', ['id' => 3, 'name' => 'Total']],
] as $editor => [$new, $edit, $row]) {
	$function = __NAMESPACE__ . '\\' . $editor;

	foreach ([[], false] as $missing) {
		$trace = open($function(...), ['id' => '99999999'], $missing);
		check($trace['box_title'] === $new && $trace['values'] === [], $editor . ' treats an unknown id as new');
	}

	$trace = open($function(...), [], $row);
	check($trace['box_title'] === $new && !isset($trace['lookups']), $editor . ' without an id is new and reads nothing');

	$trace = open($function(...), ['id' => '3'], $row);
	check($trace['box_title'] === $edit && $trace['values'] === $row, $editor . ' fills the form for a known id');
}

// The bulk actions that run long lift the limit with 0, which PHP documents as no limit.
foreach (['4', '7', '1'] as $action) {
	check(bulk($action) === ['0'], 'device action ' . $action . ' removes the execution time limit');
}

$GLOBALS['cacti_fixture_contract']['complete'] = true;

print "Editor unknown id fixture passed\n";
