<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regressions #9266, #9268 and #9270 on 1.2.x. #9265 and #9269 have their own
 * tests in LockedUserLoginTest and DeviceDeleteOrphanDataSourcesTest. The
 * unchanged production code runs against stubbed helpers; only the refused
 * report action blocks are cut out of their functions, without their closing
 * exit.
 */

namespace NetworksReportsExportTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['export_types'] = array('1' => array('name' => 'Device Template', 'title_sql' => 'SELECT name FROM host_template WHERE id=|id|'));

function db_fetch_cell_prepared($sql, $params = array()) {
	return 'Router';
}

function get_filter_request_var($name) {
}

function isset_request_var($name) {
	return $name == 'save_component_export';
}

function get_nfilter_request_var($name) {
	return $GLOBALS['request'][$name] ?? '1';
}

function get_item_xml($type, $id, $deps) {
	return $GLOBALS['xml'];
}

function top_header() {
}

function bottom_footer() {
}

function form_start($page) {
}

function form_end() {
}

function html_start_box($title, $width, $div, $cell_padding, $align, $add_text) {
}

function html_end_box() {
}

function escape_page_action($actions, $selected) {
	return '';
}

function input_validate_input_number($value) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

/* the same encoding as html_escape() in lib/html.php: entities already in the text are kept */
function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
}

function __($text) {
	return $text;
}

function __esc($text) {
	return $text;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('name' => 'Range ' . $params[0]);
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['raised'][] = $id;
}

function header($line) {
	$GLOBALS['location'] = $line;
}

function get_reports_page() {
	return 'reports_admin.php';
}

function cacti_authorize_resource($user_id, $id, $type) {
	return false;
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/automation_networks.php', 'form_actions', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/templates_export.php', 'form_save', __NAMESPACE__);

/* the refused-action statements of lib/html_reports.php, without the exit that follows them */
function refused_report_blocks() : array {
	$text = file_get_contents(dirname(__DIR__, 4) . '/lib/html_reports.php');

	preg_match_all('~(raise_message\(\'permission_denied\'\);\n\t+header\([^\n]*\);)\n\n?\t+exit;~', $text, $matches);

	return $matches[1];
}

test('#9268 the selected ranges are collected as a list', function () {
	$GLOBALS['request'] = array('drp_action' => '2');
	$_POST              = array('__csrf_magic' => 'x', 'chk_28' => 'on', 'drp_action' => '2', 'chk_30' => 'on');

	ob_start();
	form_actions();
	$html = ob_get_clean();

	// a list, so the post-back selection check accepts it
	expect($html)->toContain("name='selected_items' value='" . serialize(array('28', '30')) . "'");
});

test('#9266 refused report actions go to the reports page of this branch', function () {
	$blocks = refused_report_blocks();

	// reports_form_save() and reports_edit() have one each, and the item actions use the same form
	expect(count($blocks))->toBeGreaterThanOrEqual(2);

	foreach ($blocks as $block) {
		$GLOBALS['raised']   = array();
		$GLOBALS['location'] = '';

		$temporary = tempnam(sys_get_temp_dir(), 'refused-report-');
		file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ";\n" . $block);
		require $temporary;
		unlink($temporary);

		expect($GLOBALS['raised'])->toBe(array('permission_denied'))
			->and($GLOBALS['location'])->toBe('Location: reports_admin.php');
	}

	expect(file_exists(dirname(__DIR__, 4) . '/reports.php'))->toBeFalse();
});

test('#9270 the browser export prints the exact XML', function () {
	$GLOBALS['request'] = array('export_type' => '1', 'output_format' => '1');
	$GLOBALS['xml']     = '<xml_path>&lt;path_cacti&gt;/resource</xml_path>';

	ob_start();
	form_save();
	$html = ob_get_clean();

	preg_match('#<pre>(.*)</pre>#s', $html, $match);

	expect($match[1])->toContain('&amp;lt;path_cacti&amp;gt;')
		->and(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($GLOBALS['xml']);
});
