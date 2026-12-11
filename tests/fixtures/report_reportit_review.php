<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/
namespace CactiReportReportitReview {

/* request, database, plugin and page boundaries of ReportIt's reports on the Reports page */
function isset_request_var($name) { return isset($GLOBALS['reportit_request'][$name]); }
function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) { return $GLOBALS['reportit_request'][$name] ?? ''; }
function get_nfilter_request_var($name, $default = '') { return $GLOBALS['reportit_request'][$name] ?? $default; }
function get_request_var($name) { return $GLOBALS['reportit_request'][$name] ?? ''; }
function input_validate_input_number($value, $variable = '') {}
function csrf_require_post() {}
function force_session_data() {}
function get_reports_page() { return 'reports_user.php'; }
function is_reports_admin() { return $GLOBALS['reportit_admin']; }
function is_realm_allowed($realm) { return in_array($realm, $GLOBALS['reportit_realms'], true); }
function __(...$args) { return $args[0]; }
function __esc(...$args) { return $args[0]; }
function html_escape($string) { return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8'); }
function escape_page_action($actions, $action) { return ''; }
function general_header() {}
function form_start($action, $id = '') {}
function html_start_box(...$args) {}
function html_end_box(...$args) {}
function form_end(...$args) {}
function form_text_box(...$args) {}
function bottom_footer() {}
function raise_message($message_id, $message = '', $level = null) {}
function header($header, $replace = true, $response_code = 0) { throw new \RuntimeException('redirect'); }
function cacti_authorize_resource($user_id, $id, $type) { return false; }
function cacti_validate_sort_column($column, $allowed, $default) { return in_array($column, $allowed, true) ? $column : $default; }
function api_plugin_is_enabled($plugin) { return $GLOBALS['reportit_enabled']; }
function db_table_exists($table) { return true; }
function db_column_exists($table, $column) { return true; }
function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	if (str_contains($sql, 'COUNT(*)')) {
		$GLOBALS['reportit_sql'][] = array($sql, $params);

		return 2;
	}

	$report = $GLOBALS['reportit_reports'][(int) $params[0]] ?? null;

	if ($report === null) {
		return false;
	}

	if (preg_match('/SELECT\s+user_id/', $sql)) {
		// a running report is left alone, as ReportIt's own pages do
		return (!empty($report['running']) && str_contains($sql, 'state <> 1')) ? false : $report['user_id'];
	}

	return $report['name'];
}
function db_fetch_assoc_prepared($sql, $params = array()) {
	$GLOBALS['reportit_sql'][] = array($sql, $params);

	return array();
}
}

namespace {
/* ReportIt's realms, as its config_arrays hook defines them */
if (!defined('REPORTIT_USER_OWNER')) {
	define('REPORTIT_USER_OWNER', 1102);
}
if (!defined('REPORTIT_USER_ADMIN')) {
	define('REPORTIT_USER_ADMIN', 1103);
}

/* ReportIt's report functions, global as the plugin's are, recording what the page asks of them */
function api_reportit_delete_report($id) { $GLOBALS['reportit_calls'][] = "delete $id"; }
function api_reportit_take_ownership($id, $user) { $GLOBALS['reportit_calls'][] = "own $id $user"; }
function api_reportit_duplicate_report($id, $name) { $GLOBALS['reportit_calls'][] = "duplicate $id $name"; }
function api_reportit_enable_report($id) { $GLOBALS['reportit_calls'][] = "enable $id"; }
function api_reportit_disable_report($id) { $GLOBALS['reportit_calls'][] = "disable $id"; }
function api_reportit_run_report($id) { $GLOBALS['reportit_calls'][] = "run $id"; }
}
