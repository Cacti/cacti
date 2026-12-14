<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Builds the rrdtool create command for Data Sources held in a SQLite copy of
 * the tables rrdtool_function_create() reads, and prints each command, or
 * false when none can be built, as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('RRD_NL', ' ');
define('RRDTOOL_OUTPUT_BOOLEAN', 3);
define('RRDTOOL_OUTPUT_STDOUT', 1);

$include = sys_get_temp_dir() . '/cacti-rrd-create-probe-' . getmypid();
mkdir($include);
file_put_contents($include . '/global_arrays.php', '<?php');

$config = array('include_path' => $include, 'is_web' => false, 'rra_path' => '/tmp', 'cacti_server_os' => 'unix');

$data_source_types       = array(1 => 'GAUGE', 2 => 'COUNTER');
$consolidation_functions = array(1 => 'AVERAGE');
$GLOBALS['probe_log']    = array();

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec('CREATE TABLE data_template_data (local_data_id INTEGER, rrd_step INTEGER, data_source_profile_id INTEGER)');
$pdo->exec('CREATE TABLE data_source_profiles (id INTEGER, x_files_factor REAL)');
$pdo->exec('CREATE TABLE data_source_profiles_rra (data_source_profile_id INTEGER, steps INTEGER, rows INTEGER)');
$pdo->exec('CREATE TABLE data_source_profiles_cf (data_source_profile_id INTEGER, consolidation_function_id INTEGER)');
$pdo->exec('CREATE TABLE data_local (id INTEGER, data_template_id INTEGER, host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT)');
$pdo->exec('CREATE TABLE data_template_rrd (id INTEGER, local_data_id INTEGER, local_data_template_rrd_id INTEGER, data_source_name TEXT, rrd_heartbeat INTEGER, rrd_minimum TEXT, rrd_maximum TEXT, data_source_type_id INTEGER)');
$pdo->exec('CREATE TABLE graph_templates_item (task_item_id INTEGER)');

$pdo->exec('INSERT INTO data_source_profiles VALUES (1, 0.5)');
$pdo->exec('INSERT INTO data_source_profiles_rra VALUES (1, 1, 600)');
$pdo->exec('INSERT INTO data_source_profiles_cf VALUES (1, 1)');

/* 10 is graphed, 11 is templated without a Graph, 12 has no Data Template, 13 has no items */
$pdo->exec('INSERT INTO data_template_data VALUES (10, 300, 1), (11, 300, 1), (12, 300, 1), (13, 300, 1)');
$pdo->exec("INSERT INTO data_local VALUES (10, 5, 1, 0, ''), (11, 5, 1, 0, ''), (12, 0, 1, 0, ''), (13, 5, 1, 0, '')");
$pdo->exec("INSERT INTO data_template_rrd VALUES
	(100, 10, 1, 'load_1min', 600, '0', 'U', 1), (101, 10, 2, 'load_spare', 600, '0', 'U', 1),
	(110, 11, 1, 'load_1min', 600, '0', 'U', 1),
	(120, 12, 1, 'value', 600, '0', 'U', 1)");
$pdo->exec('INSERT INTO graph_templates_item VALUES (100)');

$GLOBALS['probe_pdo'] = $pdo;

function probe_query($sql, $params) {
	$statement = $GLOBALS['probe_pdo']->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return probe_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared($sql, $params = array()) {
	return probe_query($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$value = probe_query($sql, $params)->fetchColumn();

	return ($value === false ? '' : $value);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $facility = '', $level = 0) {
	$GLOBALS['probe_log'][] = $message;
}

function read_config_option($name) {
	return ($name == 'path_rrdtool' ? '/usr/bin/rrdtool' : '');
}

function get_data_source_path($local_data_id, $expand) {
	return "/tmp/ds_$local_data_id.rrd";
}

function get_data_source_item_name($id) {
	return db_fetch_cell_prepared('SELECT data_source_name FROM data_template_rrd WHERE id = ?', array($id));
}

function cacti_rrdtool_valid_path($path) {
	return true;
}

function cacti_rrdtool_valid_ds_name($name) {
	return $name != '';
}

function cacti_rrdtool_valid_bound($value) {
	return true;
}

function rrdtool_function_interface_speed($data_local) {
	return 0;
}

cacti_fixture_source_function($root . '/lib/rrd.php', 'rrdtool_function_create', '');

$result = array();

foreach (array(10, 11, 12, 13) as $local_data_id) {
	$result[$local_data_id] = rrdtool_function_create($local_data_id, true);
}

$result['log'] = $GLOBALS['probe_log'];

unlink($include . '/global_arrays.php');
rmdir($include);

print json_encode($result);
