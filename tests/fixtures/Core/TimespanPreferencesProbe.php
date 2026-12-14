<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the unchanged graph timespan functions of lib/time.php and
 * lib/timespan_settings.php, in the order lib/timespan_settings.php calls
 * them, at a fixed time and with the given request, session and user
 * settings. Prints the range and the session it leaves.
 *
 *   php TimespanPreferencesProbe.php '{"now":"2026-12-13 23:20","request":{...},"session":{...},"settings":{...}}'
 */

namespace CactiTimespanPreferencesProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

date_default_timezone_set('UTC');

require $root . '/include/global_constants.php';

$GLOBALS['probe'] = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

foreach (array('get_timespan', 'month_shift', 'check_month_boundaries', 'shift_right_boundary', 'shift_time') as $function) {
	\cacti_fixture_source_function($root . '/lib/time.php', $function, __NAMESPACE__);
}

foreach (array('initialize_timespan', 'process_html_variables', 'process_user_input', 'set_preset_timespan', 'finalize_timespan') as $function) {
	\cacti_fixture_source_function($root . '/lib/timespan_settings.php', $function, __NAMESPACE__);
}

function time() {
	return strtotime($GLOBALS['probe']['now']);
}

function read_user_setting($name, $default = false) {
	$settings = ($GLOBALS['probe']['settings'] ?? array()) + array(
		'default_timespan'            => GT_LAST_DAY,
		'default_timeshift'           => GTS_1_DAY,
		'first_weekdayid'             => 1,
		'allow_graph_dates_in_future' => 'on',
		'day_shift_start'             => '07:00',
		'day_shift_end'               => '18:00',
	);

	return $settings[$name] ?? $default;
}

function read_config_option($name, $force = false) {
	return $name == 'poller_lastrun_1' ? time() : '';
}

function get_current_page() {
	return 'graph_view.php';
}

function isset_request_var($name) {
	return isset($GLOBALS['probe']['request'][$name]);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}

function get_filter_request_var($name) {
	return $GLOBALS['probe']['request'][$name] ?? '';
}

function set_request_var($name, $value) {
	$GLOBALS['probe']['request'][$name] = $value;
}

function load_current_session_value($request_var_name, $session_var_name, $default_value) {
	if (isset_request_var($request_var_name)) {
		$_SESSION[$session_var_name] = get_request_var($request_var_name);
	} elseif (isset($_SESSION[$session_var_name])) {
		set_request_var($request_var_name, $_SESSION[$session_var_name]);
	} else {
		set_request_var($request_var_name, $default_value);
	}
}

function sanitize_search_string($value) {
	return $value;
}

function get_browser_query_string() {
	return '';
}

$_SESSION = $GLOBALS['probe']['session'] ?? array();

$timespan = array();

if (isset($GLOBALS['probe']['preset'])) {
	get_timespan($timespan, time(), $GLOBALS['probe']['preset'], 1);
} else {
	initialize_timespan($timespan);
	process_html_variables();
	process_user_input($timespan, $GLOBALS['probe']['timeshift'] ?? '1 day');
	finalize_timespan($timespan);
}

print json_encode(array(
	'begin'    => date('Y-m-d H:i', $timespan['begin_now']),
	'end'      => date('Y-m-d H:i', $timespan['end_now']),
	'timespan' => $_SESSION['sess_current_timespan'] ?? null,
));
