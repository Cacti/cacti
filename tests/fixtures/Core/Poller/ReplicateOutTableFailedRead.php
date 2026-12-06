<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged replicate_out_table() against database stand-ins for a failed and an empty
 * source read, and prints the statements it sent to the collector and what it logged as JSON. */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 4);

if (is_file($root . '/tests/Helpers/RequestCoverage.php')) {
	require $root . '/tests/Helpers/RequestCoverage.php';
}

require $root . '/tests/Helpers/SourceSlice.php';

define('POLLER_VERBOSITY_NONE', 1);

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof Countable ? count($value) : 0;
}

function db_fetch_row($sql, $log = true, $conn = false) {
	return array('Table' => 'user_auth_group', 'Create Table' => 'CREATE TABLE `user_auth_group` (id int)');
}

function db_table_exists($table, $log = true, $conn = false) {
	return true;
}

function db_execute($sql, $log = true, $conn = false) {
	$GLOBALS['statements'][] = $sql;

	return true;
}

function replicate_log($message, $level = POLLER_VERBOSITY_NONE) {
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['log'][] = $message;
}

cacti_fixture_source_function($root . '/lib/poller.php', 'replicate_out_table', '');

$results = array();

foreach (array('failed' => false, 'empty' => array()) as $case => $data) {
	$GLOBALS['statements'] = array();
	$GLOBALS['log']        = array();

	replicate_out_table('collector', $data, 'user_auth_group', 2);

	$results[$case] = array('statements' => $GLOBALS['statements'], 'log' => $GLOBALS['log']);
}

print json_encode($results) . PHP_EOL;
