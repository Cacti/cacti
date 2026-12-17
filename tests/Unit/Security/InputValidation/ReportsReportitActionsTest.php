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
 * ReportIt's reports on the Reports page go by ReportIt's own realms: every
 * user's with Manage Reports, the user's own with Create Reports, none
 * without either, whatever the user's Reports Administration.  The list sorts
 * by the column names every list selects, which a combined list can order by,
 * and the bulk actions reach ReportIt only while the plugin is enabled, with
 * the page's name format for copies.
 */

namespace CactiReportsReportitReview {
	function grv($name) {
		return $GLOBALS['reportit_request'][$name] ?? '';
	}
	function gnrv($name, $default = '') {
		return $GLOBALS['reportit_request'][$name] ?? $default;
	}
	function isrv($name) {
		return isset($GLOBALS['reportit_request'][$name]);
	}
	function gfrv($name, $filter = FILTER_VALIDATE_INT, $options = []) {
		return $GLOBALS['reportit_request'][$name] ?? '';
	}
	function csrf_require_post() {
	}
	function force_session_data() {
	}
	function get_reports_page() {
		return 'reports.php';
	}
	function is_reports_admin() {
		return $GLOBALS['reportit_admin'];
	}
	function header($header, $replace = true, $response_code = 0) {
		throw new \RuntimeException('redirect');
	}
	function cacti_validate_sort_column(string $column, array $allowed, string $default = '') : string {
		return in_array($column, $allowed, true) ? $column : $default;
	}
	function api_plugin_is_enabled($plugin) {
		return $GLOBALS['reportit_enabled'];
	}
	function db_table_exists($table) {
		return true;
	}
	function db_column_exists($table, $column) {
		return true;
	}
	function is_realm_allowed($realm) {
		return in_array($realm, $GLOBALS['reportit_realms'], true);
	}
	function db_fetch_cell_prepared($sql, $params = []) {
		// a running report is left alone, as ReportIt's own pages do
		if (in_array((int) $params[0], $GLOBALS['reportit_running'] ?? [], true) && str_contains($sql, 'state <> 1')) {
			return false;
		}

		return $GLOBALS['reportit_owners'][(int) $params[0]] ?? false;
	}
	function __($text, ...$args) {
		return $text;
	}
}

namespace CactiReportsListReview {
	// the page around the list, recording the queries it runs
	function grv($name) {
		return $GLOBALS['reports_list_request'][$name] ?? '';
	}
	function draw_reports_filter($render = false) {
	}
	function read_config_option($name) {
		return 30;
	}
	function db_qstr($value) {
		return "'" . addslashes($value) . "'";
	}
	function is_reports_admin() {
		return $GLOBALS['reports_list_admin'];
	}
	function reports_reportit_available() {
		return $GLOBALS['reports_list_access'] !== '';
	}
	function reports_reportit_access() {
		return $GLOBALS['reports_list_access'];
	}
	function db_column_exists($table, $column) {
		return $GLOBALS['reports_list_mail'] ?? true;
	}
	function cacti_validate_sort_column(string $column, array $allowed, string $default = '') : string {
		return in_array($column, $allowed, true) ? $column : $default;
	}
	function db_fetch_cell_prepared($sql, $params = []) {
		$GLOBALS['reports_list_sql'][]    = $sql;
		$GLOBALS['reports_list_params'][] = $params;

		return 0;
	}
	function db_fetch_assoc_prepared($sql, $params = []) {
		$GLOBALS['reports_list_sql'][]    = $sql;
		$GLOBALS['reports_list_params'][] = $params;

		return [];
	}
	function html_nav_bar(...$args) {
		return '';
	}
	function get_reports_page() {
		return 'reports.php';
	}
	function form_start(...$args) {
	}
	function html_start_box(...$args) {
	}
	function html_header_sort_checkbox(...$args) {
	}
	function html_end_box(...$args) {
	}
	function form_end(...$args) {
	}
	function draw_actions_dropdown(...$args) {
	}
	function reports_page_actions() {
		return [];
	}
	function cacti_sizeof($value) {
		return is_array($value) ? count($value) : 0;
	}
	function __($text, ...$args) {
		return $text;
	}
	function __esc($text, ...$args) {
		return $text;
	}
}

namespace {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	if (!defined('SESS_USER_ID')) {
		define('SESS_USER_ID', 'sess_user_id');
	}

	foreach (['REPORTS_SEND_NOW' => 1, 'REPORTS_DUPLICATE' => 2, 'REPORTS_ENABLE' => 3, 'REPORTS_DISABLE' => 4, 'REPORTS_DELETE' => 99, 'REPORTS_OWN' => 100] as $constant => $value) {
		if (!defined($constant)) {
			define($constant, $value);
		}
	}

	// ReportIt's realms, as its config_arrays hook defines them
	if (!defined('REPORTIT_USER_OWNER')) {
		define('REPORTIT_USER_OWNER', 1102);
	}

	if (!defined('REPORTIT_USER_ADMIN')) {
		define('REPORTIT_USER_ADMIN', 1103);
	}

	foreach (['reports_reportit_access', 'reports_reportit_available', 'reports_page_actions', 'reports_sort_column', 'reports_form_actions'] as $function) {
		cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_reports.php', $function, 'CactiReportsReportitReview');
	}

	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/reports.php', 'reports_unserialize_selected_items', 'CactiReportsReportitReview');

	foreach (['reports_owner_filter', 'reports_sort_column', 'reports'] as $function) {
		cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_reports.php', $function, 'CactiReportsListReview');
	}

	/**
	 * The queries the Reports page runs for a request, as user 7, a reports
	 * admin or not, with ReportIt's Manage Reports ('admin') or Create Reports
	 * ('owner') realm, or without ReportIt ('').
	 */
	function reports_list_queries(bool $admin, string $access, array $request) : array {
		$saved = $_SESSION ?? [];

		$_SESSION[SESS_USER_ID]           = 7;
		$GLOBALS['reports_list_admin']    = $admin;
		$GLOBALS['reports_list_access']   = $access;
		$GLOBALS['reports_list_sql']      = [];
		$GLOBALS['reports_list_params']   = [];
		$GLOBALS['reports_list_request']  = $request + ['filter' => '', 'status' => '-1', 'rows' => '-1', 'page' => 1, 'sort_direction' => 'ASC'];

		ob_start();

		try {
			\CactiReportsListReview\reports();
		} finally {
			ob_end_clean();
			$_SESSION = $saved;
		}

		return $GLOBALS['reports_list_sql'];
	}

	// ReportIt's report functions, global as the plugin's are
	if (!function_exists('api_reportit_delete_report')) {
		function api_reportit_delete_report($id) {
			$GLOBALS['reportit_calls'][] = "delete $id";
		}
	}

	if (!function_exists('api_reportit_take_ownership')) {
		function api_reportit_take_ownership($id, $user) {
			$GLOBALS['reportit_calls'][] = "own $id $user";
		}
	}

	if (!function_exists('api_reportit_duplicate_report')) {
		function api_reportit_duplicate_report($id, $name) {
			$GLOBALS['reportit_calls'][] = "duplicate $id $name";
		}
	}

	function reportit_review_actions(string $access, bool $admin, bool $enabled, int $action, array $items) : array {
		$saved = $_SESSION ?? [];

		$_SESSION[SESS_USER_ID]      = 1;
		$GLOBALS['reportit_admin']   = $admin;
		$GLOBALS['reportit_realms']  = ['admin' => [REPORTIT_USER_ADMIN], 'owner' => [REPORTIT_USER_OWNER], '' => []][$access];
		$GLOBALS['reportit_enabled'] = $enabled;
		$GLOBALS['reportit_calls']   = [];
		$GLOBALS['reportit_owners']  = [21 => 1, 22 => 2, 23 => 1];
		$GLOBALS['reportit_running'] = [23];
		$GLOBALS['reportit_request'] = [
			'drp_action'     => $action,
			'selected_items' => serialize($items),
			'name_format'    => '<name> (copy)',
		];

		try {
			\CactiReportsReportitReview\reports_form_actions();
		} catch (RuntimeException $e) {
			if ($e->getMessage() !== 'redirect') {
				throw $e;
			}
		} finally {
			$_SESSION = $saved;
		}

		return $GLOBALS['reportit_calls'];
	}

	test('the list sorts by the column names every list selects', function (string $requested, string $column) {
		$GLOBALS['reportit_request'] = ['sort_column' => $requested];

		expect(\CactiReportsReportitReview\reports_sort_column())->toBe($column);
	})->with([
		'name'         => ['report.name', 'name'],
		'default'      => ['name', 'name'],
		'owner'        => ['report.full_name', 'full_name'],
		'enabled'      => ['report.enabled', 'enabled'],
		'last started' => ['report.last_started', 'last_started'],
		'type'         => ['type', 'type'],
		'unknown'      => ['report.id; DROP TABLE reports', 'name'],
	]);

	test('actions reach ReportIt only for the reports the user may act on', function (string $access, bool $admin, bool $enabled, int $action, array $calls) {
		expect(reportit_review_actions($access, $admin, $enabled, $action, ['reportit_21', 'reportit_22', 'reportit_0', 'bogus_21']))->toBe($calls);
	})->with([
		'duplicate'                              => ['owner', false, true, REPORTS_DUPLICATE, ['duplicate 21 <report_title> (copy)']],
		'delete'                                 => ['owner', false, true, REPORTS_DELETE, ['delete 21']],
		'take ownership'                         => ['owner', false, true, REPORTS_OWN, []],
		'reports admin with Create Reports'      => ['owner', true, true, REPORTS_DELETE, ['delete 21']],
		'reports admin take ownership'           => ['owner', true, true, REPORTS_OWN, []],
		'reports admin without a ReportIt realm' => ['', true, true, REPORTS_DELETE, []],
		'ReportIt admin take ownership'          => ['admin', false, true, REPORTS_OWN, ['own 21 1', 'own 22 1']],
		'plugin disabled'                        => ['admin', true, false, REPORTS_DELETE, []],
	]);

	test('the combined list orders the union by a column it selects', function () {
		[$count, $list] = reports_list_queries(true, 'admin', ['report_type' => '-1', 'sort_column' => 'report.full_name']);

		expect($count)->toContain('UNION ALL')
			->and($list)->toContain('UNION ALL')
			->and($list)->toMatch('/ORDER BY full_name ASC, type, id LIMIT 0,30$/')
			->and($list)->not->toMatch('/ORDER BY report\\./');
	});

	test('a reports admin sees only their own ReportIt reports without Manage Reports', function () {
		[$count, $list] = reports_list_queries(true, 'owner', ['report_type' => '-1', 'sort_column' => 'name']);

		foreach ([$count, $list] as $sql) {
			[$classic, $reportit] = explode('UNION ALL', $sql);

			expect($classic)->toContain('LEFT JOIN user_auth AS ua')
				->and($classic)->not->toContain('ua.id=7')
				->and($reportit)->toContain('INNER JOIN user_auth AS ua')
				->and($reportit)->toContain('ua.id=7');
		}
	});

	test("a user's list is filtered on the joined owner", function (string $type) {
		$queries = reports_list_queries(false, 'owner', ['report_type' => $type, 'sort_column' => 'report.name']);

		expect($queries)->toHaveCount(2);

		foreach ($queries as $sql) {
			expect($sql)->toContain('INNER JOIN user_auth AS ua ON ua.id = report.user_id')
				->and($sql)->toContain('ua.id=7')
				->and($sql)->not->toContain('user_auth.id');
		}
	})->with(['all' => '-1', 'classic' => 'reports', 'reportit' => 'reportit']);

	test('the name filter is bound once for each select that carries it', function (string $type, int $binds) {
		$filter  = "x' OR 1=1 -- %";
		$queries = reports_list_queries(true, 'admin', ['report_type' => $type, 'filter' => $filter, 'sort_column' => 'name']);

		expect($queries)->toHaveCount(2);

		foreach ($queries as $i => $sql) {
			expect($sql)->not->toContain('OR 1=1')
				->and(substr_count($sql, 'report.name LIKE ?'))->toBe($binds)
				->and($GLOBALS['reports_list_params'][$i])->toBe(array_fill(0, $binds, '%' . $filter . '%'));
		}
	})->with(['all' => ['-1', 2], 'classic' => ['reports', 1], 'reportit' => ['reportit', 1]]);

	test('the ReportIt list is empty without the plugin or a ReportIt realm', function () {
		expect(reports_list_queries(true, '', ['report_type' => 'reportit']))->toBe([])
			->and(reports_list_queries(true, '', ['report_type' => '-1']))->each->not->toContain('plugin_reportit_reports');
	});

	test('a running ReportIt report is not acted on', function () {
		expect(reportit_review_actions('admin', true, true, REPORTS_DELETE, ['reportit_21', 'reportit_23']))->toBe(['delete 21']);
	});

	test('Take Ownership is offered to ReportIt administrators too', function (string $access, bool $offered) {
		$GLOBALS['reports_actions']  = [REPORTS_DELETE => 'Delete'];
		$GLOBALS['reportit_realms']  = ['admin' => [REPORTIT_USER_ADMIN], 'owner' => [REPORTIT_USER_OWNER]][$access];
		$GLOBALS['reportit_enabled'] = true;

		expect(isset(\CactiReportsReportitReview\reports_page_actions()[REPORTS_OWN]))->toBe($offered);
	})->with([
		'ReportIt administrator' => ['admin', true],
		'ReportIt report owner'  => ['owner', false],
	]);

	test('ReportIt rows carry their recipients when ReportIt has them', function (bool $columns, string $select) {
		$GLOBALS['reports_list_mail'] = $columns;

		[, $list] = reports_list_queries(true, 'admin', ['report_type' => 'reportit', 'sort_column' => 'name']);

		expect($list)->toContain($select);
	})->with([
		'ReportIt 4.0' => [true, 'report.email, report.bcc, report.notify_list'],
		'ReportIt 3.0' => [false, "'' AS email, '' AS bcc, report.notify_list"],
	]);
}
