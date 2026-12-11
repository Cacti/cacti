<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The form helpers encode the class, names, option values, the 'none' entry,
 * the accept list, a template_drop_array display value, the hidden action
 * fields, the confirm title and the cancel target they write. The helpers and
 * the real encoders are loaded unchanged; only the page shell, configuration,
 * translation and database are replaced.
 */

namespace Cacti\Test\FormHelperEscaping;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
$GLOBALS['cacti_fixture_contract'] = [
	'name'      => 'form-helper-escaping', 'complete' => false, 'assertions' => 0,
	'producers' => ['tests/fixtures/Core/FormHelperEscaping.php', 'tests/Helpers/FixtureCoverage.php', 'tests/Helpers/RequestCoverage.php'],
];
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

foreach (['html_escape', 'htmle', 'html_escape_attr'] as $function) {
	\cacti_fixture_source_function($root . '/lib/html.php', $function, __NAMESPACE__);
}

foreach (['cacti_js_encode', 'cacti_sizeof', 'cacti_count'] as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

foreach (['draw_edit_control', 'form_file', 'form_hidden_box', 'form_dropdown', 'form_dropicon', 'form_callback', 'form_multi_dropdown', 'form_continue_confirmation'] as $function) {
	\cacti_fixture_source_function($root . '/lib/html_form.php', $function, __NAMESPACE__);
}

if (!defined('SESS_ERROR_FIELDS')) {
	define('SESS_ERROR_FIELDS', 'sess_error_fields');
}

if (!defined('SESS_FIELD_VALUES')) {
	define('SESS_FIELD_VALUES', 'sess_field_values');
}

function __($text) {
	return $text;
}
function __esc($text): string {
	return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}
function gnrv($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}
function read_config_option($name) {
	return $name == 'autocomplete' ? 1 : '';
}
function db_fetch_assoc($sql) {
	return [];
}
function db_fetch_cell_prepared($sql, $params = []) {
	return '';
}
function html_create_list($form_data, $column_display, $column_id, $prev_val): void {
}
function top_header(): void {
}
function bottom_footer(): void {
}
function form_start($action, $id = ''): void {
}
function form_end(): void {
}
function html_start_box($title, $width, $div, $cell_padding, $align, $add_text): void {
}
function html_end_box($trailing_br = true, $div = false): void {
}

$markup  = "x'><b id=injected>";
$encoded = 'x&apos;&gt;&lt;b id=injected&gt;';
$passed  = 0;

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

ob_start();
form_dropdown('f', [], '', '', '', $markup, '');
form_dropicon('f', [], '', '', '', $markup, '');
$html = (string) ob_get_clean();

check(!str_contains($html, '<b id=injected>'), 'a dropdown wrote markup');
check(substr_count($html, '&lt;b id=injected&gt;</option>') === 2, 'a dropdown did not encode the none entry');
$passed++;

ob_start();
form_file("f'x", 30, $markup);
$html = (string) ob_get_clean();

check(str_contains($html, "for='f&apos;x'") && str_contains($html, "id='f&apos;x' name='f&apos;x'"), 'form_file did not encode its name');
check(str_contains($html, "accept='$encoded'"), 'form_file did not encode the accept list');
$passed++;

ob_start();
form_multi_dropdown("f'x", [$markup => 'One'], [], 'id', 'multiselect ' . $markup);
$html = (string) ob_get_clean();

check(!str_contains($html, '<b id=injected>'), 'form_multi_dropdown wrote markup');
check(str_contains($html, "id='f&apos;x' name='f&apos;x[]'"), 'form_multi_dropdown did not encode its name');
check(str_contains($html, "<option value='$encoded'>One</option>"), 'form_multi_dropdown did not encode an option value');
$passed++;

$field = ['method' => 'template_drop_array', 'array' => [1 => $markup], 'value' => 1];

ob_start();
draw_edit_control('f', $field);
$html = (string) ob_get_clean();

check(str_contains($html, "<em>$encoded</em>"), 'template_drop_array did not encode its display value');
$passed++;

ob_start();
form_callback('f', 'SELECT 1', 'name', 'id', '', '', '', $markup, '', $markup);
$html = (string) ob_get_clean();

check(!str_contains($html, '<b id=injected>'), 'form_callback wrote markup');
check(str_contains($html, "class='$encoded'"), 'form_callback did not encode the class');
check(str_contains($html, '&lt;b id=injected&gt;</option>'), 'form_callback did not encode the none entry');
$passed++;

$_REQUEST['drp_action'] = '1';

ob_start();
form_continue_confirmation([
	'general' => [
		'page'       => "page.php?a=1'\"x",
		'actions'    => [1 => 'Delete'],
		'optvar'     => 'drp_action',
		'item_array' => [1],
		'item_list'  => '',
		'eaction'    => $markup,
		'eactionid'  => $markup,
	],
	'options' => [
		1 => ['message' => 'Continue', 'cont' => $markup, 'eaction' => $markup, 'eactionid' => $markup],
	],
]);
$html = (string) ob_get_clean();

check(!str_contains($html, '<b id=injected>'), 'form_continue_confirmation wrote markup');
check(substr_count($html, "name='$encoded' value='$encoded'") === 2, 'form_continue_confirmation did not encode the action fields');
check(str_contains($html, "value='continue' title='$encoded'"), 'form_continue_confirmation did not encode the continue title');
check(str_contains($html, "onClick='cactiReturnTo(&quot;page.php?a=1\\u0027\\u0022x&quot;)'"), 'form_continue_confirmation did not encode the cancel target');
$passed++;

$GLOBALS['cacti_fixture_contract']['assertions'] = $passed;
$GLOBALS['cacti_fixture_contract']['complete']   = true;

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
