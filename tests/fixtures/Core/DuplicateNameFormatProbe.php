<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\DuplicateNameFormat;

use RuntimeException;

/*
 * Runs one page's unchanged bulk-action handler up to the point where it hands
 * its dialogs to form_continue_confirmation(), and prints every textbox that
 * those dialogs offer. Only the database and the confirmation renderer are
 * replaced. DuplicateNameFormat.php runs one process per page, because most
 * handlers share the name form_actions().
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root  = dirname(__DIR__, 3);
$pages = require __DIR__ . '/DuplicateNameFormatPages.php';
$page  = $argv[1] ?? '';

if (!isset($pages[$page])) {
	throw new RuntimeException('unknown page');
}

require_once $root . '/include/global_constants.php';

// color_templates.php loads the aggregate API, which declares only functions.
define('CACTI_PATH_LIBRARY', $root . '/lib');

final class Confirmed extends RuntimeException {
}

// Reports name their items by type, host_templates.php by the list it acts on.
$_POST    = $page === 'reports' ? ['chk_reports_7' => 'on'] : ['chk_7' => 'on'];
$_REQUEST = ['drp_action' => '2', 'action_type' => 'templates'];
$_SESSION = [SESS_USER_ID => 1];
$actions  = [];

function grv(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}
function gnrv(string $name, mixed $default = '') : mixed {
	return grv($name, $default);
}
function gfrv(string $name, mixed ...$filter) : mixed {
	return grv($name);
}
function isrv(string $name) : bool {
	return isset($_REQUEST[$name]);
}
function input_validate_input_number(mixed $value, string $field = '') : void {
}
function cacti_sizeof(mixed $data) : int {
	return is_countable($data) ? count($data) : 0;
}
function cacti_count(mixed $data) : int {
	return cacti_sizeof($data);
}
function __(string $text, mixed ...$args) : string {
	return $text;
}
function __esc(string $text, mixed ...$args) : string {
	return htmlspecialchars($text, ENT_QUOTES);
}
function htmle(mixed $text) : string {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}
function html_escape(mixed $text) : string {
	return htmle($text);
}
function array_rekey(mixed $array, string $key, mixed $value) : array {
	return [];
}
function db_fetch_cell(string $sql) : string {
	return 'Fixture';
}
function db_fetch_cell_prepared(string $sql, array $params = []) : string {
	// the session user owns the selected report
	return str_contains($sql, 'SELECT user_id') ? '1' : 'Fixture';
}
function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['id' => 7, 'name' => 'Fixture', 'user_id' => 1];
}
function db_fetch_assoc(string $sql) : array {
	return [];
}
function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}
function read_config_option(string $name) : string {
	return '';
}
function api_plugin_hook_function(string $name, mixed $data = '') : mixed {
	return $data;
}
function reports_owner_authorized(mixed $owner) : bool {
	return true;
}
function is_reports_admin() : bool {
	return true;
}
function reports_reportit_available() : bool {
	return false;
}
function reports_page_actions() : array {
	return [];
}
function get_current_page() : string {
	return 'reports.php';
}
function get_reports_page() : string {
	return 'reports.php';
}
function generate_hash() : string {
	return str_repeat('a', 32);
}
function sql_save(array $data, string $table) : int {
	$GLOBALS['savedNames'][] = $data['name'];

	return 8;
}
function get_hash_automation(int $id, string $table) : string {
	return str_repeat('b', 32);
}
function db_execute_prepared(string $sql, array $params) : bool {
	return true;
}
function raise_message(string $key, string $text, int $level) : void {
	$GLOBALS['levels'][] = $level;
}
function form_continue_confirmation(array $form_data, string $plugin_hook = '', array $save = []) : void {
	$fields = [];

	foreach ($form_data['options'] as $action => $option) {
		foreach ($option['extra'] ?? [] as $name => $field) {
			if (($field['method'] ?? '') === 'textbox') {
				$fields[] = ['action' => $action, 'name' => $name, 'default' => (string) ($field['default'] ?? ''),
					'width'              => $field['width'] ?? null, 'size' => $field['size'] ?? null];
			}
		}
	}

	print json_encode(['page' => $GLOBALS['page'], 'fields' => $fields], JSON_THROW_ON_ERROR);

	throw new Confirmed();
}

\cacti_fixture_source_function($root . '/' . $pages[$page]['file'], $pages[$page]['handler'], __NAMESPACE__);

if ($page === 'automation_snmp') {
	\cacti_fixture_source_function($root . '/automation_snmp.php', 'automation_duplicate_snmp_option', __NAMESPACE__);

	// The source name "Fixture" takes seven characters after expansion.
	$prefix     = str_repeat('é', 93);
	$savedNames = [];
	$levels     = [];
	automation_duplicate_snmp_option(7, $prefix . '<name>');
	automation_duplicate_snmp_option(7, $prefix . '<name>1');
	automation_duplicate_snmp_option(7, str_repeat('x', 101));

	if ($savedNames !== [$prefix . 'Fixture'] || $levels !== [MESSAGE_LEVEL_INFO, MESSAGE_LEVEL_ERROR, MESSAGE_LEVEL_ERROR]) {
		throw new RuntimeException('Expected only the 100-character SNMP option name to be saved and both longer names to report errors.');
	}
}

$handler = __NAMESPACE__ . '\\' . $pages[$page]['handler'];

try {
	$handler();
} catch (Confirmed) {
	exit(0);
}

throw new RuntimeException($page . ' did not reach its confirmation dialog');
