<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\DataQueryTestSource;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * A Graph Template's 'Test Data Source' check must reject a script server
 * data query whose output is U, as it does for a script data source, so the
 * graph check skips indexes that would never have data.  The production
 * test_data_source() runs against queued database rows and a stubbed command.
 */

$root = dirname(__DIR__, 3);

foreach (['SQL_NO_CACHE' => '', 'DATA_INPUT_TYPE_SCRIPT' => 1, 'DATA_INPUT_TYPE_SNMP' => 2, 'DATA_INPUT_TYPE_SNMP_QUERY' => 3,
	'DATA_INPUT_TYPE_SCRIPT_QUERY' => 4, 'DATA_INPUT_TYPE_PHP_SCRIPT_SERVER' => 5, 'DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER' => 6,
	'POLLER_ACTION_SCRIPT' => 1, 'POLLER_ACTION_SCRIPT_PHP' => 2, 'POLLER_VERBOSITY_MEDIUM' => 3] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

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

function read_config_option(string $name) : string {
	return '/usr/bin/php';
}

function dsv_log(string $label, mixed $value, int $level = 0) : void {
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_escapeshellcmd(string $value) : string {
	return $value;
}

function data_query_field_list(int $data_template_data_id) : array {
	return [];
}

function get_data_query_array(int $snmp_query_id) : array {
	return [
		'script_path' => '|path_cacti|/scripts/ss_fixture.php',
		'arg_prepend' => '|host_id|',
		'arg_get'     => 'get',
		'fields'      => ['value' => ['query_name' => 'value', 'oid' => '.1.3.6.1']],
	];
}

function get_script_query_path(string $args, string $script_path, int $host_id) : string {
	$GLOBALS['fixture_commands'][] = $args;

	return '/cacti/scripts/ss_fixture.php ' . $args;
}

function get_full_test_script_path(int $data_template_id, int $host_id) : string {
	return '/cacti/scripts/fixture.sh';
}

// ext-snmp refuses some sessions, for example for a port out of range
function cacti_snmp_session(mixed ...$args) : bool {
	return false;
}

function shell_exec(string $command) : string|false|null {
	return $GLOBALS['fixture_output'];
}

foreach (['cacti_snmp_session_get', 'cacti_snmp_session_call'] as $function) {
	\cacti_fixture_source_function($root . '/lib/snmp.php', $function, __NAMESPACE__);
}

foreach (['array_rekey', 'is_hexadecimal', 'strip_alpha', 'prepare_validate_result', 'test_data_source'] as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

/**
 * Run test_data_source() for one script server data query index whose 'get'
 * prints $output.
 */
function run_test(mixed $output) : bool {
	$GLOBALS['fixture_output']   = $output;
	$GLOBALS['fixture_commands'] = [];
	$GLOBALS['fixture_rows']     = [
		['id' => 12, 'type_id' => DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER, 'data_template_data_id' => 7, 'data_template_id' => 9, 'active' => 'on', 'rrd_step' => 60, 'name' => 'Fixture'],
		['id' => 5, 'hostname' => 'host'],
	];
	$GLOBALS['fixture_assocs'] = [
		[['snmp_field_name' => 'value', 'data_template_rrd_id' => 3]],
		[],
		[],
		[],
	];

	$result = test_data_source(9, 5, 2, 'wlan1');

	check($GLOBALS['fixture_commands'] === ['|host_id| get value "wlan1"'], 'the index is fetched with the get command');

	return $result;
}

check(run_test('U') === false, 'a U value fails the data source test');
check(run_test(" U\n") === false, 'a U value with whitespace fails the data source test');
check(run_test(null) === false, 'a command without output fails the data source test');
check(run_test('not a number') === false, 'an unusable value fails the data source test');
check(run_test('-47') === true, 'a numeric value passes the data source test');

/**
 * Run test_data_source() for a data source without a data query, or with one
 * when $outputs is given.
 */
function run_type(int $type, mixed $output, array $outputs = []) : bool {
	$host = ['id' => 5, 'hostname' => 'host', 'snmp_oid' => '.1.3.6.1'];

	foreach (['snmp_community', 'snmp_version', 'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase',
		'snmp_priv_protocol', 'snmp_context', 'snmp_engine_id', 'snmp_port', 'snmp_timeout', 'ping_retries', 'max_oids'] as $column) {
		$host[$column] = '';
	}

	$GLOBALS['fixture_output'] = $output;
	$GLOBALS['fixture_rows']   = [
		['id' => 12, 'type_id' => $type, 'data_template_data_id' => 7, 'data_template_id' => 9, 'active' => 'on', 'rrd_step' => 60, 'name' => 'Fixture'],
		$host,
	];
	$GLOBALS['fixture_assocs'] = $outputs;

	return test_data_source(9, 5, 2, 'wlan1');
}

check(run_type(DATA_INPUT_TYPE_SCRIPT, "U\n") === false, 'a script that prints U on a line fails the data source test');
check(run_type(DATA_INPUT_TYPE_SCRIPT, "42\n") === true, 'a script that prints a number passes the data source test');
check(run_type(DATA_INPUT_TYPE_SCRIPT, "a:1 b:U\n") === false, 'a script with one unknown value keeps its result');
check(run_type(DATA_INPUT_TYPE_SNMP, null) === false, 'an SNMP session that cannot be opened fails the data source test');
check(run_type(DATA_INPUT_TYPE_SNMP_QUERY, null, [[['snmp_field_name' => 'value', 'data_template_rrd_id' => 3]]]) === false, 'an SNMP session that cannot be opened fails the data query test');

print json_encode(['passed' => 'data-query-test-source'], JSON_THROW_ON_ERROR) . "\n";
