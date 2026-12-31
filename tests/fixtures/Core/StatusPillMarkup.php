<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\StatusPillMarkup;

use ErrorException;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Runs the status markup of the Data Collectors, Discovered Devices and
 * Automation Networks lists unchanged, with their original line numbers, and
 * checks every status renders as a theme pill (deviceStatus plus a state
 * class) in a centred column. The page entry points and database are never used.
 */

$root = dirname(__DIR__, 3);
require_once $root . '/include/global_constants.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line) : bool {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$GLOBALS['passed'] = 0;
$GLOBALS['fake']   = [];

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}
	$GLOBALS['passed']++;
}

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function grv(string $name, mixed $default = '') : mixed {
	return $_REQUEST[$name] ?? $default;
}

function htmle(mixed $value) : string {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function read_config_option(string $name) : string {
	return '';
}

function filter_value(mixed $value, string $filter) : string {
	return (string) $value;
}

function snmp_data(mixed $value) : string {
	return (string) $value;
}

function get_uptime(array $host) : string {
	return '';
}

function get_device_description(mixed $id) : string {
	return '';
}

function get_network_description(mixed $id) : string {
	return '';
}

function number_format_i18n(mixed $value) : string {
	return (string) $value;
}

function html_header_sort_checkbox(array $display_text, mixed ...$args) : void {
	$GLOBALS['header'] = $display_text;
}

function form_alternate_row(mixed ...$args) : void {
	$GLOBALS['cells'][] = [];
}

function form_selectable_cell(mixed $contents, mixed $id, string $width = '', string $style_or_class = '') : void {
	$GLOBALS['cells'][array_key_last($GLOBALS['cells'])][] = [(string) $contents, $style_or_class];
}

function form_selectable_ecell(mixed $contents, mixed $id, string $width = '', string $style_or_class = '') : void {
	form_selectable_cell(htmle($contents), $id, $width, $style_or_class);
}

function form_checkbox_cell(mixed ...$args) : void {
}

function form_end_row() : void {
}

// Each fake answer is matched by a fragment of the statement, first match wins.
function fake(string $sql) : mixed {
	foreach ($GLOBALS['fake'] as $fragment => $answer) {
		if (str_contains($sql, $fragment)) {
			return $answer;
		}
	}

	throw new RuntimeException('Unexpected statement: ' . $sql);
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return fake($sql);
}

function db_fetch_row_prepared(string $sql, array $params = []) : mixed {
	return fake($sql);
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	return fake($sql);
}

// Run one list block and return the header and rendered cells.
function render(string $file, string $pattern, array $locals) : array {
	$GLOBALS['header'] = [];
	$GLOBALS['cells']  = [];
	\cacti_fixture_source_block($file, __NAMESPACE__, $pattern, $locals);

	return [$GLOBALS['header'], $GLOBALS['cells']];
}

function is_pill(string $markup, string $state, string $label) : bool {
	return preg_match('/^<span class=["\']deviceStatus ' . $state . '["\']>' . preg_quote($label, '/') . '<\/span>$/', $markup) === 1;
}

// Data Collectors: every collector state is a pill.
$collectors = \cacti_fixture_source_block($root . '/pollers.php', __NAMESPACE__, '/^(\$poller_status = \[.*?^\];)$/ms');
$expected   = [
	POLLER_STATUS_NEW        => ['deviceUnknown', 'New/Idle'],
	POLLER_STATUS_RUNNING    => ['deviceUp', 'Running'],
	POLLER_STATUS_IDLE       => ['deviceRecovering', 'Idle'],
	POLLER_STATUS_DOWN       => ['deviceDown', 'Down'],
	POLLER_STATUS_DISABLED   => ['deviceDisabled', 'Disabled'],
	POLLER_STATUS_RECOVERING => ['deviceDown', 'Recovering'],
	POLLER_STATUS_HEARTBEAT  => ['deviceDown', 'Heartbeat'],
];
check(array_keys($collectors['poller_status']) === array_keys($expected), 'every collector state has a status');

foreach ($expected as $state => [$class, $label]) {
	check(is_pill($collectors['poller_status'][$state], $class, $label), 'collector ' . $label . ' is a ' . $class . ' pill');
}

// Discovered Devices: the SNMP and Status columns are centred Up/Down pills.
$host             = ['host_id' => 0, 'network_id' => 1, 'hostname' => 'h', 'ip' => '192.0.2.1', 'id' => 1, 'sysName' => '', 'sysLocation' => '', 'sysContact' => '', 'sysDescr' => '', 'os' => '', 'mytime' => ''];
[$header, $cells] = render($root . '/automation_devices.php', '/^(\t\$display_text = \[\n\t\t\'host_id\'.*?^\t\}\n)/ms', ['results' => [['snmp' => 1, 'up' => 0] + $host, ['snmp' => 0, 'up' => 1] + $host]]);
check($header['snmp']['align'] === 'center' && $header['up']['align'] === 'center', 'discovered SNMP and Status headers are centred');
check(is_pill($cells[0][10][0], 'deviceUp', 'Up') && is_pill($cells[0][11][0], 'deviceDown', 'Down'), 'discovered SNMP up and status down are pills');
check(is_pill($cells[1][10][0], 'deviceDown', 'Down') && is_pill($cells[1][11][0], 'deviceUp', 'Up'), 'discovered SNMP down and status up are pills');
check($cells[0][10][1] === 'center' && $cells[0][11][1] === 'center', 'discovered SNMP and Status cells are centred');

// Automation Networks: Disabled, Running and Idle keep their colours as centred pills.
$network         = ['id' => 1, 'name' => 'n', 'data_collector' => 'Main', 'sched_type' => SCHEDULE_MANUAL, 'total_ips' => 254, 'up_hosts' => 0, 'snmp_hosts' => 0, 'threads' => 1, 'last_runtime' => 0, 'next_start' => '', 'start_at' => '', 'last_started' => '0000-00-00 00:00:00'];
$GLOBALS['fake'] = [
	'FROM automation_ips'              => ['total' => 0],
	'SUM(up_hosts)'                    => ['up' => 0, 'snmp' => 0],
	'status != "done"'                 => 0,
	'DELETE FROM automation_processes' => true,
];
$running = static fn (int $count) : array => ['status != "done"' => $count] + $GLOBALS['fake'];
$pattern = '/^(\t\$display_text = \[\n\t\t\'name\'.*?^\t\}\n)/ms';
$locals  = ['sched_types' => [SCHEDULE_MANUAL => 'Manual']];

[$header, $cells] = render($root . '/automation_networks.php', $pattern, $locals + ['networks' => [['enabled' => ''] + $network, ['enabled' => 'on'] + $network]]);
check($header['nosort1']['align'] === 'center', 'network Status header is centred');
check(is_pill($cells[0][4][0], 'deviceDisabled', 'Disabled') && $cells[0][4][1] === 'center', 'disabled network is a centred grey pill');
check(is_pill($cells[1][4][0], 'deviceUp', 'Idle'), 'idle network is a green pill');

$GLOBALS['fake'] = $running(2);
[, $cells]       = render($root . '/automation_networks.php', $pattern, $locals + ['networks' => [['enabled' => 'on'] + $network]]);
check(is_pill($cells[0][4][0], 'deviceRecovering', 'Running'), 'running network is an orange pill');

print json_encode(['passed' => $GLOBALS['passed']], JSON_THROW_ON_ERROR) . "\n";
