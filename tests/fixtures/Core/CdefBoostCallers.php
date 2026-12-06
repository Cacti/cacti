<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged aggregate_cdef_totalling() and boost_process_local_data_ids() with fake
 * database rows and prints what they did as JSON. */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/include/global_constants.php';
require $root . '/tests/Helpers/SourceSlice.php';

/* both functions include a library first; give them an empty one */
$library = sys_get_temp_dir() . '/cacti-cdef-boost-' . bin2hex(random_bytes(6));
mkdir($library . '/lib', 0700, true);
file_put_contents($library . '/lib/cdef.php', '<?php');
file_put_contents($library . '/lib/rrd.php', '<?php');
$config = ['base_path' => $library, 'library_path' => $library . '/lib'];

$GLOBALS['events'] = [];

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function array_rekey($array, $key, $key_value) {
	return [];
}

function db_fetch_assoc($sql) {
	return $GLOBALS['assoc'];
}

function db_fetch_assoc_prepared($sql, $params = []) {
	return strpos($sql, 'graph_templates_item') !== false && strpos($sql, 'sequence') !== false ? $GLOBALS['graph_items'] : [];
}

function db_execute_prepared($sql, $params = []) {
	if (strpos($sql, 'RELEASE_LOCK') !== false) {
		$GLOBALS['events'][] = 'release:' . $params[0];
	} elseif (strpos($sql, 'UPDATE graph_templates_item') !== false) {
		$GLOBALS['updated'][] = $params;
	}

	return true;
}

/* an empty CDEF has no items, and get_cdef() returns null for it */
function get_cdef($cdef_id) {
	return null;
}

function get_hash_cdef($id, $type = 'cdef') {
	return $type . '-' . $id;
}

function sql_save($save, $table) {
	return 99;
}

function read_config_option($name) {
	return 100000;
}

function get_installed_rrdtool_version() {
	return '1.4.9';
}

function get_rrdtool_version($force = false) {
	return '1.4.9';
}

function cacti_version_compare($a, $b, $operator) {
	return version_compare($a, $b, $operator);
}

function boost_error_handler($errno, $errmsg, $filename, $linenum) {
	return true;
}

function boost_get_arch_table_names($table) {
	return ['poller_output_boost'];
}

function boost_timer($area, $type) {
}

function boost_acquire_single_ds_lock($local_data_id) {
	$GLOBALS['events'][] = 'acquire:' . $local_data_id;

	return !in_array($local_data_id, $GLOBALS['busy'], true);
}

function boost_get_rrd_filename_and_template($local_data_id) {
	return ['rrd_template' => 'traffic_in:traffic_out', 'rrd_path' => '/tmp/' . $local_data_id . '.rrd'];
}

function boost_rrdtool_get_last_update_time($rrd_path, $rrdtool_pipe) {
	return 0;
}

function boost_process_output($local_data_id, $outarray, $rrd_path, $rrd_tmplp, $rrdtool_pipe) {
}

cacti_fixture_source_function($root . '/lib/aggregate.php', 'aggregate_cdef_totalling', '');
cacti_fixture_source_function($root . '/poller_boost.php', 'boost_process_local_data_ids', '');

$results = [];

/* a totalling graph item that uses the empty CDEF, which also matches the totalled text */
$GLOBALS['assoc']       = [['id' => 5, 'name' => 'Empty']];
$GLOBALS['graph_items'] = [['id' => 70, 'cdef_id' => 5]];
$deprecations           = [];

set_error_handler(function ($severity, $message) use (&$deprecations) {
	if ($severity === E_DEPRECATED) {
		$deprecations[] = $message;
	}

	return true;
});

aggregate_cdef_totalling(1, 1, AGGREGATE_TOTAL_TYPE_SIMILAR);
restore_error_handler();

$results['aggregate'] = ['deprecations' => $deprecations, 'updated' => $GLOBALS['updated'] ?? []];

/** Process boost rows for the given local data ids and return the lock calls in order. */
function boost_locks($ids, $busy = []) {
	$GLOBALS['events']       = [];
	$GLOBALS['busy']         = $busy;
	$GLOBALS['current_lock'] = false;
	$GLOBALS['assoc']        = [];

	foreach ($ids as $id) {
		$GLOBALS['assoc'][] = ['local_data_id' => $id, 'data_template_id' => 0, 'timestamp' => '1700000000', 'rrd_name' => 'traffic_in', 'output' => '1'];
	}

	boost_process_local_data_ids(max($ids), 0, null);

	return $GLOBALS['events'];
}

$results['boost'] = boost_locks([10, 10, 20]);
$results['boost_busy'] = boost_locks([10, 20, 30], [20]);

unlink($library . '/lib/cdef.php');
unlink($library . '/lib/rrd.php');
rmdir($library . '/lib');
rmdir($library);

print json_encode($results) . PHP_EOL;
