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

namespace CactiHttpPollerActionFixture;

use RuntimeException;

/*
 * Request-coverage probe for the HTTP poller action.
 *
 * The action is wired into cmd.php, remote_agent.php, the data source test,
 * the poller cache helper, the data template editor and the 1.3.0 upgrade.
 * Those entry points run as CLI or web scripts that Pest cannot include, so
 * each function is loaded in isolation with its database and logging
 * boundaries stubbed, and the top-level poller loops of cmd.php and
 * cmd_realtime.php are compiled from their own lines.  The HTTP client is
 * real: cacti_http_multi() against the loopback test server, or a refused
 * loopback port where a failure is the point.
 */

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/vendor/autoload.php';
require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';
require $root . '/lib/CactiHttpPoller.php';
require $root . '/tests/Helpers/HttpTestServer.php';

define('CACTI_SERVER_OS', 'unix');
define('CACTI_PATH_BASE', $root);
define('CACTI_PATH_LIBRARY', $root . '/lib');

// classes do not fall back to the global namespace the way functions do
class_alias(\CactiHttpPoller::class, __NAMESPACE__ . '\CactiHttpPoller');
class_alias(\CactiHttpPollItem::class, __NAMESPACE__ . '\CactiHttpPollItem');

// Exercise the Windows command-path conversion without starting an external process.
const CACTI_SERVER_OS  = 'win32';
const CACTI_CONNECTION = 'online';
const HTTP_HASH        = '5d4a0c2b7f8e41a69b3c1e07d2f6a8b4';
const REFUSED          = 'https://127.0.0.1:1/stats';

$GLOBALS['fixture_rows']     = [];
$GLOBALS['fixture_executes'] = [];
$GLOBALS['fixture_request']  = [];

/**
 * Fail the probe with $message unless $condition holds.
 *
 * @return void
 */
function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

/**
 * Stub: device 3 fails its availability check.
 *
 * @param array<string, mixed> $item
 *
 * @return bool
 */
function ping_and_reindex_check(array &$item, bool $mibs, int $script_timeout) : bool {
	$GLOBALS['pinged'][] = $item['local_data_id'];

	return $item['host_id'] == 3;
}

/**
 * Build a poller_item row for the HTTP action.
 *
 * @return array<string, int|string>
 */
function http_row(int $local_data_id, string $url, string $pointer, string $options = '') : array {
	return [
		'host_id'       => 2,
		'local_data_id' => $local_data_id,
		'rrd_name'      => 'value',
		'action'        => POLLER_ACTION_HTTP,
		'arg1'          => $url,
		'arg2'          => $pointer,
		'arg3'          => $options,
	];
}

/**
 * Stub: logging is not part of the behaviour under test.
 *
 * @param mixed $message
 * @param mixed $print
 * @param mixed $type
 * @param mixed $level
 *
 * @return void
 */
function cacti_log($message, $print = false, $type = '', $level = 0) {
	$GLOBALS['fixture_logs'][] = $message;

	if (!empty($GLOBALS['expire_on_fetch']) && str_contains($message, ' HTTP: Polled ')) {
		$GLOBALS['start'] -= $GLOBALS['poller_interval'] + 1;
	}
}

/**
 * Stub: data source debug logging is discarded.
 *
 * @param mixed      $message
 * @param null|mixed $data
 * @param mixed      $level
 *
 * @return void
 */
function dsv_log($message, $data = null, $level = 0) {
}

/**
 * Stub: report every message as enabled at its own level.
 *
 * @param mixed $host_id
 * @param mixed $level
 *
 * @return int
 */
function debug_level($host_id, $level) {
	return $level;
}

/**
 * Stub: spine_log_level is 2 and every other setting is '4'.
 *
 * @param mixed $name
 * @param mixed $force
 *
 * @return int|string
 */
function read_config_option($name, $force = false) {
	return $GLOBALS['handoff_config'][$name] ?? ($name === 'spine_log_level' ? 2 : '4');
}

/**
 * Stub: count() that tolerates non-countable values.
 *
 * @param mixed $value
 *
 * @return int
 */
function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

/**
 * Stub: map rows to $key => $key_value.
 *
 * @param mixed $array
 * @param mixed $key
 * @param mixed $key_value
 *
 * @return array<array-key, mixed>
 */
function array_rekey($array, $key, $key_value) {
	return array_column($array, $key_value, $key);
}

/**
 * Stub: replace |host_hostname| with the loopback test server.
 *
 * @param mixed $string
 * @param mixed $l_escape
 * @param mixed $r_escape
 * @param mixed $host_id
 *
 * @return string
 */
function substitute_host_data($string, $l_escape, $r_escape, $host_id) {
	return str_replace($l_escape . 'host_hostname' . $r_escape, '127.0.0.1', $string);
}

/**
 * Stub: fail the probe on a non-numeric request value.
 *
 * @param mixed $value
 * @param mixed $name
 *
 * @return void
 */
function input_validate_input_number($value, $name = '') {
	check(is_numeric($value), "$name is not numeric");
}

/**
 * Stub: read an unfiltered request value from the fixture request.
 *
 * @param mixed $name
 * @param mixed $default
 *
 * @return mixed
 */
function gnrv($name, $default = '') {
	return $GLOBALS['fixture_request'][$name] ?? $default;
}

/**
 * Stub: read a filtered request value from the fixture request.
 *
 * @param mixed $name
 * @param mixed $filter
 * @param mixed $options
 *
 * @return mixed
 */
function gfrv($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	return $GLOBALS['fixture_request'][$name] ?? 0;
}

/**
 * Stub: untranslated text with sprintf arguments applied.
 *
 * @param mixed $text
 *
 * @return string
 */
function __($text, ...$args) {
	return $args === [] ? $text : vsprintf($text, $args);
}

/**
 * Stub: HTML-escape a value.
 *
 * @param mixed $string
 *
 * @return string
 */
function htmle($string) {
	return htmlspecialchars((string) $string);
}

/**
 * Stub: whether a request value is missing from the fixture request.
 *
 * @param mixed $name
 *
 * @return bool
 */
function ierv($name) {
	return !isset($GLOBALS['fixture_request'][$name]);
}

/**
 * Stub: read a request value from the fixture request.
 *
 * @param mixed $name
 * @param mixed $default
 *
 * @return mixed
 */
function grv($name, $default = '') {
	return $GLOBALS['fixture_request'][$name] ?? $default;
}

/**
 * Stub: record the box header text the editor would print.
 *
 * @param mixed $title
 * @param mixed $width
 * @param mixed $div
 * @param mixed $cell_padding
 * @param mixed $align
 * @param mixed $add_text
 * @param mixed $add_label
 *
 * @return void
 */
function html_start_box($title, $width, $div, $cell_padding, $align, $add_text = '', $add_label = '') {
	$GLOBALS['fixture_boxes'][] = $add_text;
}

/**
 * Stub: no fixture method is SNMP.
 *
 * @param mixed $data_input_id
 *
 * @return bool
 */
function data_template_is_snmp($data_input_id) {
	return false;
}

/**
 * Stub: no fixture method is a stream.
 *
 * @param mixed $data_input_id
 *
 * @return bool
 */
function data_template_is_stream($data_input_id) {
	return false;
}

/**
 * Stub: every fixture method is allowed.
 *
 * @param mixed $data_input_id
 *
 * @return bool
 */
function data_input_whitelist_check($data_input_id) {
	return true;
}

/**
 * Stub: every fixture data source item is named value.
 *
 * @param mixed $data_template_rrd_id
 *
 * @return string
 */
function get_data_source_item_name($data_template_rrd_id) {
	return 'value';
}

/**
 * Stub: return the poller cache row instead of building its SQL.
 *
 * @param mixed $host_id
 * @param mixed $host_field_override
 * @param mixed $local_data_id
 * @param mixed $rrd_step
 * @param mixed $poller_action_id
 * @param mixed $data_source_item_name
 * @param mixed $num_rrd_items
 * @param mixed $arg1
 * @param mixed $arg2
 * @param mixed $arg3
 *
 * @return array<string, mixed>
 */
function api_poller_cache_item_add($host_id, $host_field_override, $local_data_id, $rrd_step, $poller_action_id, $data_source_item_name, $num_rrd_items, $arg1 = '', $arg2 = '', $arg3 = '') {
	return compact('host_id', 'local_data_id', 'poller_action_id', 'data_source_item_name', 'arg1', 'arg2', 'arg3');
}

/** Return a successful reply for the local worker. */
function exec_poll_php(string $command, bool $using_proc_function, array|false $pipes, mixed $proc_fd, float $timeout = 0.0, bool &$worker_healthy = true, array $item = []) : string {
	$worker_healthy = true;

	return "42\n";
}

/** The remote agent must still return its HTTP results when the script server cannot start. */
function script_server_open(string $environment, int|string $poller_id, string $connection_mode = 'online', float $timeout = 0.0) : array {
	return [false, false, false];
}

/**
 * Stub: record an upgrade statement instead of running it.
 *
 * @param mixed $sql
 * @param mixed $params
 * @param mixed $log
 *
 * @return bool
 */
function db_install_execute($sql, $params = [], $log = true) {
	$GLOBALS['fixture_executes'][] = [$sql, $params];

	return true;
}

/**
 * Stub: the data template row, or the test device.
 *
 * @param mixed $sql
 * @param mixed $params
 * @param mixed $log
 *
 * @return array<string, int|string>
 */
function db_fetch_row_prepared($sql, $params = [], $log = true) {
	if (str_contains($sql, 'FROM data_template_data AS dtd')) {
		return ['id'        => 13, 'type_id' => DATA_INPUT_TYPE_HTTP, 'data_template_data_id' => 50,
			'data_template_id' => 7, 'active' => 'on', 'rrd_step' => 300, 'name' => 'Get HTTP JSON Data'];
	}

	return ['id' => 2, 'hostname' => '127.0.0.1'];
}

/**
 * Stub: the HTTP method id, the template data id, or 0.
 *
 * @param mixed $sql
 * @param mixed $params
 * @param mixed $col_name
 * @param mixed $log
 *
 * @return int|string
 */
function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true) {
	if (str_contains($sql, 'FROM poller_item') && str_contains($sql, 'LIMIT 1') && str_contains($sql, 'AND action = ?')) {
		check($params === [$GLOBALS['handoff_poller'], POLLER_ACTION_HTTP], 'handoff existence query selected the wrong poller or action');

		return count($GLOBALS['handoff_rows']);
	}

	if (str_contains($sql, 'FROM data_input WHERE hash = ?')) {
		return 13;
	}

	if (str_contains($sql, 'hash = "' . HTTP_HASH . '"')) {
		return $params[0] == 13 ? 13 : '';
	}

	if (str_contains($sql, 'local_data_id = 0')) {
		return $GLOBALS['fixture_template_dtd'];
	}

	return 0;
}

/**
 * Stub: input fields or poller items from the fixture globals.
 *
 * @param mixed $sql
 * @param mixed $params
 * @param mixed $log
 *
 * @return array<int, array<string, mixed>>
 */
function db_fetch_assoc_prepared($sql, $params = [], $log = true) {
	if (str_contains($sql, 'FROM poller_item AS pi')) {
		$GLOBALS['handoff_query'] = [$sql, $params];

		return $GLOBALS['handoff_rows'];
	}

	if (str_contains($sql, 'dif.type_code IN')) {
		return $GLOBALS['fixture_fields'][$params[0]] ?? [];
	}

	if (str_contains($sql, 'AND action = ?')) {
		$ids = array_map('intval', array_slice($params, 2));

		return array_values(array_filter($GLOBALS['fixture_rows'], fn ($row) => $row['action'] == $params[1] && in_array($row['local_data_id'], $ids, true)));
	}

	return array_values(array_filter($GLOBALS['fixture_rows'], fn ($row) => $row['local_data_id'] == $params[1]));
}

function set_config_option(string $name, string $value) : void {
	$GLOBALS['handoff_config'][$name] = $value;
}

function exec_into_array(string $command) : array {
	check(str_ends_with($command, ' --version'), 'unexpected Spine command');
	$GLOBALS['version_calls']++;

	return $GLOBALS['version_output'];
}

function exec_background(string $program, string $args, string $redirect) : void {
	$GLOBALS['handoff_command'] = [$program, $args, $redirect];
}

function db_column_exists(string $table, string $column) : bool {
	return $table === 'sites' && $column === 'disabled';
}

function display_version() : void {
	print 'Cacti Legacy Poller, Version fixture' . PHP_EOL;
}

function db_execute(string $sql, bool $log, $connection) : void {
	$GLOBALS['walk_rows'][] = $sql;
}

function db_execute_prepared(string $sql, array $params, bool $log = true, $connection = false) : void {
	if (!empty($GLOBALS['expire_on_fetch'])) {
		$GLOBALS['walk_updates'][] = [$sql, $params];

		return;
	}

	check(str_contains($sql, 'INSERT IGNORE INTO poller_output'), 'unexpected HTTP-only write');
	$GLOBALS['handoff_writes'][] = $params;
}

function db_qstr(string $value, $connection) : string {
	return "'" . str_replace("'", "''", $value) . "'";
}

function boost_flush_output_batch(array $rows, $connection) : void {
	$GLOBALS['handoff_boost'] = $rows;
}

function record_cmdphp_done() : void {
	$GLOBALS['handoff_done'] = true;
}

function db_close() : void {
	check(!empty($GLOBALS['handoff_done']), 'HTTP-only poll closed before recording completion');
	$GLOBALS['handoff_closed'] = true;
}

cacti_fixture_source_function($root . '/poller.php', 'poller_spine_version', __NAMESPACE__);
cacti_fixture_source_function($root . '/poller.php', 'poller_start_http_handoff', __NAMESPACE__);
cacti_fixture_source_function($root . '/cmd.php', 'http_only_poll', __NAMESPACE__);

require_once $root . '/lib/script_server.php';
cacti_fixture_source_function($root . '/lib/poller.php', 'script_server_close', __NAMESPACE__);

// collect_device_data() masks SNMP credentials in its debug log.
cacti_fixture_source_function($root . '/lib/poller.php', 'poller_redact_snmp_secrets', __NAMESPACE__);

// No script data input method of this fixture has a secret input field.
function poller_redact_script_item(string $command, array $item, string $reply, mixed $output, string $stored = '') : array {
	return [$command, (string) $output, $stored];
}

function poller_log_level_enabled(mixed $level) : bool {
	return true;
}
cacti_fixture_source_function($root . '/cmd.php', 'collect_device_data', __NAMESPACE__);
cacti_fixture_source_function($root . '/cmd.php', 'http_prefetch_items', __NAMESPACE__);
cacti_fixture_source_function($root . '/cmd.php', 'http_check_hosts', __NAMESPACE__);
cacti_fixture_source_function($root . '/remote_agent.php', 'poll_for_data', __NAMESPACE__);
cacti_fixture_source_function($root . '/lib/utility.php', 'get_http_input_fields', __NAMESPACE__);
cacti_fixture_source_function($root . '/lib/functions.php', 'test_data_source', __NAMESPACE__);
cacti_fixture_source_function($root . '/data_templates.php', 'data_template_is_http', __NAMESPACE__);
cacti_fixture_source_function($root . '/install/upgrades/1_3_0.php', 'upgrade_http_data_input', __NAMESPACE__);
cacti_fixture_source_function($root . '/lib/utility.php', 'update_poller_cache', __NAMESPACE__);

/**
 * Compile one file's top-level blocks, each found by its first and last line.
 *
 * @param string                            $file   checked-in source file
 * @param list<array{0: string, 1: string}> $blocks start and end patterns, in file order
 *
 * @return string temporary file for the caller to require in its own scope and unlink
 */
function source_blocks(string $file, array $blocks) : string {
	$ranges = [];

	foreach ($blocks as [$start, $end]) {
		$ranges[] = cacti_fixture_source_range($file, $start, $end);
	}

	return cacti_fixture_source_lines($file, $ranges, __NAMESPACE__);
}

// cmd.php: one request serves both items on /stats, the third endpoint fails
$base   = cacti_http_test_server()['url'];
$seen   = count(cacti_http_test_requests());
$poller = new CactiHttpPoller();

$items = [
	http_row(9, "$base/stats", '/in'),
	http_row(10, "$base/stats", '/out', '{"scale":8}'),
	http_row(11, "$base/down", '/in'),
];

http_prefetch_items($poller, $items);

$error_ds = [];
$outputs  = [];

foreach ($items as $item) {
	$outputs[] = collect_device_data($item, $error_ds, 25);
}

$requests = count(cacti_http_test_requests()) - $seen;

// a script server item in the same walk still reaches its own case
$using_proc_function = true;
$pipes               = [];
$script              = ['host_id' => 2, 'local_data_id' => 8, 'action' => POLLER_ACTION_SCRIPT_PHP, 'arg1' => 'ss_fixture'];

$outputs[] = collect_device_data($script, $error_ds, 25);

check($requests === 2, "cmd.php made $requests requests for two endpoints");
check($outputs === ['5', '56.0', 'U', '42'], 'cmd.php outputs were ' . json_encode($outputs));
check($error_ds === [11 => 11], 'cmd.php error list was ' . json_encode($error_ds));

// an item that was never prefetched reports U instead of reusing stale output
$error_ds = [];
$item     = http_row(12, "$base/stats", '/in');

check(collect_device_data($item, $error_ds, 25) === 'U', 'unfetched item was not U');
check($error_ds === [12 => 12], 'unfetched item was not counted as an error');

// cmd.php's poller loop prefetches the HTTP items of every device that is up before it walks them
$down_row             = ['host_id' => 3] + http_row(14, "$base/stats", '/in');
$poller_items         = [http_row(9, "$base/stats", '/in'), $script, http_row(10, "$base/stats", '/out'), $down_row];
$mibs                 = false;
$script_timeout       = 25;
$start                = microtime(true);
$poller_interval      = 300;
$GLOBALS['pinged']    = [];
$loop                 = source_blocks($root . '/cmd.php', [
	["~^require_once\(CACTI_PATH_LIBRARY \. '/CactiHttpPoller\.php'\);$~", '~~'],
	['~^\$http_outputs = \[\];$~', '~^\$http_reasons = \[\];$~'],
	['~^global \$http_outputs, \$http_reasons;$~', '~~'],
	['~^// one request per device and endpoint~', '~^}$~'],
	['~^\t\$host_checks = \[\];$~', '~^\t\$elapsed\s+= \[\];$~'],
	['~^\tif \(cacti_sizeof\(\$http_items\)\) \{$~', '~^\t}$~'],
]);

try {
	require $loop;
} finally {
	unlink($loop);
}

check(array_column($http_items, 'local_data_id') === [9, 10], 'cmd.php selected ' . json_encode($http_items));
check($http_outputs === ['9:value' => '5', '10:value' => '7'], 'cmd.php prefetched ' . json_encode($http_outputs));
check($GLOBALS['pinged'] === [9, 14] && $host_checks[3]['down'] === true, 'cmd.php checked ' . json_encode($GLOBALS['pinged']));

$host_branch = source_blocks($root . '/cmd.php', [['~^\t\tif \(\$new_host && !empty~', '~^\t\t}$~']]);
$new_host    = true;

try {
	foreach ([3, 7] as $host_id) {
		$item = ['host_id' => $host_id, 'local_data_id' => 99];
		require $host_branch;
		check($host_down === ($host_id === 3), 'poll loop did not reuse the down status or check a new device');
	}

	check(end($GLOBALS['pinged']) === 99, 'new device was not checked');
} finally {
	unlink($host_branch);
}

// Expire the interval immediately after prefetch, without a timing-sensitive sleep.
$poller_items = [
	http_row(21, "$base/stats", '/missing'),
	http_row(22, "$base/stats", '/out'),
	$script + ['rrd_name' => 'script'],
	$down_row,
	['host_id' => 4, 'local_data_id' => 23, 'rrd_name' => 'other'] + $script,
];
$script_server_calls         = 1;
$poller_id                   = 1;
$poller_db_cnn_id            = false;
$host_count                  = 0;
$tot_errors                  = 0;
$medium                      = POLLER_VERBOSITY_MEDIUM;
$hmedium                     = POLLER_VERBOSITY_MEDIUM;
$print_data_to_stdout        = false;
$GLOBALS['expire_on_fetch']  = true;
$GLOBALS['handoff_config']   = ['poller_enabled' => 'on'];
$GLOBALS['pinged']           = [];
$walk                        = source_blocks($root . '/cmd.php', [
	['~^// one request per device and endpoint~', '~^// Try to check device status~'],
]);

try {
	require $walk;
} finally {
	unlink($walk);
	$GLOBALS['expire_on_fetch'] = false;
}

$writes = implode("\n", $GLOBALS['walk_rows']);

foreach (["21, 'value', CURRENT_TIMESTAMP(), 'U'", "22, 'value', CURRENT_TIMESTAMP(), '7'", "8, 'script', CURRENT_TIMESTAMP(), '42'", "23, 'other', CURRENT_TIMESTAMP(), '42'"] as $value) {
	check(substr_count($writes, $value) === 1, 'incomplete mixed walk: ' . $writes);
}
check(!str_contains($writes, '(14, ') && $host_count === 3 && $tot_errors === 1, 'wrong host or error totals');
check($GLOBALS['pinged'] === [21, 14, 23], 'availability checks repeated or missing');

// A poller that is already past its interval stops the ordinary work and logs
// it, never starts the script item, and still drains the HTTP items.
$poller_items = [
	http_row(31, "$base/stats", '/in'),
	$script + ['rrd_name' => 'script'],
	http_row(32, "$base/stats", '/out'),
];
$poller_interval            = 300;
$start                      = microtime(true) - $poller_interval - 1;
$host_count                 = 0;
$tot_errors                 = 0;
$GLOBALS['walk_rows']       = [];
$GLOBALS['fixture_logs']    = [];
$GLOBALS['pinged']          = [];
$GLOBALS['expire_on_fetch'] = true; // the stub then records the walk's UPDATE statements
$walk                       = source_blocks($root . '/cmd.php', [
	['~^// one request per device and endpoint~', '~^// Try to check device status~'],
]);

try {
	require $walk;
} finally {
	unlink($walk);
	$GLOBALS['expire_on_fetch'] = false;
}

$writes   = implode("\n", $GLOBALS['walk_rows']);
$overruns = array_filter($GLOBALS['fixture_logs'], static fn (string $message) : bool => str_contains($message, 'cmd.php poller has run over its polling interval and therefore is ending'));

check(count($overruns) === 1, 'overrun was logged ' . count($overruns) . ' times');
check(!str_contains($writes, "8, 'script'"), 'script item ran after the interval had passed: ' . $writes);
check(substr_count($writes, "31, 'value'") === 1 && substr_count($writes, "32, 'value'") === 1, 'HTTP items were not drained: ' . $writes);

// cmd_realtime.php fetches a device's HTTP rows once, then each item's action
// picks its output: the HTTP item reads the prefetched value, the script server
// item keeps its own path, and an HTTP item without a fetched value is U.
$poller_items = [http_row(9, "$base/stats", '/in'), $script];
$realtime     = source_blocks($root . '/cmd_realtime.php', [
	["~^require_once\(CACTI_PATH_LIBRARY \. '/CactiHttpPoller\.php'\);$~", '~~'],
	['~^\t+\$http_rows = array_filter~', '~^\t+\$http_outputs = cacti_sizeof~'],
]);
$realtime_switch = source_blocks($root . '/cmd_realtime.php', [
	['~^\t+switch \(\$item\[\'action\'\]\) \{$~', '~^\t{5}}$~'],
]);
$using_proc_function = false;
$realtime_outputs    = [];

try {
	require $realtime;

	// The script server item shares the HTTP item's output key, so falling
	// through into the HTTP case would hand it the prefetched value.
	$shared_key = ['local_data_id' => 9, 'rrd_name' => 'value'] + $script;

	foreach ([$poller_items[0], $shared_key, http_row(12, "$base/stats", '/missing')] as $item) {
		unset($output);
		require $realtime_switch;
		$realtime_outputs[] = $output ?? null;
	}
} finally {
	unlink($realtime);
	unlink($realtime_switch);
}

check(array_keys($http_rows) === [0], 'cmd_realtime.php fetched ' . json_encode(array_keys($http_rows)));
check($realtime_outputs === ['5', 'U', 'U'], 'cmd_realtime.php outputs were ' . json_encode($realtime_outputs));

// remote agent poll-now: the HTTP rows of every requested data source are fetched up front
$GLOBALS['fixture_rows']    = [http_row(9, "$base/stats", '/in'), http_row(10, REFUSED, '/out'), ['local_data_id' => 11, 'rrd_name' => 'ss', 'action' => POLLER_ACTION_SCRIPT_PHP, 'arg1' => 'ss_fixture']];
$GLOBALS['fixture_request'] = ['local_data_ids' => ['9', '10', '11'], 'host_id' => 2, 'poller_id' => '1'];

ob_start();
$returned = poll_for_data();
$response = json_decode(ob_get_clean(), true, 4, JSON_THROW_ON_ERROR);

check($returned === false, 'poll_for_data returned a value');
check(array_column($response, 'value') === ['5', 'U', 'U'], 'remote agent values were ' . json_encode($response));
check(array_column($response, 'local_data_id') === ['9', '10', '11'], 'remote agent ids were ' . json_encode($response));

// remote_agent.php loads the HTTP poller with its other libraries
$agent = source_blocks($root . '/remote_agent.php', [["~^require_once\(CACTI_PATH_LIBRARY \. '/CactiHttpPoller\.php'\);$~", '~~']]);

try {
	require $agent;
} finally {
	unlink($agent);
}

// poller cache helper: data source values override the data template
$GLOBALS['fixture_template_dtd'] = 60;
$GLOBALS['fixture_fields']       = [
	50 => [['type_code' => 'http_url', 'value' => 'https://local.example/']],
	60 => [['type_code' => 'http_url', 'value' => 'https://template.example/'], ['type_code' => 'http_timeout', 'value' => '2']],
];

$fields = get_http_input_fields(50, 7);

check($fields === ['http_url' => 'https://local.example/', 'http_timeout' => '2'], 'merged fields were ' . json_encode($fields));

// the poller cache writes one HTTP item carrying the URL, pointer and encoded options
$GLOBALS['fixture_template_dtd'] = 60;
$GLOBALS['fixture_fields']       = [
	50 => [['type_code' => 'http_url', 'value' => 'https://|host_hostname|/stats'], ['type_code' => 'http_json_pointer', 'value' => '/in']],
	60 => [['type_code' => 'http_scale', 'value' => '8']],
];

check(update_poller_cache(['id' => 21], false, 1) === [], 'HTTP cache item requires a host ID');

$cache = update_poller_cache(['id' => 21, 'host_id' => 2], false, 1);

$expected = [
	'host_id'               => 2,
	'local_data_id'         => 21,
	'poller_action_id'      => POLLER_ACTION_HTTP,
	'data_source_item_name' => 'value',
	'arg1'                  => 'https://127.0.0.1/stats',
	'arg2'                  => '/in',
	'arg3'                  => '{"scale":8}',
];

check($cache === [$expected], 'poller cache items were ' . json_encode($cache));

// data source test: a refused endpoint fails, so automation does not create the graph
$GLOBALS['fixture_template_dtd'] = 50;
$GLOBALS['fixture_fields']       = [
	50 => [['type_code' => 'http_url', 'value' => 'https://|host_hostname|:1/stats'], ['type_code' => 'http_json_pointer', 'value' => '/in']],
];

check(test_data_source(7, 2) === false, 'test_data_source accepted a refused endpoint');

// data template editor recognises only the HTTP system method
check(data_template_is_http(13) === true, 'data_template_is_http missed the HTTP method');
check(data_template_is_http(1) === false, 'data_template_is_http matched another method');

// and, like SNMP Get, offers no button for a second item on an HTTP template
$editor = source_blocks($root . '/data_templates.php', [
	['~^\t\$isSNMPGet = false;$~', '~^\t\$isStream  = false;$~'],
	['~^\t+\$isSNMPGet = data_template_is_snmp~', '~^\t+\$isStream  = data_template_is_stream~'],
	['~^\t// SNMP and HTTP gets write exactly one item per Data Source$~', '~^\t}$~'],
]);

$GLOBALS['fixture_request'] = ['id' => 7];
$GLOBALS['fixture_boxes']   = [];
$readOnly                   = false;

try {
	foreach ([13, 1] as $data_input_id) {
		$template_data = ['data_input_id' => $data_input_id];

		require $editor;
	}
} finally {
	unlink($editor);
}

check($GLOBALS['fixture_boxes'][0] === '' && is_array($GLOBALS['fixture_boxes'][1]), 'item buttons were ' . json_encode($GLOBALS['fixture_boxes']));

// the global tables name the method and its concurrency setting
$poller_intervals      = [];
$cron_intervals        = [];
$poller_options        = [];
$poller_sync_intervals = [];
$settings              = [];
$globals               = [
	source_blocks($root . '/include/global_arrays.php', [['~^\$input_types = \[$~', '~^\];$~'], ['~^\$hash_system_data_inputs = \[$~', '~^\];$~']]),
	source_blocks($root . '/include/global_settings.php', [['~^\$settings\[\'poller\'\] = \[$~', '~^\];$~']]),
];

try {
	foreach ($globals as $path) {
		require $path;
	}
} finally {
	array_map('unlink', $globals);
}

check($input_types[DATA_INPUT_TYPE_HTTP] === 'HTTP JSON Get', 'input type was ' . json_encode($input_types));
check(in_array(HTTP_HASH, $hash_system_data_inputs, true), 'HTTP method is not a system data input');
check($settings['poller']['http_poller_concurrency']['default'] === (string) CactiHttpPoller::DEFAULT_CONCURRENCY, 'concurrency default differs from the poller');

// upgrade adds the method and its four fields, each guarded by its hash
upgrade_http_data_input();

$executes = $GLOBALS['fixture_executes'];

check(count($executes) === 6, 'upgrade ran ' . count($executes) . ' statements');
check($executes[0][1] === [HTTP_HASH, DATA_INPUT_TYPE_HTTP, HTTP_HASH], 'upgrade method parameters were ' . json_encode($executes[0][1]));
check(array_column(array_column(array_slice($executes, 1, 4), 1), 5) === ['http_url', 'http_json_pointer', 'http_scale', 'http_timeout'], 'upgrade field type codes were wrong');

foreach (array_slice($executes, 1, 4) as [$sql, $params]) {
	check($params[1] === 13 && $params[0] === $params[8] && str_contains($sql, 'WHERE NOT EXISTS'), 'upgrade field insert is not guarded by its hash');
}

// the earlier Timeout regexp is replaced, and only that one
check(str_starts_with($executes[5][0], 'UPDATE data_input_fields') && $executes[5][1][0] === $executes[4][1][6] && $executes[5][1][1] === $executes[4][1][0], 'upgrade did not replace the earlier Timeout regexp');

// upgrade_to_1_3_0() runs the step
$GLOBALS['fixture_executes'] = [];
$upgrade                     = source_blocks($root . '/install/upgrades/1_3_0.php', [['~^\tupgrade_http_data_input\(\);$~', '~~']]);

try {
	require $upgrade;
} finally {
	unlink($upgrade);
}

check(count($GLOBALS['fixture_executes']) === 6, 'upgrade_to_1_3_0 did not add the HTTP method');

// Spine handoff only starts when this poller has HTTP items and can skip them in Spine.
$GLOBALS['handoff_poller'] = 2;
$GLOBALS['handoff_rows']   = [];
$GLOBALS['handoff_config'] = ['path_spine' => '', 'path_php_binary' => PHP_BINARY];
$GLOBALS['version_calls']  = 0;
check(!poller_start_http_handoff(2, ''), 'empty poller launched a worker');
$GLOBALS['handoff_rows'] = [http_row(18, "$base/stats", '/in'), http_row(19, REFUSED, '/out')];
check(!poller_start_http_handoff(2, ''), 'unknown Spine launched a worker');
$GLOBALS['handoff_config']['path_spine'] = __FILE__;
$GLOBALS['version_output']               = ['banner', 'Spine 1.2.30'];
check(!poller_start_http_handoff(2, ''), 'old Spine launched a worker');
check(poller_spine_version() === '1.2.30' && $GLOBALS['version_calls'] === 1, 'unchanged binary was probed again');
$GLOBALS['handoff_config']['path_spine'] = $root . '/poller.php';
$GLOBALS['version_output']               = ['SPINE ' . SPINE_HTTP_HANDOFF_MIN_VERSION];
$method                                  = 'spine';
$extra_parms                             = 'redirect';
$poller_id                               = 2;
$started_processes                       = 0;
$launch                                  = source_blocks($root . '/poller.php', [['~if \(\$method == .spine. && poller_start_http_handoff~', '~^\s*}$~']]);

try {
	require $launch;
} finally {
	unlink($launch);
}

check($started_processes === 1 && $GLOBALS['version_calls'] === 2, 'compatible Spine worker not counted');
[$program, $arguments, $redirection] = $GLOBALS['handoff_command'];
check($program === cacti_escapeshellcmd(PHP_BINARY) && $redirection === 'redirect', 'wrong worker executable or redirection');
check(str_contains($arguments, strtolower($root) . '/cmd.php') && str_ends_with($arguments, '--poller=2 --http-only --mode=online'), 'remote worker arguments were ' . $arguments);

// cmd.php --help documents the --http-only flag the poller passes to the worker
cacti_fixture_source_function($root . '/cmd.php', 'display_help', __NAMESPACE__);
ob_start();
display_help();
$help = ob_get_clean();
check(preg_match('/^    --http-only - Collect only the HTTP items of the poller\./m', $help) === 1, 'cmd.php help omits --http-only: ' . $help);

$GLOBALS['handoff_config']['boost_rrd_update_enable'] = 'on';
$start                                                = microtime(true);
check(http_only_poll(2, 300, 2, $start) === 2, 'HTTP-only worker did not store both outputs');
[$sql, $params] = $GLOBALS['handoff_query'];
check(str_contains($sql, 's.disabled') && str_contains($sql, 'MOD('), 'worker omitted scheduling or site filtering');
check($params === [2, POLLER_ACTION_HTTP, HOST_DOWN, 300, (int) (floor($start / 300) * 300), 300], 'wrong schedule parameters');
check($GLOBALS['handoff_writes'] === [[18, 'value', '5', 19, 'value', 'U']], 'worker wrote the wrong success or failure value');
check($GLOBALS['handoff_boost'] === ["(18, 'value', CURRENT_TIMESTAMP(), '5')", "(19, 'value', CURRENT_TIMESTAMP(), 'U')"], 'boost output differed from poller output');
check((bool) preg_grep('/WARNING: Invalid Response, Device.*DS\[19\]/', $GLOBALS['fixture_logs']), 'missing HTTP failure diagnostic');

// Run the HTTP-only command dispatch last; it terminates the CLI after recording completion.
$GLOBALS['handoff_rows'] = [];
$active_profiles         = 1;
$parms                   = ['--debug'];
$dispatch                = source_blocks($root . '/cmd.php', [
	['~^\$http_only\s+= false;$~', '~~'],
	['~^if \(cacti_sizeof\(\$parms\)\)~', '~^}$~'],
	['~^if \(\$http_only\)~', '~^}$~'],
]);

require $dispatch;
check($debug && !$http_only && empty($GLOBALS['handoff_done']), 'ordinary debug poll was diverted to HTTP-only mode');
$parms = ['--http-only', '--poller=2'];

register_shutdown_function(static function () use ($dispatch) : void {
	unlink($dispatch);
	check(!empty($GLOBALS['handoff_closed']), 'HTTP-only command did not complete');
	check($GLOBALS['handoff_query'][1] === [2, POLLER_ACTION_HTTP, HOST_DOWN], 'single-profile query had an extra schedule filter');
	print json_encode(['http_poller_action_scenarios' => 17], JSON_THROW_ON_ERROR) . "\n";
});

require $dispatch;

throw new RuntimeException('HTTP-only command returned to the main poller');
