<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace CactiAutomationNetworksListFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';

foreach (['networks', 'networks_filter', 'get_networks'] as $function) {
	cacti_fixture_source_function($root . '/automation_networks.php', $function, __NAMESPACE__);
}

final class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return '';
	}
}

function __(string $text, mixed ...$args) : string {
	return $args ? vsprintf($text, $args) : $text;
}

function __esc(string $text, mixed ...$args) : string {
	return __($text, ...$args);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function get_request_var(string $name, mixed $default = '') : mixed {
	return $GLOBALS['networks_request'][$name] ?? $default;
}

function isset_request_var(string $name) : bool {
	return isset($GLOBALS['networks_request'][$name]);
}

function html_escape_request_var(string $name) : string {
	return htmlspecialchars((string) get_request_var($name));
}

function html_escape(mixed $value) : string {
	return htmlspecialchars((string) $value);
}

function validate_store_request_vars(array $filters, string $session) : void {
}

function set_page_refresh(array $refresh) : void {
}

function read_config_option(string $name) : string {
	return '30';
}

function get_order_string() : string {
	return 'ORDER BY name';
}

function db_qstr(string $value) : string {
	return "'" . $value . "'";
}

function db_fetch_assoc(string $sql) : array {
	return $GLOBALS['networks_rows'];
}

function db_fetch_cell(string $sql) : int {
	return count($GLOBALS['networks_rows']);
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	return 0;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return [];
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	return true;
}

function number_format_i18n(mixed $value) : string {
	return (string) $value;
}

function html_start_box(mixed ...$args) : void {
}

function html_end_box(mixed ...$args) : void {
}

function html_nav_bar(mixed ...$args) : string {
	return '';
}

function html_header_sort_checkbox(mixed ...$args) : void {
}

function form_start(mixed ...$args) : void {
}

function form_end(mixed ...$args) : void {
}

function form_alternate_row(mixed ...$args) : void {
}

function form_end_row() : void {
}

function form_checkbox_cell(mixed ...$args) : void {
}

function form_selectable_ecell(mixed ...$args) : void {
}

function form_selectable_cell(string $contents, mixed $id, string $width = '', string $style = '') : void {
	$GLOBALS['networks_cells'][] = $contents;
}

function draw_actions_dropdown(mixed ...$args) : void {
}

function networks_row(array $values) : array {
	return $values + ['id' => 1, 'name' => 'Lab', 'data_collector' => 'Main', 'enabled' => 'on', 'sched_type' => '2', 'total_ips' => 4,
		'threads' => 1, 'last_runtime' => 1.5, 'up_hosts' => 0, 'snmp_hosts' => 0, 'next_start' => '0000-00-00 00:00:00',
		'start_at' => '2026-01-01 09:00:00', 'last_started' => '0000-00-00 00:00:00'];
}

/** Renders the list for the given rows; returns the page output and the cells printed for the first network. */
function networks_render(array $rows) : array {
	$GLOBALS['networks_rows']    = $rows;
	$GLOBALS['networks_cells']   = [];
	$GLOBALS['networks_request'] = ['rows' => '-1', 'page' => '1', 'filter' => '', 'refresh' => '20',
		'sort_column' => 'name', 'sort_direction' => 'ASC'];
	$GLOBALS['item_rows']        = [10 => '10', 20 => '20'];
	$GLOBALS['network_actions']  = [];

	ob_start();

	try {
		networks();
	} finally {
		$html = (string) ob_get_clean();
	}

	return [$html, $GLOBALS['networks_cells']];
}

/** Position of each pattern in the text, in the order given; fails if one is missing or out of order. */
function networks_tokens_in_order(string $html, array $patterns) : bool {
	$offset = 0;

	foreach ($patterns as $pattern) {
		if (!preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $offset)) {
			return false;
		}

		$offset = $match[0][1] + strlen($match[0][0]);
	}

	return true;
}

test('the Networks filter has a Rows control', function () {
	[$html] = networks_render([]);

	expect($html)->toMatch('/<select\s+id=[\'"]rows[\'"]/')
		->and($html)->toMatch('/<select\s+id=[\'"]refresh[\'"]/')
		->and($html)->not->toMatch('/<select\s+id=[\'"]network[\'"]/');
});

test('the Networks filter binds the Rows change when the page loads', function () {
	[$html] = networks_render([]);

	// A browser is not available here, so the inline script is checked for its shape: the ready
	// callback opens, and inside it the Rows and Refresh controls get a change handler that
	// applies the filter. Whitespace and quote style are free.
	// (?:(?!\}\);).)*? stays inside the ready callback: it may not pass a closing "});" first
	expect($html)->toMatch('/\$\(\s*function\s*\(\s*\)\s*\{(?:(?!\}\);).)*?\$\(\s*[\'"]#rows,\s*#refresh[\'"]\s*\)\s*\.on\(\s*[\'"]change[\'"][^;]*?applyFilter\(\)/s')
		->and(networks_tokens_in_order($html, [
			'/function\s+applyFilter\s*\(/',
			'/\$\(\s*function\s*\(\s*\)\s*\{/',
		]))->toBeTrue();
});

test('the Networks list prints a network with no start time without a null deprecation', function () {
	$deprecations = [];
	set_error_handler(static function (int $errno, string $message) use (&$deprecations) : bool {
		$deprecations[] = $message;

		return true;
	}, E_DEPRECATED);

	try {
		[, $cells] = networks_render([networks_row(['start_at' => null])]);
	} finally {
		restore_error_handler();
	}

	expect($deprecations)->toBe([])
		->and($cells[8])->toBe('');
});

test('the Networks list shows the start time, the next start or N/A', function (array $values, string $expected) {
	[, $cells] = networks_render([networks_row($values)]);

	expect($cells[8])->toBe($expected);
})->with([
	'first run uses start_at' => [[], '2026-01-01 09:00'],
	'later run uses next_start' => [['next_start' => '2026-02-03 04:05:06'], '2026-02-03 04:05'],
	'no start time' => [['start_at' => null], ''],
	'disabled' => [['enabled' => ''], 'N/A'],
	'manual' => [['sched_type' => '1'], 'N/A'],
]);
