<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\RenderOutputContext;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Output-context probe for the box header buttons, graph drilldown icons,
 * graph view tabs, graph detail views and report tabs.  The production
 * functions are loaded unchanged into this namespace with their I/O
 * boundaries stubbed, and the rendered markup is asserted.
 */

const POLLER_ID        = 1;
const CACTI_CONNECTION = 'online';
const CACTI_PATH_URL   = '/cacti/';

$GLOBALS['roc_request'] = [];
$GLOBALS['roc_realms']  = [];
$GLOBALS['roc_cell']    = 0;

function __($text, ...$args) {
	return $args !== [] ? vsprintf($text, $args) : $text;
}
function __esc($text, ...$args) {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES, 'UTF-8');
}
function htmle($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function htmlerv($name) {
	return htmle(grv($name));
}
function html_escape_url($value) {
	return htmle($value);
}
function grv($name, $default = '') {
	return $GLOBALS['roc_request'][$name] ?? $default;
}
function gnrv($name, $default = '') {
	return grv($name, $default);
}
function isrv($name) {
	return isset($GLOBALS['roc_request'][$name]);
}
function ierv($name) {
	return empty($GLOBALS['roc_request'][$name]);
}
function srv($name, $value) {
	$GLOBALS['roc_request'][$name] = $value;
}
function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	return grv($name);
}
function is_cacti_release() {
	return true;
}
function clean_up_name($value) {
	return preg_replace('/[^a-z0-9_]/i', '_', (string) $value);
}
function get_current_page($basename = true) {
	return 'graph.php';
}
function html_help_page($page) {
	return false;
}
function is_realm_allowed($realm) {
	return in_array($realm, $GLOBALS['roc_realms'], true);
}
function is_view_allowed($view) {
	return true;
}
function get_selected_theme() {
	return 'modern';
}
function get_theme_paths($format, $file) {
	return '';
}
function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}
function aggregate_build_children_url() {
	return '';
}
function db_fetch_cell_prepared($sql, $params = []) {
	return $GLOBALS['roc_cell'];
}
function db_fetch_row_prepared($sql, $params = []) {
	if (str_contains($sql, 'data_source_profiles_rra')) {
		return ['id' => 1, 'step' => 300, 'steps' => 1, 'name' => 'Daily', 'rows' => 600];
	}

	return ['local_graph_id' => 1, 'width' => 700, 'height' => 200, 'title_cache' => 'Graph', 'graph_template_id' => 0, 'host_id' => 1, 'disabled' => ''];
}
function read_user_setting($name, $default = '') {
	return $name === 'page_refresh' ? 30 : $default;
}
function read_config_option($name) {
	return '';
}
function api_plugin_hook($name, $data = []) {
	return $data;
}
function api_plugin_hook_function($name, $data = []) {
	return $data;
}
function html_graph_single_validate() {
}
function html_graph_check_access() {
}
function html_graph_get_info() {
	return ['rras' => [['id' => 1, 'timespan' => 86400, 'step' => 300, 'rows' => 600, 'steps' => 1, 'rrd_step' => 300, 'name' => 'Daily']], 'title' => 'Graph'];
}
function top_header() {
}
function top_graph_header() {
}
function general_header() {
}
function html_end_box() {
}
function bottom_footer() {
}

if (!function_exists(__NAMESPACE__ . '\\html_start_box')) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', 'html_start_box', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', 'graph_drilldown_display_class', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', 'graph_drilldown_icons', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', 'html_graph_tabs_right', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_graph.php', 'html_graph_single_view', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_graph.php', 'html_graph_zoom', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_reports.php', 'get_reports_page', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_reports.php', 'reports_tabs', __NAMESPACE__);
}

function roc_capture(callable $render) : string {
	ob_start();

	try {
		$render();
	} finally {
		$html = ob_get_clean();
	}

	return $html;
}

function roc_reset(array $request = [], array $realms = [], mixed $cell = 0) : void {
	$GLOBALS['roc_request'] = $request;
	$GLOBALS['roc_realms']  = $realms;
	$GLOBALS['roc_cell']    = $cell;
}

function roc_expect(string $html, array $contains, array $absent = []) : void {
	foreach ($contains as $needle) {
		if (!str_contains($html, $needle)) {
			throw new RuntimeException('Expected markup missing: ' . $needle);
		}
	}

	foreach ($absent as $needle) {
		if (str_contains($html, $needle)) {
			throw new RuntimeException('Unexpected markup present: ' . $needle);
		}
	}
}

$passed = 0;

// Box header buttons escape their title, id and icon class.
roc_reset();
roc_expect(roc_capture(fn () => html_start_box('Box', '100%', true, 3, 'center', [['id' => "a'b", 'href' => 'host.php', 'title' => "T'<x>", 'class' => "ti'<y>"]])),
	["title='T&#039;&lt;x&gt;'", "id='a&#039;b'", "<i class='ti&#039;&lt;y&gt;'>"], ['<x>', '<y>']);
$passed++;

// Plain titles and classes render unchanged.
roc_reset();
roc_expect(roc_capture(fn () => html_start_box('Box', '100%', true, 3, 'center', [['href' => 'tree.php?action=sortasc', 'callback' => true, 'title' => 'Sort Trees Ascending', 'class' => 'ti ti-sort-ascending-letters']])),
	["<span class='cactiFilterAdd' title='Sort Trees Ascending'><a class='pic' href='tree.php?action=sortasc'><i class='ti ti-sort-ascending-letters'></i></a></span>"]);
$passed++;

// The edit device icon uses the integer device id.
roc_reset([], [3], '12');
roc_expect(roc_capture(fn () => graph_drilldown_icons(7)), ["id='de12_"]);
$passed++;

// Graph view tab labels.
roc_reset(['action' => 'tree']);
roc_expect(roc_capture(fn () => html_graph_tabs_right()), ['>Tree View</a>', '>List View</a>', '>Preview</a>']);
$passed++;

// Graph detail views emit integer ids and normalised flags.
foreach (['html_graph_single_view', 'html_graph_zoom'] as $view) {
	roc_reset(['local_graph_id' => '1', 'rra_id' => '1', 'action' => 'view', 'view_type' => 'a b', 'thumbnails' => "x'y", 'business_hours' => 'true', 'graph_start' => '100', 'graph_end' => '200'], [27, 25]);
	roc_expect(roc_capture(fn () => (__NAMESPACE__ . '\\' . $view)()),
		["id='dd1'", "id='thumbnails' value='false'", "id='business_hours' value='true'"], ["x'y"]);
	$passed++;
}

// The single graph view encodes the view type and uses integer graph ids.
roc_reset(['local_graph_id' => '1', 'rra_id' => '1', 'action' => 'view', 'view_type' => 'a b'], [27, 25]);
roc_expect(roc_capture(fn () => html_graph_single_view()), ['view_type=a%20b', "local_graph_id=1', 'popup_1'"]);
$passed++;

// Report tabs use the integer report id and an encoded tab.
roc_reset(['id' => '5', 'tab' => 'a b']);
roc_expect(roc_capture(fn () => reports_tabs(5)), ['reports.php?action=edit&amp;id=5&amp;tab=details', 'reports.php?action=send&amp;id=5&amp;tab=a%20b']);
$passed++;

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
