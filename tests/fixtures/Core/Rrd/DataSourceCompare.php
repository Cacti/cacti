<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Read a real RRDfile with rrdtool_function_info() and compare it with the Data Source Cacti stores,
 * through the unchanged lib/rrd.php. The database answers are the rows below.
 * Usage: DataSourceCompare.php <file type> <cacti type>|missing-file|no-info|proxy-error */
require __DIR__ . '/Runtime.php';
require_once $root . '/include/global_arrays.php';

$config['rra_path'] = $directory;

// the Data Source as Cacti stores it: a GAUGE 'a' and 'traffic_in' of the type the scenario names
$GLOBALS['cacti_type'] = array_search($argv[2] ?? 'GAUGE', $data_source_types, true);

function db_fetch_row_prepared($sql, $params = array()) {
	if (str_contains($sql, 'data_source_path')) {
		return array('name' => 'x', 'data_source_path' => '<path_rra>/x.rrd');
	} elseif (str_contains($sql, 'rrd_step')) {
		return array('local_data_template_data_id' => 1, 'rrd_step' => 300, 'data_source_profile_id' => 1);
	}

	return array('host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '');
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return str_contains($sql, 'heartbeat') ? 600 : 1;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	if (str_contains($sql, 'data_template_rrd')) {
		return array(
			array('id' => 1, 'data_source_name' => 'a', 'data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_maximum' => 'U', 'rrd_minimum' => 0),
			array('id' => 2, 'data_source_name' => 'traffic_in', 'data_source_type_id' => $GLOBALS['cacti_type'], 'rrd_heartbeat' => 600, 'rrd_maximum' => 'U', 'rrd_minimum' => 0),
		);
	}

	return array(array('cf' => 1, 'xff' => 0.5, 'heartbeat' => 600, 'steps' => 1, 'rows' => 600));
}

function db_execute_prepared($sql, $params = array()) {
	return true;
}

$scenario = $argv[1] ?? '';

if ($scenario === 'proxy-error') {
	// the proxy end of a connected socket pair has already sent its whole reply, unencrypted
	$GLOBALS['encryption'] = false;
	socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
	socket_write($pair[1], "ERROR: opening 'x.rrd': No such file or directory\r\n_EOT_\r\n");

	echo json_encode(array('output' => __rrd_proxy_execute('info x.rrd', false, RRDTOOL_OUTPUT_STDOUT, array($pair[0], 'key'))), JSON_THROW_ON_ERROR), "\n";

	exit;
} elseif ($scenario === 'no-info') {
	// RRDtool returned nothing for the RRDfile, so there is nothing to compare
	$info = array();
} else {
	if ($scenario !== 'missing-file') {
		$file_ds = $scenario === 'COMPUTE' ? 'COMPUTE:a,2,*' : $scenario . ':600:0:U';
		cacti_rrd_runtime_create('x.rrd', '--step 300 DS:a:GAUGE:600:0:U DS:traffic_in:' . $file_ds . ' RRA:AVERAGE:0.5:1:600');
	}

	$info = rrdtool_function_info(1);
}

$warnings = array();

set_error_handler(static function ($level, $message) use (&$warnings) {
	$warnings[] = $message;

	return true;
});

$before = $info;
$diff   = is_array($info) ? rrdtool_cacti_compare(1, $info) : null;

restore_error_handler();

echo json_encode(array(
	'info'     => $info === false ? false : cacti_sizeof($info),
	'before'   => $before['ds']['traffic_in'] ?? null,
	'after'    => $info['ds']['traffic_in'] ?? null,
	'diff'     => $diff,
	'warnings' => $warnings,
), JSON_THROW_ON_ERROR), "\n";
