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

/*
 * Runs the unchanged test_data_source() for a data source of the input type named in
 * the JSON argument, once for each list of script outputs, and prints each result with
 * the commands it ran. With "missing" the script file does not exist, "path" sets the command
 * line and "trace" adds the Data Source trace lines. "input" sets the input string of the Data
 * Input Method, "host" the device row, "uptime" and "engine" what the device answers for its
 * sysUpTimeInstance and snmpEngineTime; the SNMP requests made are then printed too.
 *
 *   php TestDataSourceDeltaProbe.php '{"type":"DATA_INPUT_TYPE_SCRIPT","runs":[["U","reads:0"]]}'
 */

namespace CactiTestDataSourceDelta;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (array('SQL_NO_CACHE' => '', 'DATA_INPUT_TYPE_SCRIPT' => 1, 'DATA_INPUT_TYPE_SNMP' => 2, 'DATA_INPUT_TYPE_SNMP_QUERY' => 3,
	'DATA_INPUT_TYPE_SCRIPT_QUERY' => 4, 'DATA_INPUT_TYPE_PHP_SCRIPT_SERVER' => 5, 'DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER' => 6,
	'POLLER_ACTION_SCRIPT' => 1, 'POLLER_ACTION_SCRIPT_PHP' => 2) as $name => $value) {
	define($name, $value);
}

foreach (array('test_data_source', 'data_input_is_device_uptime', 'test_data_source_device_uptime') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/snmp.php', 'cacti_snmp_select_uptime', __NAMESPACE__);

function db_fetch_row_prepared($sql, $params = array()) {
	return str_contains($sql, 'FROM host') ? $GLOBALS['tds_host'] : array('id' => 7, 'type_id' => $GLOBALS['tds_type'],
		'data_template_data_id' => 3, 'data_template_id' => 2, 'active' => 'on', 'rrd_step' => 300, 'name' => 'fixture');
}
function db_fetch_assoc_prepared($sql, $params = array()) { return array(array('id' => 1), array('id' => 2)); }
function db_fetch_cell_prepared($sql, $params = array()) { return str_contains($sql, 'input_string') ? $GLOBALS['tds_input'] : 0; }
function cacti_snmp_session($hostname, $community, $version, ...$args) {
	$GLOBALS['tds_snmp'][] = 'session ' . $hostname . ' v' . $version;

	return array_key_exists('uptime', $GLOBALS['scenario']) ? 'session' : false;
}
function cacti_snmp_session_get($session, $oid) {
	$GLOBALS['tds_snmp'][] = 'get ' . $oid;

	return $oid == '.1.3.6.1.6.3.10.2.1.3.0' ? ($GLOBALS['scenario']['engine'] ?? 'U') : $GLOBALS['scenario']['uptime'];
}
function get_full_test_script_path($data_template_id, $host_id) { return $GLOBALS['tds_path']; }
function read_config_option($name) { return '/usr/bin/php'; }
function cacti_escapeshellcmd($value) { return $value; }
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function dsv_log($label, $value, $level = 0) { $GLOBALS['tds_trace'][] = $label . ' = ' . json_encode($value); }
function file_exists($path) { return empty($GLOBALS['tds_missing']); }
function prepare_validate_result(&$result) { return (bool) preg_match('/^(\w+:-?[\d.]+\s*)+$/', $result); }
function shell_exec($command) {
	$GLOBALS['tds_commands'][] = $command;

	return array_shift($GLOBALS['tds_outputs']);
}

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$results  = array();

$GLOBALS['tds_type']    = constant($scenario['type']);
$GLOBALS['tds_missing'] = !empty($scenario['missing']);
$GLOBALS['tds_path']    = $scenario['path'] ?? '/cacti/scripts/ss_delta.php ss_delta 1';
$GLOBALS['tds_input']   = $scenario['input'] ?? '<path_cacti>/scripts/ss_delta.php ss_delta <host_id>';
$GLOBALS['tds_host']    = ($scenario['host'] ?? array()) + array('id' => 1);

foreach ($scenario['runs'] as $outputs) {
	$GLOBALS['tds_commands'] = array();
	$GLOBALS['tds_outputs']  = $outputs;
	$GLOBALS['tds_trace']    = array();
	$GLOBALS['tds_snmp']     = array();

	$results[] = array('result' => test_data_source(2, 1), 'commands' => $GLOBALS['tds_commands']);

	if (!empty($scenario['trace'])) {
		$results[count($results) - 1]['trace'] = $GLOBALS['tds_trace'];
	}

	if (isset($scenario['input'])) {
		$results[count($results) - 1]['snmp'] = $GLOBALS['tds_snmp'];
	}
}

print json_encode($results);
