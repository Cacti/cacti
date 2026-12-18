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

namespace CactiAutomationMatchingHostsPagingFixture;

/*
 * The rule pages' matching device list uses its own 'paged' and 'rowsd'
 * request variables. validate_store_request_vars() only corrects 'page' and
 * 'rows', so the list has to keep both usable in its LIMIT clause itself.
 * The 'page' variable of the other lists is corrected centrally.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
cacti_fixture_source_function($root . '/lib/html_utility.php', 'validate_store_request_vars', __NAMESPACE__);

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(mixed ...$args) : void {
}

function isset_request_var(string $name) : bool {
	return isset($_REQUEST[$name]);
}

function unset_request_var(string $name) : void {
	unset($_REQUEST[$name]);
}

function isempty_request_var(string $name) : bool {
	return empty($_REQUEST[$name]);
}

function get_request_var(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}

function get_nfilter_request_var(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}

function set_request_var(string $name, mixed $value) : void {
	$_REQUEST[$name] = $value;
}

function check_changed(string $request, string $session) : int {
	return 0;
}

function kill_session_var(string $name) : void {
}

function html_filter_accepts_array(mixed ...$args) : bool {
	return false;
}

function die_html_input_error(mixed ...$args) : void {
	throw new \RuntimeException('input error');
}

function get_current_page(bool $basename = true) : string {
	return 'automation_graph_rules.php';
}

function validate_sort_column(mixed $column, string $page) : string {
	return (string) $column;
}

function update_order_string() : void {
}

function read_config_option(string $name) : mixed {
	return 30;
}

function matching_hosts_paging(array $request) : array {
	$_REQUEST = $request;
	$_SESSION = [];

	$vars = cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/lib/api_automation.php',
		__NAMESPACE__,
		"/(\t\\\$filters = array\(\n\t\t'rowsd'.*?\t\t\\\$rows = get_request_var\('rowsd'\);\n\t\}\n)/s"
	);

	return [(int) get_request_var('paged'), (int) $vars['rows']];
}

test('the matching device list keeps a usable page and row count', function (array $request, array $expected) {
	expect(matching_hosts_paging($request))->toBe($expected);
})->with([
	'defaults'      => [[], [1, 30]],
	'second page'   => [['paged' => '2', 'rowsd' => '50'], [2, 50]],
	'page zero'     => [['paged' => '0'], [1, 30]],
	'negative page' => [['paged' => '-4'], [1, 30]],
	'zero rows'     => [['rowsd' => '0'], [1, 30]],
	'negative rows' => [['rowsd' => '-5'], [1, 30]],
]);

test('validate_store_request_vars corrects a page below the first one', function (string $page) {
	$_REQUEST = ['page' => $page];
	$_SESSION = [];

	validate_store_request_vars(['page' => ['filter' => FILTER_VALIDATE_INT, 'default' => '1']], 'sess_auto');

	expect((int) $_REQUEST['page'])->toBe(1);
})->with(['0', '-3']);
