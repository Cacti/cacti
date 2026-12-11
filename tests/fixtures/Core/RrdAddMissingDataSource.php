<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\RrdAddMissingDataSource;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * 'Add Missing Data Sources' adds the Data Sources an update template names but the RRDfile lacks,
 * when Cacti defines them, with 'rrdtool tune' and retries the update, on both the poller and the
 * Boost update paths.  The production functions run against a simulated RRDtool that tracks the
 * Data Sources in each RRDfile.
 */

$root = dirname(__DIR__, 3);
require_once $root . '/include/global_constants.php';

$GLOBALS['data_source_types'] = [1 => 'GAUGE', 2 => 'COUNTER', 3 => 'DERIVE', 4 => 'ABSOLUTE', 5 => 'COMPUTE', 6 => 'DCOUNTER', 7 => 'DDERIVE'];

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function cacti_escapeshellarg(string $value) : string {
	return "'" . $value . "'";
}

function unquote(string $value) : string {
	return trim($value, "'");
}

/**
 * Simulated RRDtool: 'info' lists a file's Data Sources, 'tune ... DS:' adds one unless the file is
 * read-only, and 'update' succeeds only when every template Data Source is in the file.
 */
function rrdtool_execute(string $command, bool $log_to_stdout, int $output_flag, mixed $rrdtool_pipe = null, string $logopt = 'WEBLOG') : mixed {
	$GLOBALS['fixture_commands'][] = $command;
	$parts                         = explode(' ', $command);
	$file                          = unquote($parts[1] ?? '');

	switch ($parts[0]) {
		case 'info':
			if (!isset($GLOBALS['fixture_files'][$file])) {
				return false;
			}

			$info = "filename = \"$file\"\n";

			foreach ($GLOBALS['fixture_files'][$file] as $ds) {
				$info .= "ds[$ds].index = 0\nds[$ds].type = \"GAUGE\"\n";
			}

			return $info;
		case 'tune':
			if (in_array($file, $GLOBALS['fixture_read_only'], true)) {
				return false;
			}

			$GLOBALS['fixture_files'][$file][] = explode(':', $parts[2])[1];

			return true;
		case 'update':
			$template = preg_match('/--template (\S+)/', $command, $matches) ? explode(':', $matches[1]) : $GLOBALS['fixture_files'][$file];

			return array_diff($template, $GLOBALS['fixture_files'][$file] ?? []) === [] ? '' : false;
	}

	return false;
}

function read_config_option(string $name) : mixed {
	return $GLOBALS['fixture_settings'][$name] ?? '';
}

function get_rrdtool_version() : string {
	return $GLOBALS['fixture_rrdtool_version'];
}

function cacti_version_compare(string $left, string $right, string $operator) : bool {
	return version_compare($left, $right, $operator);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
	$GLOBALS['fixture_log'][] = $message;
}

function rrdtool_command_log_context(string $command) : string {
	return $command;
}

function rrdtool_file_exists(string $path, mixed $rrdtool_pipe = null) : bool {
	return true;
}

function file_exists(string $path) : bool {
	return true;
}

function boost_debug(string $message) : void {
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	if (str_contains($sql, 'FROM data_local')) {
		return $GLOBALS['fixture_no_data_local'] ? [] : ['host_id' => 3, 'snmp_query_id' => 4, 'snmp_index' => '5'];
	}

	return $GLOBALS['fixture_ds_rows'][$params[1] ?? ''] ?? [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return false;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return str_contains($sql, 'host_snmp_cache') ? [['field_name' => 'ifHighSpeed', 'field_value' => '10']] : [];
}

function array_rekey(array $array, string $key, string $value) : array {
	return array_column($array, $value, $key);
}

function substitute_snmp_query_data(string $string, int $host_id, int $snmp_query_id, string $snmp_index) : string {
	return $string === '|query_ifMaxValue|' ? '5000' : $string;
}

foreach (['rrdtool_function_update', 'rrdtool_file_ds_names', 'rrdtool_missing_ds_spec', 'rrdtool_add_missing_ds', 'rrdtool_tune_ds_add_spec', 'rrdtool_function_interface_speed'] as $function) {
	\cacti_fixture_source_function($root . '/lib/rrd.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/lib/boost.php', 'boost_rrdtool_function_update', __NAMESPACE__);

$gauge = ['data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => 'U'];

$GLOBALS['fixture_ds_rows'] = [
	'extra'   => $gauge,
	'extra2'  => $gauge,
	'speed'   => ['data_source_type_id' => 2, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '|query_ifSpeed|'],
	'field'   => ['data_source_type_id' => 3, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '|query_ifMaxValue|'],
	'gauge'   => ['data_source_type_id' => 1, 'rrd_heartbeat' => 300, 'rrd_minimum' => '10', 'rrd_maximum' => '5'],
	'counter' => ['data_source_type_id' => 2, 'rrd_heartbeat' => 300, 'rrd_minimum' => '10', 'rrd_maximum' => '5'],
	'badtype' => ['data_source_type_id' => 99, 'rrd_heartbeat' => 300, 'rrd_minimum' => '0', 'rrd_maximum' => 'U'],
];
$GLOBALS['fixture_no_data_local']   = false;
$GLOBALS['fixture_read_only']       = [];
$GLOBALS['fixture_rrdtool_version'] = '1.7.2';

function reset_fixture(string $setting, array $files) : void {
	$GLOBALS['fixture_settings'] = ['rrd_add_missing_ds' => $setting];
	$GLOBALS['fixture_files']    = $files;
	$GLOBALS['fixture_commands'] = [];
	$GLOBALS['fixture_log']      = [];
}

function tunes() : array {
	return array_values(preg_grep('/^tune /', $GLOBALS['fixture_commands']));
}

function poller_update(string $file, array $fields) : int {
	return rrdtool_function_update([$file => ['local_data_id' => 7, 'times' => [1700000010 => $fields]]], null);
}

// Setting off: the update fails and nothing is tuned.
reset_fixture('', ['/rra/off.rrd' => ['traffic_in']]);
check(poller_update('/rra/off.rrd', ['traffic_in' => 1, 'extra' => 1]) === 0, 'the poller update fails while the setting is off');
check(tunes() === [], 'nothing is tuned while the setting is off');

// Setting on, poller path: both missing Data Sources are added before the single retry.
reset_fixture('on', ['/rra/poller.rrd' => ['traffic_in']]);
check(poller_update('/rra/poller.rrd', ['traffic_in' => 1, 'extra' => 1, 'extra2' => 1]) === 1, 'the poller update succeeds after the repair');
check(tunes() === ["tune '/rra/poller.rrd' DS:extra:GAUGE:600:0:U", "tune '/rra/poller.rrd' DS:extra2:GAUGE:600:0:U"], 'both missing Data Sources are tuned in');
check(count(preg_grep('/was automatically added/', $GLOBALS['fixture_log'])) === 2, 'each added Data Source is logged');

// Setting on, Boost path with a template, then without one.
reset_fixture('on', ['/rra/boost.rrd' => ['traffic_in']]);
$values = '1700000010:1:1';
check(boost_rrdtool_function_update(7, '/rra/boost.rrd', 'traffic_in:extra', $values) === 'OK', 'the Boost update succeeds after the repair');
check(tunes() === ["tune '/rra/boost.rrd' DS:extra:GAUGE:600:0:U"], 'Boost tunes in the missing Data Source');
$values = '1700000020:2:2';
check(boost_rrdtool_function_update(7, '/rra/boost.rrd', '', $values) === 'OK', 'a Boost update without a template still runs');

// A Data Source Cacti does not define is reported and not added.
reset_fixture('on', ['/rra/undefined.rrd' => ['traffic_in']]);
$values = '1700000010:1:1';
check(boost_rrdtool_function_update(7, '/rra/undefined.rrd', 'traffic_in:unknown', $values) !== 'OK', 'an undefined Data Source still fails the update');
check(tunes() === [], 'an undefined Data Source is not tuned in');
check(preg_grep('/Cacti does not define that Data Source/', $GLOBALS['fixture_log']) !== [], 'an undefined Data Source is logged');

// No retry for an unreadable RRDfile, an empty template, nothing missing, or a failed tune.
reset_fixture('on', ['/rra/complete.rrd' => ['traffic_in'], '/rra/readonly.rrd' => ['traffic_in']]);
$GLOBALS['fixture_read_only'] = ['/rra/readonly.rrd'];
check(rrdtool_add_missing_ds(7, '/rra/absent.rrd', 'traffic_in:extra') === false, 'an unreadable RRDfile is not repaired');
check(rrdtool_add_missing_ds(7, '/rra/complete.rrd', '') === false, 'an update without a template is not repaired');
check(rrdtool_add_missing_ds(7, '/rra/complete.rrd', 'traffic_in') === false, 'an RRDfile with every Data Source is not repaired');
check(rrdtool_add_missing_ds(7, '/rra/readonly.rrd', 'traffic_in:extra') === false, 'a failed tune does not trigger a retry');
check(preg_grep("/ERROR: Unable to add missing Data Source 'extra'/", $GLOBALS['fixture_log']) !== [], 'a failed tune is logged');

// RRDtool before 1.5 cannot add a Data Source.
reset_fixture('on', ['/rra/old.rrd' => ['traffic_in']]);
$GLOBALS['fixture_rrdtool_version'] = '1.4.9';
check(rrdtool_add_missing_ds(7, '/rra/old.rrd', 'traffic_in:extra') === false, 'RRDtool before 1.5 is not used to add a Data Source');
check(preg_grep('/requires RRDtool 1.5 or later/', $GLOBALS['fixture_log']) !== [], 'the RRDtool version limit is logged');
$GLOBALS['fixture_rrdtool_version'] = '1.7.2';

// The Data Source definition resolves its maximum as RRDfile creation does.
check(rrdtool_missing_ds_spec(7, 'speed') === 'DS:speed:COUNTER:600:0:10000000', 'an interface speed maximum is resolved');
check(rrdtool_missing_ds_spec(7, 'field') === 'DS:field:DERIVE:600:0:5000', 'a data query field maximum is resolved');
check(rrdtool_missing_ds_spec(7, 'gauge') === 'DS:gauge:GAUGE:300:10:U', 'a GAUGE maximum below its minimum becomes U');
check(rrdtool_missing_ds_spec(7, 'counter') === 'DS:counter:COUNTER:300:10:11', 'a COUNTER maximum below its minimum becomes minimum plus one');
check(rrdtool_missing_ds_spec(7, 'badtype') === false, 'an unknown Data Source type is not used');
check(rrdtool_missing_ds_spec(7, 'nothing') === false, 'a Data Source Cacti does not define has no definition');

$GLOBALS['fixture_no_data_local'] = true;
check(rrdtool_missing_ds_spec(8, 'field') === 'DS:field:DERIVE:600:0:5000', 'a data query field maximum is resolved without a data_local row');

print json_encode(['passed' => 'rrd-add-missing-data-source'], JSON_THROW_ON_ERROR) . "\n";
