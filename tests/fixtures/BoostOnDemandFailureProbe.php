<?php
// Copyright (C) 2026 The Cacti Group. Licensed under GPL-2.0-or-later.
$root     = getenv('CACTI_BOOST_SOURCE_ROOT') ?: dirname(__DIR__, 2);
$scenario = $argv[1] ?? 'first';
$writes   = $deletes = $lookups = 0;
$samples  = [];
$logs     = [];
require dirname(__DIR__) . '/Helpers/FixtureCoverage.php';
require __DIR__ . '/ProbeLoader.php';

function db_fetch_assoc_prepared($sql, $params = []) {
	$scenario = $GLOBALS['scenario'];

	if (str_contains($sql, 'dif.data_name')) {
		$GLOBALS['lookups']++;

		if ($scenario === 'named-pair') {
			return [['data_name' => 'x', 'data_source_name' => 'in']];
		}

		return $scenario === 'mapping-failure' ? false : [
			['data_name' => 'x', 'data_source_name' => 'in'],
			['data_name' => in_array($scenario, ['orphan', 'fanout'], true) ? 'x' : 'y', 'data_source_name' => 'out'],
		];
	}

	if (str_contains($sql, 'gti.task_item_id IS NULL')) {
		if ($scenario === 'unused-all') {
			return [['data_source_name' => 'in'], ['data_source_name' => 'out']];
		}

		return $scenario === 'unused-failure' ? false : ($scenario === 'orphan' ? [['data_source_name' => 'out']] : []);
	}

	if (in_array($scenario, ['multi', 'manual', 'orphan', 'fanout', 'mapping-failure', 'unused-failure', 'unused-all'], true)) {
		$rows = [];

		foreach (['x:0 y:4', 'y:FF x:2', 'y:broken', 'invalid'] as $i => $sample) {
			$rows[] = ['local_data_id' => 1, 'data_template_id' => $scenario === 'manual' ? 0 : 1, 'timestamp' => 1700000000 + $i * 60, 'rrd_name' => '', 'output' => $sample];
		}

		return $rows;
	}

	if (!str_contains($sql, 'AS po')) {
		return [];
	}
	$rows = [];

	for ($i = 0; $i < 4; $i++) {
		$outputs = ['scalar' => ['0', 'broken', '', 'FF'], 'named-pair' => ['x:42', 'x:0', 'x:FF', 'x:broken']][$scenario] ?? array_fill(0, 4, '42');
		$rows[]  = ['local_data_id'=>1, 'data_template_id'=>1, 'timestamp'=>1700000000 + $i * 60, 'rrd_name'=>'in', 'output'=>$outputs[$i]];
	}

	return $rows;
}
function db_fetch_cell_prepared(...$args) {
	// a Stream data source has no poller item to fall back to
	return $GLOBALS['scenario'] === 'no-path' ? '' : 0;
}
function db_affected_rows() {
	return 0;
}
function db_fetch_cell(...$args) {
	return 0;
}
function db_execute($sql, ...$args) {
	if ($GLOBALS['scenario'] === 'ack-create' && str_starts_with($sql, 'CREATE TEMPORARY TABLE `poller_output_boost_acked_')) {
		return false;
	}

	return !($GLOBALS['scenario'] === 'temp-create' && str_starts_with($sql, 'CREATE TEMPORARY TABLE'));
}
function db_execute_prepared(...$args) {
	if ($GLOBALS['scenario'] === 'archive-copy' && str_starts_with($args[0], 'INSERT IGNORE INTO')) {
		return false;
	}

	if ($GLOBALS['scenario'] === 'ack-insert' && str_contains($args[0], 'poller_output_boost_acked_') && str_starts_with($args[0], 'INSERT IGNORE INTO')) {
		return false;
	}

	if ($GLOBALS['scenario'] === 'ack-delete' && str_starts_with($args[0], 'DELETE')) {
		return false;
	}

	if (str_starts_with($args[0], 'DELETE')) {
		$GLOBALS['deletes']++;
	}

	return true;
}
function boost_get_arch_table_names(...$args) {
	return in_array($GLOBALS['scenario'], ['archive-copy', 'temp-create', 'archive-ok'], true) ? ['poller_output_boost_arch_1'] : [];
}
function boost_get_unused_data_source_names(...$args) {
	return [];
}
function boost_get_rrd_filename_and_template(...$args) {
	// a failed Stream metadata lookup yields no metadata
	return $GLOBALS['scenario'] === 'no-path' ? [] : ['rrd_path'=>'source.rrd', 'rrd_template'=>'in'];
}
function boost_rrdtool_function_update(...$args) {
	$GLOBALS['samples'][] = [$args[2], trim($args[3])];
	$call                 = ++$GLOBALS['writes'];

	// An error that merely contains OK (here in the RRD file name) must still
	// count as a rejection, so the acknowledgement test is an exact match.
	if ($GLOBALS['scenario'] === 'ok-substring') {
		return $call === 1 ? "ERROR: opening '/var/rra/BOOK_7.rrd': Permission denied" : 'OK';
	}

	// The final flush after the last timestamp is the fourth write.
	return $call === (['first' => 1, 'middle' => 2, 'tail' => 4][$GLOBALS['scenario']] ?? 0) ? 'ERROR: rejected' : 'OK';
}
function read_config_option($key) {
	return $key === 'boost_rrd_update_string_length' ? '1' : '100';
}
function boost_error_handler(...$args) {
	return false;
}
function cacti_system_zone_set() {
}
function cacti_log(...$args) {
	$GLOBALS['logs'][] = $args[0];
}
function boost_timer(...$args) {
}
function rrd_init(...$args) {
	return [];
}
function rrd_close(...$args) {
}
function get_rrdtool_version(...$args) {
	return '1.8';
}
function cacti_version_compare($a,$b,$op) {
	return version_compare($a,$b,$op);
}

foreach (['BOOST_TIMER_START'=>0, 'BOOST_TIMER_END'=>1, 'POLLER_VERBOSITY_MEDIUM'=>3, 'POLLER_VERBOSITY_HIGH'=>4] as $name=>$value) {
	define($name,$value);
}
define('CACTI_PATH_LIBRARY',__DIR__ . '/../performance/fixtures');

probe_load($root . '/lib/poller.php', 'poller_normalize_rrd_value');
probe_load($root . '/lib/poller.php', 'poller_rrd_field_rows');

foreach (['cacti_sizeof', 'cacti_count', 'array_rekey', 'is_hexadecimal'] as $name) {
	probe_load($root . '/lib/functions.php',$name);
}
probe_load($root . '/lib/boost.php','boost_process_poller_output');
probe_load($root . '/lib/boost.php','boost_delete_output_keys');
$config     = ['library_path'=>CACTI_PATH_LIBRARY];
$get_memory = false;
// Acknowledging nothing succeeds without touching the database; the drain
// itself never calls it with an empty result.
$result = $scenario === 'ack-empty' ? (boost_delete_output_keys(1, []) ? 1 : -2) : boost_process_poller_output(1);
print json_encode(['result'=>$result, 'writes'=>$writes, 'deletes'=>$deletes, 'samples'=>$samples, 'lookups'=>$lookups, 'logs'=>$logs],JSON_THROW_ON_ERROR);
