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
 * Runs the unchanged Log Viewer pages of clog_webapi.php and utilities.php, and
 * the SNMP Agent notification log, SNMP receiver log and RRDfile Checker lists
 * against a fixture log and a SQLite copy of their tables, printing the lines,
 * queries and paging links each produced as JSON.
 */

namespace CactiLogViewerPagesProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require_once $root . '/lib/clog_search.php';
require_once __DIR__ . '/LogViewerPagesGlobals.php';

define('MAX_DISPLAY_PAGES', 5);
define('SNMPAGENT_EVENT_SEVERITY_LOW', 1);
define('SNMPAGENT_EVENT_SEVERITY_MEDIUM', 2);
define('SNMPAGENT_EVENT_SEVERITY_HIGH', 3);
define('SNMPAGENT_EVENT_SEVERITY_CRITICAL', 4);

$GLOBALS['probe_req']      = array();
$GLOBALS['probe_config']   = array();
$GLOBALS['probe_filters']  = array();
$GLOBALS['probe_nav']      = array();
$GLOBALS['probe_log']      = array();
$GLOBALS['probe_sql']      = array();
$GLOBALS['probe_admin']    = true;
$GLOBALS['config']         = array('url_path' => '/cacti/', 'base_path' => $root);
$GLOBALS['log_tail_lines'] = array(-1 => 'All Lines', 50 => '50 Lines');
$GLOBALS['page_refresh_interval'] = array(60 => '1 Minute');
$GLOBALS['item_rows']      = array(10 => '10');

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

/* ---------- request, settings and output helpers ---------- */

function get_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function get_filter_request_var($name) {
	return $GLOBALS['probe_req'][$name] ?? '';
}

function isset_request_var($name) {
	return isset($GLOBALS['probe_req'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['probe_req'][$name]);
}

function set_request_var($name, $value) {
	$GLOBALS['probe_req'][$name] = $value;
}

function html_escape_request_var($name) {
	return html_escape(get_request_var($name));
}

function validate_store_request_vars($filters, $prefix = '') {
	$GLOBALS['probe_filters'][$prefix] = $filters;

	foreach ($filters as $name => $filter) {
		if (!isset($GLOBALS['probe_req'][$name])) {
			$GLOBALS['probe_req'][$name] = $filter['default'];
		}
	}
}

function load_current_session_value($name, $session, $default) {
	if (isset($GLOBALS['probe_req'][$name])) {
		$_SESSION[$session] = $GLOBALS['probe_req'][$name];
	} else {
		$GLOBALS['probe_req'][$name] = $_SESSION[$session] ?? $default;
	}
}

function read_config_option($name, $force = false) {
	return $GLOBALS['probe_config'][$name] ?? '';
}

function api_plugin_is_enabled($plugin) {
	return false;
}

function clog_admin() {
	return $GLOBALS['probe_admin'];
}

function clog_validate_filename(&$file, &$filepath, &$filename, $filecheck = false) {
	$filepath = __DIR__;

	return true;
}

function clog_get_logfiles() {
	return array('clog_viewer_fixture.txt');
}

function clog_get_regex_array() {
	return array('complete' => '/(?!)/');
}

function cacti_log($message) {
	$GLOBALS['probe_log'][] = $message;
}

function html_nav_bar($base_url, $max_pages, $page, $rows, $total_rows) {
	$GLOBALS['probe_nav'][] = array('url' => $base_url, 'rows' => $rows, 'total' => $total_rows);

	return '';
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __($text, ...$args) {
	return cacti_sizeof($args) ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function __esc_x($context, $text) {
	return html_escape($text);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function array_rekey($array, $key, $value) {
	$out = array();

	foreach ($array as $row) {
		$out[$row[$key]] = $row[$value];
	}

	return $out;
}

function filter_value($value, $filter) {
	return html_escape($value);
}

function clog_search_matches($filter, $line, $include) {
	$pattern = \CactiLogSearchPattern::compile($filter);

	if ($pattern !== null) {
		$matched = $pattern->matches($line);

		if ($matched || !$include) {
			return $matched;
		}
	}

	return stripos($line, $filter) !== false;
}

function top_header() {}
function general_header() {}
function bottom_footer() {}
function html_start_box(...$args) {}
function html_end_box(...$args) {}
function set_page_refresh($refresh) {}
function kill_session_var($name) {}
function force_session_data() {}
function form_start(...$args) {}
function form_end(...$args) {}
function html_header(...$args) {}
function html_header_sort(...$args) {}
function form_alternate_row(...$args) {
	$GLOBALS['probe_rows']++;
}
function form_end_row() {}
function form_selectable_cell(...$args) {}
function filter(...$args) {}
function raise_message(...$args) {}
function csrf_require_post() {}
function db_execute(...$args) {}
function db_execute_prepared(...$args) {}

function die_html_input_error() {
	throw new \RuntimeException('input validation error');
}

/* ---------- a SQLite stand-in for the database helpers ---------- */

$GLOBALS['probe_pdo'] = new \PDO('sqlite::memory:');
$GLOBALS['probe_pdo']->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

foreach (array(
	'CREATE TABLE snmpagent_managers (id INTEGER, hostname TEXT)',
	'CREATE TABLE snmpagent_cache (name TEXT, description TEXT)',
	'CREATE TABLE snmpagent_notifications_log (id INTEGER, time INTEGER, severity INTEGER, manager_id INTEGER, notification TEXT, varbinds TEXT)',
	"INSERT INTO snmpagent_managers VALUES (1, 'nms1'), (2, 'nms2')",
	"INSERT INTO snmpagent_notifications_log VALUES (1, 1000, 1, 1, 'cactiNotify', 'linkDown eth0'), (2, 2000, 3, 1, 'cactiNotify', 'linkUp eth1'), (3, 3000, 1, 2, 'cactiNotify', 'linkDown eth2')",
	'CREATE TABLE rrdcheck (local_data_id INTEGER, test_date TEXT, message TEXT)',
	'CREATE TABLE data_local (id INTEGER, host_id INTEGER)',
	'CREATE TABLE data_template_data (local_data_id INTEGER, name_cache TEXT)',
	'CREATE TABLE host (id INTEGER, description TEXT)',
	"INSERT INTO host VALUES (1, 'router-a'), (2, 'switch-b')",
	'INSERT INTO data_local VALUES (10, 1), (11, 2)',
	"INSERT INTO data_template_data VALUES (10, 'router-a Traffic'), (11, 'switch-b Traffic')",
) as $sql) {
	$GLOBALS['probe_pdo']->exec($sql);
}

$now = date('Y-m-d H:i:s');
$GLOBALS['probe_pdo']->exec("INSERT INTO rrdcheck VALUES (10, '$now', 'RRD is stale'), (11, '$now', 'RRD is stale')");

function probe_query($sql, $params) {
	$GLOBALS['probe_sql'][] = preg_replace('/\s+/', ' ', trim($sql));

	$statement = $GLOBALS['probe_pdo']->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function db_qstr($value) {
	return $GLOBALS['probe_pdo']->quote((string) $value);
}

function db_fetch_assoc($sql) {
	if (strpos($sql, 'FROM host') !== false) {
		return array(array('id' => 1, 'description' => 'router-a'));
	}

	return probe_query($sql, array())->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_cell($sql) {
	return probe_query($sql, array())->fetchColumn();
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return probe_query($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return probe_query($sql, $params)->fetchColumn();
}

function get_order_string() {
	return 'ORDER BY rc.test_date ASC';
}

foreach (array('tail_file', 'determine_display_log_entry', 'clog_exclude_pattern') as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

foreach (array('clog_view_logfile', 'clog_message_types', 'clog_display_lines') as $function) {
	\cacti_fixture_source_function($root . '/lib/clog_webapi.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/utilities.php', 'utilities_view_logfile', __NAMESPACE__);
\cacti_fixture_source_function($root . '/utilities.php', 'snmpagent_utilities_run_eventlog', __NAMESPACE__);
\cacti_fixture_source_function($root . '/rrdcheck.php', 'rrdcheck_display_problems', __NAMESPACE__);
\cacti_fixture_source_function($root . '/managers.php', 'manager_logs', __NAMESPACE__);

/**
 * Runs a page with the given request and settings and returns what it printed.
 */
function probe_page(callable $page, array $request, array $settings = array(), bool $admin = true, array $args = array()) : array {
	$GLOBALS['probe_req']    = $request;
	$GLOBALS['probe_config'] = $settings;
	$GLOBALS['probe_admin']  = $admin;
	$GLOBALS['probe_nav']    = array();
	$GLOBALS['probe_log']    = array();
	$GLOBALS['probe_sql']    = array();
	$GLOBALS['probe_rows']   = 0;

	ob_start();

	try {
		$page(...$args);
		$error = '';
	} catch (\Throwable $e) {
		$error = get_class($e) . ': ' . $e->getMessage();
	}

	$output = ob_get_clean();

	preg_match_all('/<tr class=\'[a-zA-Z]+\'>\s*<td>\s*(.*?)\s*<\/td>/s', $output, $rows);

	return array(
		'error' => $error,
		'nav'   => $GLOBALS['probe_nav'],
		'log'   => $GLOBALS['probe_log'],
		'sql'   => $GLOBALS['probe_sql'],
		'rows'  => $GLOBALS['probe_rows'],
		'lines' => array_map(function ($row) {
			return preg_replace('/^.*? - /', '', html_entity_decode(strip_tags($row), ENT_QUOTES));
		}, $rows[1]),
		'output' => $output,
	);
}

$file = array('filename' => 'clog_viewer_fixture.txt');
$view = __NAMESPACE__ . '\clog_view_logfile';
$util = __NAMESPACE__ . '\utilities_view_logfile';

$result = array();

/* the user Log Viewer pages through clog_user.php and honours the exclusion */
foreach (array(
	'user_delimited' => array('(AUTH|STATS)', true),
	'user_body'      => array('AUTH', true),
	'user_invalid'   => array('(unclosed', true),
	'admin'          => array('AUTH', false),
) as $case => [$exclude, $user]) {
	$page = probe_page($view, $file + array('tail_lines' => 50), array('clog_exclude' => $exclude), !$user);

	$result['clog'][$case] = array(
		'error' => $page['error'],
		'url'   => $page['nav'][0]['url'] ?? '',
		'total' => $page['nav'][0]['total'] ?? null,
		'lines' => $page['lines'],
		'log'   => $page['log'],
	);
}

/* a page of the user Log Viewer is filled with lines the exclusion keeps */
$page = probe_page($view, $file + array('tail_lines' => 2), array('clog_exclude' => 'DEBUG'), false);
$result['clog_paged'] = array('total' => $page['nav'][0]['total'] ?? null, 'lines' => $page['lines']);

foreach (array('abc' => 'abc', 'zero' => '0', 'valid' => '3') as $case => $rows) {
	$page = probe_page($view, $file + array('tail_lines' => -1), array('max_display_rows' => $rows));
	$result['clog_rows'][$case] = array('error' => $page['error'], 'rows' => $page['nav'][0]['rows'] ?? null);

	$page = probe_page($util, $file + array('tail_lines' => -1), array('max_display_rows' => $rows));
	$result['util_rows'][$case] = array('error' => $page['error'], 'rows' => $page['nav'][0]['rows'] ?? null);
}

$page = probe_page($util, $file);
preg_match_all('/<option value=\'(-?\d+)\'[^>]*>([^<]*)<\/option>/', explode('</select>', explode("id='message_type'", $page['output'])[1] ?? '')[0], $options);
$result['util_types'] = array_combine($options[1], $options[2]);

foreach (array('debug' => 6, 'errors' => 4, 'sql' => 7) as $case => $type) {
	$result['util_type_lines'][$case] = probe_page($util, $file + array('message_type' => $type))['lines'];
}

$result['util_rfilter'] = $GLOBALS['probe_filters']['sess_log']['rfilter']['filter'] === FILTER_UNSAFE_RAW;

foreach (array('quote' => "User 'admin'", 'paren' => '(timeout') as $case => $search) {
	$result['util_search'][$case] = probe_page($util, $file + array('rfilter' => $search))['lines'];
}

/* the SNMP Agent notification log, filtered by receiver and search text */
foreach (array(
	'search'   => array('filter' => 'linkDown'),
	'receiver' => array('filter' => 'link', 'receiver' => 1, 'severity' => 3),
	'percent'  => array('filter' => '50%&x'),
) as $case => $request) {
	$page = probe_page(__NAMESPACE__ . '\snmpagent_utilities_run_eventlog', $request, array('num_rows_table' => 10));

	preg_match_all('/<td>(link[^<]*)<\/td>/', $page['output'], $varbinds);

	$result['snmp_events'][$case] = array(
		'error'    => $page['error'],
		'total'    => $page['nav'][0]['total'] ?? null,
		'url'      => $page['nav'][0]['url'] ?? '',
		'varbinds' => $varbinds[1],
	);
}

/* the RRDfile Checker counts and lists the same rows for a device or data source search */
foreach (array('device' => 'switch-b', 'message' => 'stale', 'age' => '') as $case => $search) {
	$page = probe_page(__NAMESPACE__ . '\rrdcheck_display_problems', array('filter' => $search, 'age' => $case == 'age' ? 60 : 0, 'rows' => 10));

	$result['rrdcheck'][$case] = array(
		'error' => $page['error'],
		'total' => $page['nav'][0]['total'] ?? null,
		'url'   => $page['nav'][0]['url'] ?? '',
		'rows'  => $page['rows'],
	);
}

/* the SNMP Notification Receiver Logs tab pages back to its own edit tab */
$page = probe_page(__NAMESPACE__ . '\manager_logs', array('id' => 1, 'filter' => 'a&b', 'severity' => '-1', 'rows' => 10), array(), true, array(1, 'nms1'));
$result['manager_logs'] = array('error' => $page['error'], 'url' => $page['nav'][0]['url'] ?? '', 'form_id' => strpos($page['output'], "id='form_snmpagent_manager_logs'") !== false);

/* an unknown Technical Support tab falls back to the Summary */
foreach (array('bogus' => 'bogus', 'database' => 'database') as $case => $tab) {
	$GLOBALS['probe_req'] = array('tab' => $tab);
	$_SESSION             = array();

	$vars = \cacti_fixture_source_block($root . '/utilities.php', __NAMESPACE__,
		'/^(\tload_current_session_value\(\'tab\', \'sess_ts_tabs\', \'summary\'\);\n(?:.*?\n)?\t\$current_tab = get_nfilter_request_var\(\'tab\'\);\n)/ms',
		array('tabs' => array('summary' => 'Summary', 'database' => 'Database')));

	$result['tech_tab'][$case] = array($vars['current_tab'], $_SESSION['sess_ts_tabs'] ?? null);
}

print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
