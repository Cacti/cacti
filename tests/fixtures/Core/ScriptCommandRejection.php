<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\ScriptCommandRejection;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * A script data source whose input string substitute_script_path()
 * rejects must be logged and skipped.  The poller cache must not store an empty
 * command, a committed rebuild must remove the source's previous command, and
 * the data source test must stop before running anything.  The production
 * functions run against queued database rows.
 */

$root = dirname(__DIR__, 3);

foreach (['SQL_NO_CACHE' => '', 'DATA_INPUT_TYPE_SCRIPT' => 1, 'DATA_INPUT_TYPE_SNMP' => 2, 'DATA_INPUT_TYPE_SNMP_QUERY' => 3,
	'DATA_INPUT_TYPE_SCRIPT_QUERY' => 4, 'DATA_INPUT_TYPE_PHP_SCRIPT_SERVER' => 5, 'DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER' => 6,
	'POLLER_ACTION_SCRIPT' => 1, 'POLLER_ACTION_SCRIPT_PHP' => 2] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

// update_poller_cache() includes these libraries; the fixture provides what it uses
$library = sys_get_temp_dir() . '/cacti-script-rejection-' . bin2hex(random_bytes(4));
mkdir($library);
file_put_contents($library . '/data_query.php', '<?php');
file_put_contents($library . '/api_poller.php', '<?php');
register_shutdown_function(static function () use ($library) : void {
	array_map('unlink', glob($library . '/*.php'));
	rmdir($library);
});
$config = ['library_path' => $library, 'base_path' => '/cacti', 'cacti_server_os' => 'unix'];

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return array_shift($GLOBALS['fixture_rows']) ?? [];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return array_shift($GLOBALS['fixture_assocs']) ?? [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return 1;
}

function read_config_option(string $name) : string {
	return '/usr/bin/' . $name;
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
	$GLOBALS['fixture_logs'][] = $message;
}

function dsv_log(string $label, mixed $value) : void {
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_escapeshellarg(mixed $value) : string {
	return escapeshellarg((string) $value);
}

function cacti_escapeshellarg_cmd(mixed $value, bool $quote = true, bool $strip_percent = false) : string {
	return escapeshellarg((string) $value);
}

function data_input_whitelist_check(int $data_input_id) : bool {
	return true;
}

function api_poller_cache_item_add(mixed ...$args) : string {
	return 'item:' . $args[7];
}

function poller_update_poller_cache_from_buffer(array $local_data_ids, array &$poller_items, int $poller_id = 1) : void {
	$GLOBALS['fixture_flushes'][] = [$local_data_ids, $poller_items, $poller_id];
}

foreach (['substitute_script_path', 'data_input_template_is_supported', 'log_unsupported_data_input', 'get_full_script_path', 'get_full_test_script_path', 'test_data_source'] as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}
\cacti_fixture_source_function($root . '/lib/utility.php', 'update_poller_cache', __NAMESPACE__);

$rejected = 'cmd ${FOO:-x} <field>';
$accepted = 'perl <path_cacti>/scripts/x.pl <field>';
$fields   = [['data_name' => 'field', 'type_code' => '', 'value' => 'v']];

function reset_fixture(array $rows, array $assocs) : void {
	$GLOBALS['fixture_rows']    = $rows;
	$GLOBALS['fixture_assocs']  = $assocs;
	$GLOBALS['fixture_logs']    = [];
	$GLOBALS['fixture_flushes'] = [];
}

function poller_rows(string $input_string, int $data_input_id = 3) : array {
	return [
		['id' => 3, 'type_id' => 1, 'data_template_data_id' => 7, 'data_template_id' => 9, 'active' => 'on', 'rrd_step' => 300],
		['id' => 7, 'data_input_id' => $data_input_id, 'data_input_name' => "Fixture\nmethod", 'type_id' => 1, 'input_string' => $input_string],
	];
}

$source = ['id' => 42, 'host_id' => 5, 'poller_id' => 1, 'data_template_id' => 9];

// a rejected command is skipped, logged once, and a commit removes the old command
foreach ([false, true] as $commit) {
	reset_fixture(poller_rows($rejected, $commit ? 4 : 3), [$fields, []]);
	$items = update_poller_cache($source, $commit);
	check($items === ($commit ? null : []), 'rejected command stores no poller item');
	check(count($GLOBALS['fixture_logs']) === 1 && str_starts_with($GLOBALS['fixture_logs'][0], 'WARNING: Data Input Method[' . ($commit ? 4 : 3) . "] 'Fixture method' cannot run, first seen for Data Source[42]."), 'rejected poller command logged');
	check($GLOBALS['fixture_flushes'] === ($commit ? [[[42], [], 1]] : []), 'rejected command flushes only on commit');
}

// a rebuild that meets the same method again, for any number of sources, adds no line
$before = memory_get_usage();

for ($i = 0; $i < 2000; $i++) {
	reset_fixture(poller_rows($rejected), [$fields, []]);
	update_poller_cache(['id' => 100 + $i] + $source, false);
	check($GLOBALS['fixture_logs'] === [], 'rejected method logged once');
}
check(memory_get_usage() - $before < 65536, 'log bookkeeping does not grow with the number of sources');

// an accepted command is stored and committed as before
foreach ([false, true] as $commit) {
	reset_fixture(poller_rows($accepted), [$fields, []]);
	$items = update_poller_cache($source, $commit);
	check($items === ($commit ? null : ["item:perl /cacti/scripts/x.pl 'v'"]), 'accepted command returns its poller item');
	check($GLOBALS['fixture_logs'] === [], 'accepted command is not logged');
	check($GLOBALS['fixture_flushes'] === ($commit ? [[[42], ["item:perl /cacti/scripts/x.pl 'v'"], 1]] : []), 'accepted command committed');
}

// the data source test stops before running a rejected command
reset_fixture([
	['id' => 3, 'type_id' => 1, 'data_template_data_id' => 7, 'data_template_id' => 9, 'active' => 'on', 'rrd_step' => 300, 'name' => 'Fixture'],
	['id' => 5, 'hostname' => 'host'],
	['id' => 7, 'data_input_id' => 6, 'data_input_name' => 'Fixture', 'type_id' => 1, 'input_string' => $rejected],
	['id' => 5, 'hostname' => 'host'],
], [$fields]);
check(test_data_source(9, 5) === false, 'data source test refuses a rejected command');
check(count($GLOBALS['fixture_logs']) === 1 && str_starts_with($GLOBALS['fixture_logs'][0], "WARNING: Data Input Method[6] 'Fixture' cannot run, first seen for Data Template[9] and Device[5]."), 'rejected test command logged');

print json_encode(['passed' => 'script-command-rejection'], JSON_THROW_ON_ERROR) . "\n";
