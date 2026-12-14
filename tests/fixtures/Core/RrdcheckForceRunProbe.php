<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real rrdcheck_master_handler() and the poller_rrdcheck.php type
 * dispatch with recording stubs, and prints what each scenario launched and
 * wrote as JSON.
 *
 *   php RrdcheckForceRunProbe.php
 */

namespace RrdcheckForceRunProbe;

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

function read_config_option($name) {
	return $GLOBALS['rrdcheck_force']['settings'][$name] ?? '';
}

function set_config_option($name, $value) {
	$GLOBALS['rrdcheck_force']['settings'][$name] = $value;
	$GLOBALS['rrdcheck_force']['writes'][]        = $name;
}

function rrdcheck_debug($message) {
}

function rrdcheck_launch_children($type) {
	$GLOBALS['rrdcheck_force']['launched'][] = $type;
}

function rrdcheck_processes_running($type) {
	return 0;
}

function db_execute($sql) {
	return true;
}

function rrdcheck_log_statistics($type) {
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
}

function run(string $root, array $settings, bool $forcerun) : array {
	$GLOBALS['rrdcheck_force'] = array('settings' => $settings, 'writes' => array(), 'launched' => array());
	$GLOBALS['type']           = 'pmaster';

	$locals = \cacti_fixture_source_block(
		$root . '/poller_rrdcheck.php',
		__NAMESPACE__,
		'/^(\$checked = false;\n.*?^if \(\$checked\) \{\n.*?^\})/ms',
		array('type' => 'pmaster', 'forcerun' => $forcerun, 'thread_id' => 0)
	);

	return array(
		'checked'  => $locals['checked'],
		'launched' => $GLOBALS['rrdcheck_force']['launched'],
		'writes'   => $GLOBALS['rrdcheck_force']['writes'],
		'interval' => $GLOBALS['rrdcheck_force']['settings']['rrdcheck_interval'],
	);
}

\cacti_fixture_source_function($root . '/poller_rrdcheck.php', 'rrdcheck_master_handler', __NAMESPACE__);

$boost = array('rrdcheck_enable' => 'on', 'boost_rrd_update_enable' => 'on', 'rrdcheck_interval' => 'boost', 'rrdcheck_last_run_time' => 1000);

print json_encode(array(
	'boost_forced'   => run($root, $boost, true),
	'boost_unforced' => run($root, $boost, false),
	'not_due'        => run($root, array('rrdcheck_enable' => 'on', 'rrdcheck_interval' => 240, 'rrdcheck_last_run_time' => time() - 3600), false),
	'due'            => run($root, array('rrdcheck_enable' => 'on', 'rrdcheck_interval' => 240, 'rrdcheck_last_run_time' => time() - 5 * 3600), false),
));
