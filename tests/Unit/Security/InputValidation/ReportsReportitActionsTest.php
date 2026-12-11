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
 * ReportIt's reports on the Reports page: the list sorts by the column names
 * every list selects, which a combined list can order by, and the bulk
 * actions reach ReportIt only while the plugin is enabled and only for the
 * reports the user may act on, with the page's name format for copies.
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
	function reports_unserialize_selected_items($items) {
		$items = str_starts_with((string) $items, 'a:') ? unserialize($items, ['allowed_classes' => false]) : false;

		return is_array($items) ? $items : false;
	}
	function db_fetch_cell_prepared($sql, $params = []) {
		return $GLOBALS['reportit_owners'][(int) $params[0]] ?? false;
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

	foreach (['reports_reportit_available', 'reports_sort_column', 'reports_form_actions'] as $function) {
		cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_reports.php', $function, 'CactiReportsReportitReview');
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

	function reportit_review_actions(bool $admin, bool $enabled, int $action, array $items) : array {
		$saved = $_SESSION ?? [];

		$_SESSION[SESS_USER_ID]      = 1;
		$GLOBALS['reportit_admin']   = $admin;
		$GLOBALS['reportit_enabled'] = $enabled;
		$GLOBALS['reportit_calls']   = [];
		$GLOBALS['reportit_owners']  = [21 => 1, 22 => 2];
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

	test('actions reach ReportIt only for the reports the user may act on', function (bool $admin, bool $enabled, int $action, array $calls) {
		expect(reportit_review_actions($admin, $enabled, $action, ['reportit_21', 'reportit_22', 'reportit_0', 'bogus_21']))->toBe($calls);
	})->with([
		'duplicate'            => [false, true, REPORTS_DUPLICATE, ['duplicate 21 <report_title> (copy)']],
		'delete'               => [false, true, REPORTS_DELETE, ['delete 21']],
		'admin take ownership' => [true, true, REPORTS_OWN, ['own 21 1', 'own 22 1']],
		'plugin disabled'      => [true, false, REPORTS_DELETE, []],
	]);
}
