<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Submits a custom graph date range that can not be read and one that can,
 * and prints the range each leaves and the messages raised as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('GT_CUSTOM', 0);
define('MESSAGE_LEVEL_ERROR', 3);

$GLOBALS['probe_messages'] = array();

function isset_request_var($name) {
	return isset($GLOBALS['probe_request'][$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe_request'][$name] ?? $default;
}

function set_request_var($name, $value) {
	$GLOBALS['probe_request'][$name] = $value;
}

function sanitize_search_string($value) {
	return $value;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['probe_messages'][] = $id;
}

function __($text, ...$args) {
	return $text;
}

function shift_time(&$timespan, $direction, $timeshift) {
}

function set_preset_timespan(&$timespan) {
}

cacti_fixture_source_function($root . '/lib/timespan_settings.php', 'process_user_input', '');

$result = array();

foreach (array('unreadable' => array('garbage', '2026-12-13 10:00'), 'readable' => array('2026-12-12 08:00', '2026-12-13 08:00')) as $case => $dates) {
	$_SESSION = array(
		'sess_current_date1'              => '2026-12-12 00:00',
		'sess_current_date2'              => '2026-12-13 00:00',
		'sess_current_timespan_begin_now' => 1797033600,
		'sess_current_timespan_end_now'   => 1797120000,
	);

	$GLOBALS['probe_request']  = array('date1' => $dates[0], 'date2' => $dates[1]);
	$GLOBALS['probe_messages'] = array();

	$timespan = array();
	process_user_input($timespan, 0);

	$result[$case] = array(
		'date1'    => $timespan['current_value_date1'],
		'begin'    => $timespan['begin_now'],
		'custom'   => $_SESSION['custom'] ?? null,
		'messages' => $GLOBALS['probe_messages'],
	);
}

print json_encode($result);
