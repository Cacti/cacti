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
 *     cli/add_graphs.php, cli/apply_automation_rules.php and the Cacti log
 *     exclusion filter in lib/clog_webapi.php made the same mistake;
 *   - aggregate_templates.php edited an unknown template id with warnings and
 *     a TypeError (#9222).
 * The checked-in functions and the option check run unchanged with their
 * original line numbers against a recorded fake database.
 *
 *   php AutomationAggregateReportDefects.php [pages|regex-valid|regex-invalid|
 *       add-graphs-value-regex|add-graphs-exclude-regex|apply-rules-regex|clog-exclude-regex]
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

	require_once $root . '/include/vendor/autoload.php';
	$errors = \Cacti\Console\Output\Stream::memory();
	$out    = new \Cacti\Console\Output\Console(\Cacti\Console\Output\Stream::memory(), $errors);
	\cacti_fixture_source_block($root . '/lib/Console/Command/RemoveGraphsCommand.php', __NAMESPACE__,
		'~^(\t\tforeach \(\$regexes as \$item\) \{.*?^\t\t\})~ms', ['regexes' => $value, 'out' => $out]);
	$output = $errors->contents();

	if ($mode === 'regex-invalid') {
		check(str_contains($output, "ERROR: Regex specified '(', is not a valid Regex: "), 'invalid regex is refused with the message');
		check(!str_contains($output, "'^Traffic"), 'a valid regex is not refused');
	} else {
		check($output === '', 'a valid regex prints nothing');
	}

	print 'passed' . PHP_EOL;

	exit(0);
}

$regex_modes = ['add-graphs-value-regex', 'add-graphs-exclude-regex', 'apply-rules-regex', 'clog-exclude-regex'];

if (in_array($mode, $regex_modes, true)) {
	// validate_is_regex() calls the global translator and installs the Cacti error handler outside the installer.
	define('IN_CACTI_INSTALL', true);
	eval('function __(string $text, mixed ...$args) : string { return $args === [] ? $text : vsprintf($text, $args); }');
	require_once $root . '/lib/html_utility.php';
}

if ($mode === 'add-graphs-value-regex' || $mode === 'add-graphs-exclude-regex') {
	// The --snmp-value-regex and --snmp-value-exclude checks of cli/add_graphs.php.
	[$option, $label] = $mode === 'add-graphs-value-regex' ? ['snmp-value-regex', 'Regex'] : ['snmp-value-exclude', 'Exclude Regex'];
	$pattern          = '~case \'' . $option . '\':\n.*?(\t+foreach \(\$value as \$item\) \{\n\t+(?:\$valid = |if \(!)validate_is_regex.*?\n\t{4}\}\n)~s';

	// A valid pattern passes without output.
	ob_start();
	\cacti_fixture_source_block($root . '/cli/add_graphs.php', __NAMESPACE__, $pattern, ['value' => ['^eth[0-9]+$']]);
	check(ob_get_clean() === '', "add_graphs.php --$option accepts a valid regex");

	// An invalid one is refused with the reason, and the script exits.
	ob_start();
	register_shutdown_function(static function () use ($option, $label) : void {
		$output = ob_get_clean();

		check(str_contains($output, "ERROR: $label specified '(', is not a valid Regex: "), "add_graphs.php --$option refuses an invalid regex with the reason");
		print 'passed' . PHP_EOL;
		// The script under test ends with exit(1); report the probe result instead.
		exit(0);
	});
	\cacti_fixture_source_block($root . '/cli/add_graphs.php', __NAMESPACE__, $pattern, ['value' => ['(']]);

	throw new RuntimeException("Failed: add_graphs.php --$option accepted an invalid regex");
}

if ($mode === 'apply-rules-regex') {
	// The --hostname and --description filters of cli/apply_automation_rules.php.
	eval('namespace ' . __NAMESPACE__ . '; function db_qstr(string $value) : string { return "\'" . addslashes($value) . "\'"; }');

	foreach (['hostname', 'description'] as $field) {
		$pattern = '~^(\t\tif \(\$' . $field . ' !== \'\'\) \{.*?^\t\t\})~ms';

		$valid = \cacti_fixture_source_block($root . '/lib/Console/Command/ApplyAutomationRulesCommand.php', __NAMESPACE__, $pattern, [$field => '^web[0-9]+$', 'sql_where' => '']);
		check(str_contains($valid['sql_where'], "h.$field RLIKE '^web[0-9]+$'"), "apply_automation_rules.php matches a valid --$field regex");

		$invalid = \cacti_fixture_source_block($root . '/lib/Console/Command/ApplyAutomationRulesCommand.php', __NAMESPACE__, $pattern, [$field => 'web(', 'sql_where' => '']);
		check(!str_contains($invalid['sql_where'], 'RLIKE'), "apply_automation_rules.php does not use an invalid --$field regex");
		check(str_contains($invalid['sql_where'], "h.$field LIKE '%web(%'"), "apply_automation_rules.php still matches an invalid --$field as text");
	}

	print 'passed' . PHP_EOL;

	exit(0);
}

if ($mode === 'clog-exclude-regex') {
	// The exclusion filter of the Cacti log viewer.
	eval('namespace ' . __NAMESPACE__ . '; function cacti_log(string $message, mixed ...$args) : void { $GLOBALS["log"][] = $message; }');
	$pattern = '~\n(\tforeach \(\$logcontents as \$item\) \{\n.*?\n\t\}\n)~s';
	$lines   = ['2026-12-05 Admin logged in', '2026-12-05 SYSTEM STATS: Time:1'];
	$locals  = ['logcontents' => $lines, 'should_expand' => false, 'exclude_reported' => false, 'linecolor' => false];

	// A valid exclusion drops the matching line.
	$GLOBALS['log'] = [];
	ob_start();
	\cacti_fixture_source_block($root . '/lib/clog_webapi.php', __NAMESPACE__, $pattern, $locals + ['exclude_regex' => '/Admin/']);
	$output = ob_get_clean();
	check(!str_contains($output, 'Admin logged in') && str_contains($output, 'SYSTEM STATS'), 'a valid exclusion regex drops the matching line');
	check($GLOBALS['log'] === [], 'a valid exclusion regex is not reported');

	// An invalid one is reported once, and every line is shown.
	$GLOBALS['log'] = [];
	ob_start();
	\cacti_fixture_source_block($root . '/lib/clog_webapi.php', __NAMESPACE__, $pattern, $locals + ['exclude_regex' => '(']);
	$output = ob_get_clean();
	check(str_contains($output, 'Admin logged in') && str_contains($output, 'SYSTEM STATS'), 'an invalid exclusion regex drops no line');
	check(count($GLOBALS['log']) === 1 && str_contains($GLOBALS['log'][0], 'Cacti Log Exclude Regex "(" is Invalid'), 'an invalid exclusion regex is reported once');

	print 'passed' . PHP_EOL;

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

// A known template draws the editor. Its script is run in a browser by
// tests/e2e/tests/aggregate-template-totals.spec.js (#9261).
$_REQUEST       = ['id' => '3'];
$GLOBALS['row'] = ['id' => 3, 'name' => 'Traffic', 'graph_template_id' => 7];
ob_start();
aggregate_template_edit();
$editor = ob_get_clean();

check($GLOBALS['label'] === 'Aggregate Template [edit: Traffic]', 'known template box title');
check(str_contains($editor, '<script'), 'known template draws the editor script');

print 'passed' . PHP_EOL;
