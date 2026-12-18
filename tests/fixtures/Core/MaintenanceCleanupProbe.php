<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the unchanged cleanup_ds_and_graphs() of poller_maintenance.php, the
 * cleanup of poller_maintenance.php --force, against an SQLite copy of the Data
 * Source tables and an RRA directory below the tests directory, and prints the
 * Data Sources it found without an RRDfile and the graphs and Data Sources it removed.
 *
 * Data Source 1 is collected by the poller and has no RRDfile yet, 2 is no longer
 * collected and its RRDfile is gone, 3 is no longer collected and keeps its RRDfile.
 *
 * With main <force> <debug> it runs the main poller block of poller_maintenance.php
 * instead, and with purge the unchanged rrdfile_purge() --force on one queued file,
 * and prints the calls made.
 *
 *   php MaintenanceCleanupProbe.php [main 1 1 | purge]
 */

namespace CactiMaintenanceCleanupProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

$rra = $root . '/tests/.maintenance-cleanup-' . getmypid() . '-' . bin2hex(random_bytes(4));

mkdir($rra, 0700);
file_put_contents($rra . '/kept_3.rrd', 'x');

$config = array('base_path' => $root, 'rra_path' => $rra);
$calls   = array();
$missing = null;

register_shutdown_function(static function () use ($rra) : void {
	array_map('unlink', glob($rra . '/*'));
	rmdir($rra);

	print json_encode(array('missing' => $GLOBALS['missing'], 'calls' => $GLOBALS['calls']));
});

$pdo = new \PDO('sqlite::memory:');
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE data_template_data (local_data_id INTEGER, name TEXT, name_cache TEXT, data_source_path TEXT)');
$pdo->exec('CREATE TABLE poller_item (local_data_id INTEGER, rrd_name TEXT)');
$pdo->exec('CREATE TABLE data_local (id INTEGER)');
$pdo->exec('CREATE TABLE data_template_rrd (id INTEGER, local_data_id INTEGER)');
$pdo->exec('CREATE TABLE graph_local (id INTEGER)');
$pdo->exec('CREATE TABLE graph_templates_item (local_graph_id INTEGER, task_item_id INTEGER)');
$pdo->exec('CREATE TABLE data_source_purge_action (id INTEGER, name TEXT, local_data_id INTEGER, action INTEGER)');
$pdo->exec("INSERT INTO data_source_purge_action VALUES (1, 'queued_9.rrd', 9, 1)");
$pdo->exec("INSERT INTO data_template_data VALUES (0, '', '', ''), (1, '', 'New Traffic', '<path_rra>/new_1.rrd'),
	(2, '', 'Gone Traffic', '<path_rra>/gone_2.rrd'), (3, '', 'Kept Traffic', '<path_rra>/kept_3.rrd')");
$pdo->exec("INSERT INTO poller_item VALUES (1, 'traffic_in'), (1, 'traffic_out')");
$pdo->exec('INSERT INTO data_local VALUES (1), (2), (3)');
$pdo->exec('INSERT INTO data_template_rrd VALUES (11, 1), (21, 2), (31, 3)');
$pdo->exec('INSERT INTO graph_local VALUES (100), (200), (300)');
$pdo->exec('INSERT INTO graph_templates_item VALUES (100, 11), (200, 21), (300, 31)');

function probe_query($sql, $params = array()) {
	$statement = $GLOBALS['pdo']->prepare($sql);
	$statement->execute(array_values($params));

	return $statement;
}

function db_fetch_cell($sql) {
	return probe_query($sql)->fetchColumn();
}

function db_fetch_assoc($sql) {
	return probe_query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return probe_query($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared($sql, $params = array()) {
	return probe_query($sql, $params)->fetch(\PDO::FETCH_ASSOC) ?: array();
}

function read_config_option($name) {
	return '';
}

function maint_debug($message) {
}

function cacti_log(...$args) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function generate_data_source_path($local_data_id) {
	return '<path_rra>/' . $local_data_id . '_gen.rrd';
}

function data_source_path_within_rra($path) {
	return true;
}

function api_graph_remove_multi($ids) {
	$GLOBALS['calls'][] = array('api_graph_remove_multi', array_map('intval', $ids));
}

function api_data_source_remove_multi($ids) {
	$GLOBALS['calls'][] = array('api_data_source_remove_multi', array_map('intval', $ids));
}

$mode = $argv[1] ?? 'cleanup';

if ($mode == 'cleanup') {
	\cacti_fixture_source_function($root . '/poller_maintenance.php', 'cleanup_ds_and_graphs', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/functions.php', 'get_data_source_path', __NAMESPACE__);

	$missing = cleanup_ds_and_graphs();

	exit;
}

/* the other modes stand in for what the code under test calls */
if (true) {
	function cleanup_ds_and_graphs() {
		$GLOBALS['calls'][] = 'cleanup_ds_and_graphs';

		return array();
	}

	function remove_files($file_array) {
		$GLOBALS['calls'][] = 'remove_files:' . implode(',', array_column($file_array, 'name'));

		probe_query('DELETE FROM data_source_purge_action');

		return true;
	}

	function rrdclean_remove_old_copies(...$args) {}
	function rrdclean_archive_path(...$args) { return ''; }
	function set_config_option(...$args) {}
	function authcache_purge() {}
	function secpass_check_expired() {}
	function reindex_devices() {}
}

if ($mode == 'purge') {
	$archived = $purged = 0;
	$poller_start = microtime(true);

	\cacti_fixture_source_function($root . '/poller_maintenance.php', 'rrdfile_purge', __NAMESPACE__);

	rrdfile_purge(true);
} else {
	function rrdfile_purge($force) {
		$GLOBALS['calls'][] = 'rrdfile_purge:' . var_export($force, true);
	}

	\cacti_fixture_source_block($root . '/poller_maintenance.php', __NAMESPACE__,
		'/^(if \\(\\$config\\[\'poller_id\'\\] == 1\\) \\{\\n.*?\\n\\})\\n/ms',
		array('config' => array('poller_id' => 1), 'force' => (bool) $argv[2], 'debug' => (bool) $argv[3]));
}
