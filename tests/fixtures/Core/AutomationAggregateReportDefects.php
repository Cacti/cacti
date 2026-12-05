<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\AutomationAggregateReportDefects;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Coverage probe for three page defects:
 *   - automation_graph_rules.php counted filtered rows without the bound
 *     filter values (#9216);
 *   - cli/remove_graphs.php accepted an invalid --graph-regex because
 *     validate_is_regex() returns an error string, which is truthy (#9232);
 *   - aggregate_templates.php edited an unknown template id with warnings and
 *     a TypeError, and showed the total fields when the total is None (#9222,
 *     #9261).
 * The checked-in functions and the option check run unchanged with their
 * original line numbers against a recorded fake database.
 *
 *   php AutomationAggregateReportDefects.php [pages|regex-valid|regex-invalid]
 */

$mode = $argv[1] ?? 'pages';
$root = dirname(__DIR__, 3);

require_once $root . '/include/global_constants.php';

$GLOBALS['db']  = [];
$GLOBALS['log'] = [];

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}
}

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function __esc(string $text, mixed ...$args) : string {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES, 'UTF-8');
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function grv(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}

function gfrv(string $name) : mixed {
	return $_REQUEST[$name] ?? null;
}

function gnrv(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}

function isrv(string $name) : bool {
	return isset($_REQUEST[$name]);
}

function ierv(string $name) : bool {
	return empty($_REQUEST[$name]);
}

function htmle(mixed $value) : string {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function read_config_option(string $name) : mixed {
	return 30;
}

function db_fetch_row_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['db'][] = [preg_replace('/\s+/', ' ', $sql), $params];

	return $GLOBALS['row'];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['db'][] = [preg_replace('/\s+/', ' ', $sql), $params];

	return 0;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['db'][] = [preg_replace('/\s+/', ' ', $sql), $params];

	return [];
}

function get_order_string() : string {
	return 'ORDER BY agr.name ASC';
}

function html_nav_bar(mixed ...$args) : string {
	return '';
}

function html_start_box(string $label, mixed ...$args) : void {
	$GLOBALS['label'] = $label;
}

function html_end_box(mixed ...$args) : void {
}

function html_header_sort_checkbox(mixed ...$args) : void {
}

function draw_graph_rules_filter(mixed ...$args) : void {
}

function draw_actions_dropdown(mixed ...$args) : void {
}

function form_start(mixed ...$args) : void {
}

function form_end(mixed ...$args) : void {
}

function form_hidden_box(mixed ...$args) : void {
}

function form_save_button(mixed ...$args) : void {
}

function draw_edit_form(mixed ...$args) : void {
}

function inject_form_variables(array &$form, mixed $values = []) : array {
	return $form;
}

function draw_aggregate_graph_items_list(mixed ...$args) : void {
}

function draw_aggregate_template_graph_config(mixed ...$args) : void {
}

function get_data_query_array(mixed ...$args) : array {
	return [];
}

if ($mode === 'regex-valid' || $mode === 'regex-invalid') {
	// validate_is_regex() calls the global translator and installs the Cacti error handler outside the installer.
	define('IN_CACTI_INSTALL', true);
	eval('function __(string $text, mixed ...$args) : string { return $args === [] ? $text : vsprintf($text, $args); }');
	require_once $root . '/lib/html_utility.php';

	// Mirrors the options the script reads: one valid and, in the invalid mode, one broken pattern.
	$value = $mode === 'regex-valid' ? ['^Traffic .*$'] : ['^Traffic .*$', '('];

	ob_start();
	register_shutdown_function(static function () use ($mode) : void {
		$output = ob_get_clean();

		if ($mode === 'regex-invalid') {
			check(str_contains($output, "ERROR: Regex specified '(', is not a valid Regex: "), 'invalid regex is refused with the message');
			check(!str_contains($output, "'^Traffic"), 'a valid regex is not refused');
		} else {
			check($output === '', 'a valid regex prints nothing');
		}
		print 'passed' . PHP_EOL;
		// The script under test ends with exit(1); report the probe result instead.
		exit(0);
	});

	\cacti_fixture_source_block($root . '/cli/remove_graphs.php', __NAMESPACE__,
		'~(\t+foreach \(\$value as \$item\) \{\n\t+\$valid = validate_is_regex.*?\n\t{4}\}\n)~s', ['value' => $value]);

	exit(0);
}

\cacti_fixture_source_function($root . '/automation_graph_rules.php', 'automation_graph_rules', __NAMESPACE__);
\cacti_fixture_source_function($root . '/aggregate_templates.php', 'aggregate_template_edit', __NAMESPACE__);

$GLOBALS['actions']        = [];
$GLOBALS['item_rows']      = [];
$struct_aggregate_template = [];
$image_types               = [];

// #9216: the count must receive the same bound values as its WHERE clause.
$_REQUEST = ['filter' => 'x', 'rows' => '-1', 'page' => '1', 'status' => '-1', 'snmp_query_id' => '4', 'sort_column' => 'name', 'sort_direction' => 'ASC'];
ob_start();
automation_graph_rules();
ob_end_clean();

$count = array_values(array_filter($GLOBALS['db'], static fn (array $call) : bool => str_contains($call[0], 'COUNT(agr.id)')))[0];
check(substr_count($count[0], '?') === count($count[1]), 'count placeholders match the bound values');
check($count[1] === ['%x%', '%x%', '%x%', '4'], 'count binds the filter and data query');

// #9222: an unknown template id is reported and nothing else renders.
$_REQUEST         = ['id' => '999999'];
$GLOBALS['row']   = [];
$GLOBALS['db']    = [];
$GLOBALS['label'] = '';
set_error_handler(static function (int $severity, string $message, string $file, int $line) : bool {
	throw new \ErrorException($message, 0, $severity, $file, $line);
});
ob_start();
aggregate_template_edit();
$missing = ob_get_clean();

check($GLOBALS['label'] === 'Aggregate Template Does Not Exist', 'missing template box title');
check(str_contains($missing, 'The Aggregate Template does not exist.'), 'missing template message');
check(!str_contains($missing, '<script'), 'missing template draws no editor script');
check(count($GLOBALS['db']) === 1, 'missing template runs no further queries');

// #9261: the total dependent fields show when the total is not None; order_type is untouched.
$_REQUEST       = ['id' => '3'];
$GLOBALS['row'] = ['id' => 3, 'name' => 'Traffic', 'graph_template_id' => 7];
ob_start();
aggregate_template_edit();
$editor = ob_get_clean();

check(str_contains($editor, "var showField = $('#total').val() != '" . AGGREGATE_TOTAL_NONE . "';"), 'total fields show when total is not None');
check(!str_contains($editor, "total_prefix: showField,\n\t\t\t\torder_type: showField,\n\t\t\t});\n\n\t\t\tchangeTotalsType"), 'changeTotals leaves order_type alone');
check(str_contains($editor, 'changeTotalsType();'), 'changeTotals still updates the totals type');

print 'passed' . PHP_EOL;
