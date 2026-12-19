<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in DSStats and RRDcheck child launch and kill functions with
 * a held process registry and reports the log category of every message they
 * write and of every kill they request.
 */

namespace Cacti\Test\CollectorLogCategory;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = realpath(dirname(__DIR__, 3));

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('SIGTERM')) {
	define('SIGTERM', 15);
}

$GLOBALS['config'] = array('base_path' => $root);
$GLOBALS['debug']  = false;
$GLOBALS['type']   = 'bmaster';
$GLOBALS['events'] = array();

function read_config_option($name) {
	return '';
}

function dsstats_debug($message) {
}

function rrdcheck_debug($message) {
}

function exec_background($binary, $arguments) {
}

function sleep($seconds) {
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['events'][] = array($environ, preg_replace('/ (Number|PID) \d+/', ' $1 N', $message));
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return array(array('tasktype' => 'task', 'taskname' => 'bchild', 'taskid' => 1, 'pid' => 4242));
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function cacti_process_registry_local_rows($rows) {
	return $rows;
}

function cacti_process_still_running($pid) {
	return true;
}

function cacti_process_kill($pid, $signal, $environ) {
	$GLOBALS['events'][] = array($environ, 'kill');
}

function unregister_process(...$args) {
}

foreach (array('dsstats' => 'lib/dsstats.php', 'rrdcheck' => 'lib/rrdcheck.php') as $prefix => $file) {
	foreach (array('launch_children', 'get_subtype', 'kill_running_processes') as $function) {
		\cacti_fixture_source_function($root . '/' . $file, $prefix . '_' . $function, __NAMESPACE__);
	}
}

$result = array();

foreach (array('dsstats', 'rrdcheck') as $prefix) {
	$GLOBALS['events'] = array();

	call_user_func(__NAMESPACE__ . '\\' . $prefix . '_launch_children', 'bmaster');
	call_user_func(__NAMESPACE__ . '\\' . $prefix . '_kill_running_processes');

	$result[$prefix] = $GLOBALS['events'];
}

print json_encode($result, JSON_THROW_ON_ERROR);
