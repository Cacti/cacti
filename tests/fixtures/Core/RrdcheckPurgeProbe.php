<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real rrdcheck_purge_old_findings(), rrdcheck_boost_bottom() and
 * rrdcheck_master_handler() with a recording db_execute() and prints, for
 * each scenario, the calls made in order as JSON.
 *
 *   php RrdcheckPurgeProbe.php
 */

namespace RrdcheckPurgeProbe;

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

function db_execute($sql) {
	$GLOBALS['rrdcheck_purge']['calls'][] = 'db_execute: ' . $sql;

	return true;
}

function read_config_option($name) {
	return $GLOBALS['rrdcheck_purge']['settings'][$name] ?? '';
}

function set_config_option($name, $value) {
	$GLOBALS['rrdcheck_purge']['settings'][$name] = $value;
	$GLOBALS['rrdcheck_purge']['calls'][]         = 'set_config_option: ' . $name;
}

function rrdcheck_launch_children($type) {
	$GLOBALS['rrdcheck_purge']['calls'][] = 'launch: ' . $type;
}

function rrdcheck_processes_running($type) {
	return 0;
}

function rrdcheck_debug($message) {
}

function rrdcheck_log_statistics($type) {
	$GLOBALS['rrdcheck_purge']['calls'][] = 'statistics: ' . $type;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
}

function start_scenario(array $settings) : void {
	$GLOBALS['rrdcheck_purge'] = array('settings' => $settings, 'calls' => array());
}

foreach (array('rrdcheck_purge_old_findings', 'rrdcheck_boost_bottom') as $function) {
	\cacti_fixture_source_function($root . '/lib/rrdcheck.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/poller_rrdcheck.php', 'rrdcheck_master_handler', __NAMESPACE__);

/* rrdcheck_boost_bottom() includes lib/rrd.php, which needs a full Cacti runtime */
$GLOBALS['config'] = array('base_path' => __DIR__ . '/RrdcheckPurge');
$GLOBALS['type']   = 'pmaster';

$result = array();

start_scenario(array());
rrdcheck_purge_old_findings();
$result['purge'] = $GLOBALS['rrdcheck_purge']['calls'];

start_scenario(array('rrdcheck_enable' => 'on'));
rrdcheck_boost_bottom();
$result['boost_enabled'] = $GLOBALS['rrdcheck_purge']['calls'];

start_scenario(array('rrdcheck_enable' => ''));
rrdcheck_boost_bottom();
$result['boost_disabled'] = $GLOBALS['rrdcheck_purge']['calls'];

start_scenario(array('rrdcheck_enable' => 'on', 'rrdcheck_interval' => 240, 'rrdcheck_last_run_time' => time() - 5 * 3600));
$result['periodic_checked'] = rrdcheck_master_handler(false);
$result['periodic']         = $GLOBALS['rrdcheck_purge']['calls'];

start_scenario(array('rrdcheck_enable' => 'on', 'rrdcheck_interval' => 240, 'rrdcheck_last_run_time' => time() - 3600));
$result['not_due_checked'] = rrdcheck_master_handler(false);
$result['not_due']         = $GLOBALS['rrdcheck_purge']['calls'];

print json_encode($result);
