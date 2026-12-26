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
 * graph view tabs, graph detail views, report tabs and the tree pane script.
 * The production functions, including the escaping helpers, are loaded
 * unchanged into this namespace with their I/O boundaries stubbed, and the
 * rendered markup is asserted.
 */

const POLLER_ID        = 1;
const CACTI_CONNECTION = 'online';
const CACTI_PATH_URL   = '/cacti/';

// grow_right_pane_tree() includes these files; point it at empty stand-ins.
$rocIncludes = sys_get_temp_dir() . '/cacti-render-output-' . getmypid();
@mkdir($rocIncludes);

foreach (['global_arrays.php', 'data_query.php', 'html_utility.php'] as $rocFile) {
	file_put_contents($rocIncludes . '/' . $rocFile, '<?php' . "\n");
}
register_shutdown_function(static function () use ($rocIncludes) : void {
	array_map('unlink', glob($rocIncludes . '/*.php') ?: []);
	@rmdir($rocIncludes);
});
define(__NAMESPACE__ . '\\CACTI_PATH_INCLUDE', $rocIncludes);
define(__NAMESPACE__ . '\\CACTI_PATH_LIBRARY', $rocIncludes);

$GLOBALS['roc_request'] = [];
$GLOBALS['roc_realms']  = [];
$GLOBALS['roc_cell']    = 0;

function __($text, ...$args) {
	$text = $GLOBALS['roc_translations'][$text] ?? $text;

	return $args !== [] ? vsprintf($text, $args) : $text;
}
function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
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
	if (str_contains($sql, 'graph_tree_items')) {
		return ['title' => 'Leaf', 'host_id' => 0, 'site_id' => 0, 'host_grouping_type' => 1, 'parent' => 0];
	}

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
function draw_tree_filter($render = false) {
}
function api_tree_get_item_type($leaf_id) {
	return 'header';
}
function gfrv($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	return grv($name);
}
function get_current_graph_start() {
	return 100;
}
function get_current_graph_end() {
	return 200;
}
function draw_navigation_text() {
	return '';
}
// The probe only needs the tree pane up to its inline script; stop there.
function html_spikekill_js() {
	throw new RocStop();
}
final class RocStop extends \Exception {
}

if (!function_exists(__NAMESPACE__ . '\\html_start_box')) {
	foreach (['html_escape', 'htmle', 'htmlerv', 'html_escape_attr', 'html_escape_url'] as $rocHelper) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', $rocHelper, __NAMESPACE__);
	}
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'cacti_js_encode', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_tree.php', 'html_tree_parse_host_group_data', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_tree.php', 'grow_right_pane_tree', __NAMESPACE__);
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
	["title='T&apos;&lt;x&gt;'", "id='a&apos;b'", "<i class='ti&apos;&lt;y&gt;'>"], ['<x>', '<y>']);
$passed++;

// An already-escaped button title stays single-encoded.
roc_reset();
roc_expect(roc_capture(fn () => html_start_box('Box', '100%', true, 3, 'center', [['href' => 'tree.php', 'title' => __esc("Tom's & <tree>")]])),
	["title='Tom&apos;s &amp; &lt;tree&gt;'"], ['&amp;apos;', '&amp;amp;', '&amp;lt;']);
$passed++;

// The single-URL add button escapes its label.
roc_reset();
roc_expect(roc_capture(fn () => html_start_box('Box', '100%', true, 3, 'center', 'host.php?action=edit', "Add'<z>")),
	["<span class='cactiFilterAdd' title='Add&apos;&lt;z&gt;'>"], ['<z>']);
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

// Graph view tab labels are escaped as text.
roc_reset(['action' => 'tree']);
$GLOBALS['roc_translations'] = ['Tree View' => 'Tree & <V>', 'List View' => "List 'L'", 'Preview' => 'Pre <P>'];
roc_expect(roc_capture(fn () => html_graph_tabs_right()), ['>Tree &amp; &lt;V&gt;</a>', '>List &apos;L&apos;</a>', '>Pre &lt;P&gt;</a>'], ['<V>', '<P>']);
$GLOBALS['roc_translations'] = [];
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

// The tree pane emits the host group data as a JavaScript string literal.
foreach (["gt:1'\\</script>", 'gt:5'] as $hgd) {
	roc_reset(['graphs' => '10']);
	$html = '';
	ob_start();

	try {
		grow_right_pane_tree(1, 3, $hgd);
	} catch (RocStop $stop) {
	} finally {
		$html = ob_get_clean();
	}

	if (preg_match('/var hgd\s*=\s*(.*);\n/', $html, $match) !== 1) {
		throw new RuntimeException('Tree pane hgd assignment missing');
	}

	if (json_decode($match[1], true, 512, JSON_THROW_ON_ERROR) !== $hgd || preg_match('/[<>\']/', $match[1]) === 1) {
		throw new RuntimeException('Tree pane hgd is not a safe JavaScript string: ' . $match[1]);
	}
	$passed++;
}

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
