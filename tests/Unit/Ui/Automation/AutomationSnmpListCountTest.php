<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace CactiAutomationSnmpListCountFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';

cacti_fixture_source_function($root . '/automation_snmp.php', 'automation_snmp', __NAMESPACE__);

/*
 * The SNMP Options list pages with the total from its count query. Run the
 * page against an SQLite copy of three options that each have networks and
 * items attached, and read the total it hands to the pager and the rows it
 * prints.
 */

final class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return '';
	}
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

function __esc(string $text, mixed ...$args) : string {
	return $text;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function get_request_var(string $name, mixed $default = '') : mixed {
	return $GLOBALS['snmp_list_request'][$name] ?? $default;
}

function validate_store_request_vars(array $filters, string $session) : void {
}

function read_config_option(string $name) : string {
	return '30';
}

function get_order_string() : string {
	return 'ORDER BY name ASC';
}

function db_qstr(string $value) : string {
	return $GLOBALS['snmp_list_pdo']->quote($value);
}

function db_fetch_cell(string $sql) : mixed {
	return $GLOBALS['snmp_list_pdo']->query($sql)->fetchColumn(); // NOSONAR SQLite fixture, the SQL comes from the page under test
}

function db_fetch_assoc(string $sql) : array {
	return $GLOBALS['snmp_list_pdo']->query($sql)->fetchAll(\PDO::FETCH_ASSOC); // NOSONAR SQLite fixture, the SQL comes from the page under test
}

function html_start_box(mixed ...$args) : void {
}

function html_end_box(mixed ...$args) : void {
}

function html_search_filter(mixed ...$args) : void {
}

function html_rows_filter(mixed ...$args) : void {
}

function html_header_sort_checkbox(mixed ...$args) : void {
}

function html_nav_bar(string $url, int $max, mixed $page, mixed $rows, mixed $total, int $columns, string $label, string $key, string $page_type) : string {
	$GLOBALS['snmp_list_total'] = $total;

	return '';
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

function filter_value(string $value, mixed $filter, string $url = '') : string {
	return $value;
}

function form_selectable_cell(string $contents, mixed $id, string $width = '', string $style = '') : void {
	$GLOBALS['snmp_list_cells'][] = $contents;
}

function draw_actions_dropdown(mixed ...$args) : void {
}

function snmp_list_render(string $filter = '') : void {
	$pdo = new \PDO('sqlite::memory:');
	$pdo->exec('CREATE TABLE automation_snmp (id INTEGER PRIMARY KEY, name TEXT)');
	$pdo->exec('CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, snmp_id INTEGER)');
	$pdo->exec('CREATE TABLE automation_snmp_items (id INTEGER PRIMARY KEY, snmp_id INTEGER, snmp_version INTEGER)');
	$pdo->exec("INSERT INTO automation_snmp VALUES (1, 'a'), (2, 'b'), (3, 'c')");
	$pdo->exec('INSERT INTO automation_networks VALUES (1, 1), (2, 1), (3, 2)');
	$pdo->exec('INSERT INTO automation_snmp_items VALUES (1, 1, 1), (2, 2, 2), (3, 2, 3), (4, 3, 1)');

	$GLOBALS['snmp_list_pdo']     = $pdo;
	$GLOBALS['snmp_list_total']   = null;
	$GLOBALS['snmp_list_cells']   = [];
	$GLOBALS['snmp_list_request'] = ['rows' => '-1', 'page' => '1', 'filter' => $filter, 'sort_column' => 'name', 'sort_direction' => 'ASC'];
	$GLOBALS['item_rows']         = [10 => '10'];
	$GLOBALS['automation_snmp_actions'] = [];

	ob_start();

	try {
		automation_snmp();
	} finally {
		ob_end_clean();
	}
}

test('the SNMP Options list counts every option for paging', function () {
	snmp_list_render();

	expect((int) $GLOBALS['snmp_list_total'])->toBe(3);
});

test('the SNMP Options list counts only the options matching the filter', function () {
	snmp_list_render('b');

	expect((int) $GLOBALS['snmp_list_total'])->toBe(1);
});
