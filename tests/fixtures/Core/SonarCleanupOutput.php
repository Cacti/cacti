<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the unchanged production code behind the SonarCloud cleanup with its
 * boundaries stubbed: the cacti_log() syslog line breaks, the sortable and
 * select-all table headers, the automation rule SQL previews, the automation
 * field name lookup on a database error, and the --version option of the
 * add_device.php and change_device.php scripts.
 */

namespace Cacti\Test\SonarCleanupOutput;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

const CACTI_SERVER_OS         = 'unix';
const POLLER_VERBOSITY_NONE   = 1;
const POLLER_VERBOSITY_LOW    = 2;
const POLLER_VERBOSITY_HIGH   = 4;
const POLLER_VERBOSITY_DEVDBG = 6;

$GLOBALS['cleanup'] = ['config' => [], 'syslog' => [], 'sql' => [], 'error' => ''];

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}

	$GLOBALS['cleanup']['passed'] = ($GLOBALS['cleanup']['passed'] ?? 0) + 1;
}

function capture(callable $work) : string {
	ob_start();

	try {
		$work();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

// cacti_log() boundaries.
function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['cleanup']['config'][$name] ?? '';
}
function get_selective_log_level() : int {
	return -1;
}
function cacti_system_zone_set() : void {
}
function cacti_browser_zone_set() : void {
}
function cacti_log_file() : string {
	return '/dev/null';
}
function clean_up_lines(string $string) : string {
	return preg_replace('/[\r\n]+/', ' ', $string);
}
function openlog(string $prefix, int $flags, int $facility) : bool {
	return true;
}
function closelog() : bool {
	return true;
}
function syslog(int $priority, string $message) : bool {
	$GLOBALS['cleanup']['syslog'][] = [$priority, $message];

	return true;
}

// Table header boundaries.
function htmle(mixed $text) : string {
	return htmlspecialchars((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
function html_escape(mixed $text) : string {
	return htmle($text);
}
function html_escape_url(mixed $text) : string {
	return htmle($text);
}
function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}
function __esc(string $text, mixed ...$args) : string {
	return htmle(__($text, ...$args));
}
function form_get_table_id() : string {
	return 'table';
}
function form_process_visible_display_text(string $table_id, array $items) : array {
	return $items;
}
function html_header_sort_order(int $page) : array {
	return [];
}
function html_header_sort_column(array|string $display, string $column, string $sort_column, string $sort_direction, array $order, string $primary, string $icon) : array {
	return [is_array($display) ? $display['display'] : $display, $icon, 'ASC', 'left', '', '', ''];
}
function cacti_count(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}
function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}
function get_current_page(bool $basename = true) : string {
	return "list.php?a=1&b='page";
}

// Automation rule boundaries.
/**
 * Stub for db_fetch_assoc_prepared() that returns the queued result, or an
 * empty list when none is queued.
 *
 * @param string $sql    The prepared SQL statement.
 * @param array  $params The bound parameters.
 *
 * @return array|false The queued rows, or false to simulate a database error.
 */
function db_fetch_assoc_prepared(string $sql, array $params = []) : array|false {
	return $GLOBALS['cleanup']['assoc_prepared'] ?? [];
}

/**
 * Stub for automation_function_with_pid() that labels the trace line without
 * reading the automation process id.
 *
 * @param string $functionName The calling function name.
 *
 * @return string The trace label.
 */
function automation_function_with_pid(string $functionName) : string {
	return $functionName . '()';
}
function db_fetch_assoc(string $sql) : array {
	$GLOBALS['cleanup']['sql'][] = $sql;

	return [];
}
function db_error() : string {
	return $GLOBALS['cleanup']['error'];
}
function html_start_box(...$arguments) : void {
}
function html_end_box(...$arguments) : void {
}
function html_header(...$arguments) : void {
}
function draw_tree_devices_filter() : void {
}
function automation_get_matching_device_sql(array &$rule, int $rule_type) : array {
	return ['rows_query' => "SELECT *\n\tFROM host WHERE description = '<b>'"];
}
function automation_get_new_graphs_sql(array $rule) : mixed {
	return $GLOBALS['cleanup']['graphs_sql'];
}

// Command line boundaries.
function display_help() : void {
	throw new RuntimeException('help shown');
}
function display_version() : void {
	throw new RuntimeException('version shown');
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_log', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_log_write', __NAMESPACE__);
// html_header_sort() and html_header_sort_checkbox() record their sortable columns.
\cacti_fixture_source_function($root . '/lib/html.php', 'html_header_sort_register', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html.php', 'html_header_sort', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html.php', 'html_header_sort_checkbox', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html.php', 'html_header_checkbox', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/api_automation.php', 'display_match_rule_items', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/api_automation.php', 'display_graph_rule_items', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/api_automation.php', 'get_field_names', __NAMESPACE__);

// Syslog gets one line per message at the level its prefix selects.
$GLOBALS['cleanup']['config'] = ['log_destination' => 2, 'log_perror' => 'on', 'log_pwarn' => 'on', 'log_pstats' => 'on', 'log_verbosity' => 5];

foreach ([
	["ERROR: disk\nfull", LOG_CRIT],
	["WARNING: slow\r\npoll", LOG_WARNING],
	["STATS: Time:1\nItems:2", LOG_INFO],
	["NOTICE: one\ntwo", LOG_INFO],
] as [$message, $level]) {
	$GLOBALS['cleanup']['syslog'] = [];
	cacti_log($message, false, 'AUTH');
	$entry = $GLOBALS['cleanup']['syslog'][0] ?? [null, ''];
	check($entry[0] === $level && !preg_match('/[\r\n]/', $entry[1]) && str_starts_with($entry[1], 'AUTH: '), 'syslog line for ' . strtok($message, ':'));
}

// The sortable headers print the caller's sort URL and form action escaped.
$output = capture(fn () => html_header_sort(['name' => ['display' => 'Name']], 'name', 'ASC', 1, "rules.php?id=1&page=2'x"));
check(str_contains($output, "sort-page='rules.php?id=1&amp;page=2&apos;x'"), 'sort header escapes the sort URL');

$output = capture(fn () => html_header_sort(['name' => ['display' => 'Name']], 'name', 'ASC'));
check(str_contains($output, "sort-page='list.php?a=1&amp;b=&apos;page'"), 'sort header escapes the current page');

$output = capture(fn () => html_header_sort_checkbox(['name' => ['display' => 'Name']], 'name', 'ASC', true, "list.php?a=1&b='x"));
check(str_contains($output, "action='list.php?a=1&amp;b=&apos;x'") && !str_contains($output, "b='x"), 'sort checkbox header escapes the form action');

$output = capture(fn () => html_header_checkbox(['name' => 'Name'], true, "list.php?a=1&b='x"));
check(str_contains($output, "action='list.php?a=1&amp;b=&apos;x'") && !str_contains($output, "b='x"), 'checkbox header escapes the form action');

// The automation rule previews escape the SQL and the database error.
$GLOBALS['cleanup']['error'] = '<i>bad</i>';
$rule                        = ['id' => 3];
$output                      = capture(fn () => display_match_rule_items('Devices', $rule, 1, 'automation_graph_rules.php'));
check(str_contains($output, '<div id="sql_device_query"') && str_contains($output, '&lt;b&gt;') && str_contains($output, '<br>&nbsp;&nbsp;&nbsp;&nbsp;FROM') && str_contains($output, '&lt;i&gt;bad&lt;/i&gt;') && !str_contains($output, '<i>bad'), 'device rule preview escapes the query and the error');

$GLOBALS['cleanup']['sql']        = [];
$GLOBALS['cleanup']['graphs_sql'] = ['indexes_query' => "SELECT '<b>'\nFROM host_snmp_cache"];
$output                           = capture(fn () => display_graph_rule_items('Graphs', $rule, 2, 'automation_graph_rules.php'));
check(str_contains($output, '<div id="sql_query"') && str_contains($output, 'SELECT &apos;&lt;b&gt;&apos;<br>FROM') && !str_contains($output, '<i>bad'), 'graph rule preview escapes the query and the error');
check($GLOBALS['cleanup']['sql'] === ["SELECT '<b>'\nFROM host_snmp_cache"], 'graph rule preview runs the query');

$GLOBALS['cleanup']['graphs_sql'] = ['indexes_query' => ''];
$output                           = capture(fn () => display_graph_rule_items('Graphs', $rule, 2, 'automation_graph_rules.php'));
check(str_contains($output, 'Warning matching Graph Rule returned no matches') && str_contains($output, '&lt;i&gt;bad&lt;/i&gt;'), 'graph rule preview without a query escapes the error');

// The automation field name lookup returns an empty list on a database error.
$GLOBALS['cleanup']['config']['log_verbosity'] = POLLER_VERBOSITY_NONE;
$GLOBALS['cleanup']['assoc_prepared']          = false;
check(get_field_names('5') === [], 'field name lookup returns an empty list on a database error');

$GLOBALS['cleanup']['assoc_prepared'] = [['field_name' => 'ifIndex']];
check(get_field_names('5') === [['field_name' => 'ifIndex']], 'field name lookup returns the query rows');
unset($GLOBALS['cleanup']['assoc_prepared']);

// --version with a value next to other options sets the SNMP version; alone it shows the version.
$loops = [
	'/cli/add_device.php'    => '/^(\tforeach \(\$parms as \$parameter\) \{\n.*?\n\t\}\n)/ms',
];

$vars = \cacti_fixture_source_block($root . '/cli/add_device.php', __NAMESPACE__, $loops['/cli/add_device.php'], ['parms' => ['--version=3', '--quiet']]);
check($vars['snmp_ver'] === '3' && $vars['quietMode'] === true, 'add_device.php --version=3 sets the SNMP version');

require_once $root . '/include/vendor/autoload.php';
$command         = new \Cacti\Console\Command\ChangeDeviceCommand();
$_SERVER['argv'] = ['change_device.php', '--id=7', '--version= 2 '];
$vars            = \cacti_fixture_source_block($root . '/cli/change_device.php', __NAMESPACE__, '~^(\$args = array_values\(array_map\(.*?^\)\);)~ms');
$input           = \Cacti\Console\Input\ArgumentParser::parse($command->spec(), $vars['args']);
check(trim($input->setting('snmp-version')) === '2' && !$input->flag('version'), 'change_device.php --version=2 sets the SNMP version');

foreach (['-v', '-V', '--version'] as $flag) {
	$run = \Cacti\Console\Testing\ConsoleTester::of($command)->run(['change_device', $flag]);
	check($run->status === 0 && str_contains($run->output, 'Version'), 'change_device.php ' . $flag . ' alone shows the version');
}

foreach ($loops as $script => $loop) {
	foreach (['-v', '-V', '--version'] as $flag) {
		try {
			\cacti_fixture_source_block($root . $script, __NAMESPACE__, $loop, ['parms' => [$flag]]);
			$shown = false;
		} catch (RuntimeException $e) {
			$shown = $e->getMessage() === 'version shown';
		}

		check($shown, basename($script) . ' ' . $flag . ' alone shows the version');
	}
}

print json_encode(['passed' => $GLOBALS['cleanup']['passed']], JSON_THROW_ON_ERROR) . "\n";
