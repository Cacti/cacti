<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\BulkActionPostOnly;

/*
 * Router for `php -S`, driven by BulkActionPostOnly.php. Each request runs one
 * page's unchanged bulk-action handler behind the real session, the real
 * include/csrf.php and the real csrf_require_post(). Only the database and the
 * API calls a handler makes after the guard are replaced; they record what the
 * handler would have changed, and that record is the response body.
 */

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

// Each request is a separate process, so it reports to its own file and the
// driver merges them into the coverage file the runner asked for.
$coverage = getenv('CACTI_BULK_ACTION_COVERAGE');

if ($coverage !== false && $coverage !== '') {
	putenv('CACTI_COVERAGE_FILE=' . $coverage . '/' . bin2hex(random_bytes(8)) . '.json');
}
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/include/vendor/autoload.php';
define('CACTI_WEB', true);
define('CACTI_PATH_LIBRARY', $root . '/lib');
define('CACTI_PATH_INCLUDE', $root . '/include');
define('CACTI_PATH_URL', '/');
require $root . '/include/csrf.php';
require_once $root . '/lib/PackageListFilter.php';
class_alias(\PackageListFilter::class, __NAMESPACE__ . '\\PackageListFilter');

session_start();
$_SESSION[SESS_USER_ID] = 1;

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/token') {
	print \csrf_guard()->token();

	exit;
}

$pages = require __DIR__ . '/BulkActionPostOnlyPages.php';
$page  = basename((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '.php');

if (!isset($pages[$page])) {
	http_response_code(404);
	exit;
}

\cacti_fixture_source_function($root . '/lib/database.php', 'db_in_params', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'sanitize_unserialize_selected_items', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/reports.php', 'reports_unserialize_selected_items', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/reports.php', 'reports_owner_authorized', __NAMESPACE__);

// layouts.php reads its request through the typed accessors, so those run
// unchanged too, over the request stand-ins below.
foreach (['request_present_value', 'request_string', 'request_enum'] as $accessor) {
	\cacti_fixture_source_function($root . '/lib/html_utility.php', $accessor, __NAMESPACE__);
}
\cacti_fixture_source_function($root . '/' . $pages[$page]['file'], $pages[$page]['handler'], __NAMESPACE__);

// A page that validates the action against the list its entry point offers.
if (isset($pages[$page]['actions'])) {
	$GLOBALS['actions'] = $pages[$page]['actions'];
}

$GLOBALS['changes'] = [];

register_shutdown_function(static function () : void {
	print json_encode(['changes' => $GLOBALS['changes']], JSON_THROW_ON_ERROR);
});

function record(string $call, array $args) : void {
	$GLOBALS['changes'][] = [str_replace(__NAMESPACE__ . '\\', '', $call), json_encode($args)];
}

function grv(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}

function gnrv(string $name, mixed $default = '') : mixed {
	return grv($name, $default);
}

function gfrv(string $name, mixed ...$filter) : mixed {
	return grv($name);
}

function get_nfilter_request_var(string $name, mixed $default = '') : mixed {
	return grv($name, $default);
}

function get_filter_request_var(string $name, mixed ...$filter) : mixed {
	return grv($name);
}

function isrv(string $name) : bool {
	return isset($_REQUEST[$name]);
}

function isset_request_var(string $name) : bool {
	return isrv($name);
}

function srv(string $name, mixed $value) : void {
	$_REQUEST[$name] = $value;
}

function set_request_var(string $name, mixed $value) : void {
	srv($name, $value);
}

function die_html_input_error(mixed $variable = null, mixed $value = null, string $message = '') : void {
	throw new \RuntimeException('Validation error for ' . $variable);
}

function input_validate_input_number(mixed $value, string $field = '') : void {
	if (!is_numeric($value)) {
		throw new \RuntimeException('Unexpected identifier in ' . $field);
	}
}

function cacti_sizeof(mixed $data) : int {
	return is_countable($data) ? count($data) : 0;
}

function cacti_count(mixed $data) : int {
	return cacti_sizeof($data);
}

function array_to_sql_or(array $items, string $column) : string {
	return $column . ' IN (' . implode(',', array_map('intval', $items)) . ')';
}

function array_rekey(mixed $array, string $key, mixed $value) : array {
	return [];
}

function db_execute(string $sql) : bool {
	record('db_execute', [$sql]);

	return true;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	record('db_execute_prepared', [$sql, $params]);

	return true;
}

function db_fetch_cell(string $sql) : string {
	return '';
}

function db_fetch_cell_prepared(string $sql, array $params = []) : string {
	// The selected report exists and belongs to the session user, so its bulk action is authorized.
	return str_contains($sql, 'SELECT user_id FROM reports') ? (string) $_SESSION[SESS_USER_ID] : '';
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return [];
}

function db_fetch_assoc(string $sql) : array {
	return [];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}

function db_table_exists(string $table) : bool {
	return false;
}

function reports_reportit_available() : bool {
	return false;
}

function reports_page_actions() : array {
	return [];
}

function is_reports_admin() : bool {
	return true;
}

function cdef_is_in_use(int $id, array $ids) : bool {
	return false;
}

function data_source_authorized(int $id) : bool {
	return true;
}

function api_plugin_hook_function(string $name, mixed $data = '') : mixed {
	return $data;
}

function header(string $value) : void {
}

function cacti_redirect(string $url) : void {
	exit;
}

function raise_message(mixed ...$args) : void {
}

function is_error_message() : bool {
	return false;
}

function read_config_option(string $name) : string {
	return '';
}

function set_config_option(string $name, mixed $value) : void {
}

function cacti_log(mixed ...$args) : void {
}

function automation_log(mixed ...$args) : void {
}

function get_username(int $id) : string {
	return 'fixture';
}

function log_user_action(mixed ...$args) : void {
}

function force_session_data() : void {
}

function get_reports_page() : string {
	return 'reports.php';
}

function snmpagent_data_source_action_bottom(mixed ...$args) : void {
}

function snmpagent_graphs_action_bottom(mixed ...$args) : void {
}

function snmpagent_device_action_bottom(mixed ...$args) : void {
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

// The mutating API calls reached by the action each page is sent.
function api_aggregate_remove_multi(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function api_networks_remove(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function api_data_input_remove(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function data_query_remove(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function api_data_source_enable(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function api_delete_graphs(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function api_device_disable_devices(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function filter_layouts_delete(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function package_key_remove(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function repo_disable(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function user_disable(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

function user_group_remove(mixed ...$args) : void {
	record(__FUNCTION__, $args);
}

// sites.php delegates the bulk delete to the service lib/sites.php assembles.
final class SiteService {
	public function delete(array $ids) : bool {
		record('SiteService::delete', [$ids]);

		return true;
	}
}

function site_service() : SiteService {
	return new SiteService();
}

// gprint_presets.php delegates the bulk delete to the service lib/gprint.php assembles.
final class GprintPresetService {
	public function delete(array $ids) : bool {
		record('GprintPresetService::delete', [$ids]);

		return true;
	}
}

function gprint_preset_service() : GprintPresetService {
	return new GprintPresetService();
}

final class AbstractLoginProvider {
	public static function disableById(int $id) : void {
		record('AbstractLoginProvider::disableById', [$id]);
	}
}

$handler = __NAMESPACE__ . '\\' . $pages[$page]['handler'];
$handler();
