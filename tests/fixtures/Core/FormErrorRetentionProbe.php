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
 * Saves a network with the unchanged api_networks_save() of automation_networks.php
 * (mode "network", with the field values in "changes") or a Data Collector with the
 * unchanged form_save() of pollers.php (mode "poller"), and prints the result, the
 * session and the rows saved.
 *
 *   php FormErrorRetentionProbe.php '{"mode":"network","changes":{"ping_port":"99999"}}'
 *   php FormErrorRetentionProbe.php '{"mode":"poller","processes":"0","threads":"4"}'
 */

namespace CactiFormErrorRetention;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);
\cacti_fixture_source_function($root . '/lib/functions.php', 'form_input_validate', __NAMESPACE__);
\cacti_fixture_source_function($root . '/automation_networks.php', 'api_networks_save', __NAMESPACE__);
\cacti_fixture_source_function($root . '/pollers.php', 'form_save', __NAMESPACE__);

const MESSAGE_LEVEL_WARN  = 2;
const MESSAGE_LEVEL_ERROR = 3;

function read_config_option($name) {
	return '';
}

function raise_message($id, $text = '', $level = 0) {
	$GLOBALS['fer_messages'][] = $id;
}

function is_error_message() {
	return !empty($_SESSION['sess_error_fields']) || in_array('automation_message', $GLOBALS['fer_messages'], true);
}

function sql_save($save, $table) {
	$GLOBALS['fer_saved'][$table] = $save;

	return 5;
}

function __esc($text, ...$args) {
	return vsprintf($text, $args);
}

function __($text, ...$args) {
	return vsprintf($text, $args);
}

function automation_calculate_total_ips($range) {
	return preg_match('/^192\.0\.2\.0\/30$/', $range) ? 2 : false;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function csrf_require_post() {
}

function isset_request_var($name) {
	return isset($GLOBALS['fer_request'][$name]);
}

function get_filter_request_var($name) {
	return $GLOBALS['fer_request'][$name];
}

function get_nfilter_request_var($name) {
	return $GLOBALS['fer_request'][$name] ?? '';
}

function is_ipaddress($value) {
	return true;
}

function is_realm_allowed($realm) {
	return true;
}

function poller_check_duplicate_poller_id($id, $hostname, $column) {
	return false;
}

/* the saved row goes to a Remote Data Collector only; Main Poller 1 has none */
function poller_push_row_to_remote($poller_id) {
}

function header($location) {
	$GLOBALS['fer_location'] = $location;
}

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$_SESSION                = array();
$GLOBALS['fer_messages'] = array();
$GLOBALS['fer_saved']    = array();

if ($scenario['mode'] == 'network') {
	$result = api_networks_save($scenario['changes'] + array(
		'id' => '2', 'name' => 'net', 'poller_id' => '1', 'site_id' => '1', 'subnet_range' => '192.0.2.0/30',
		'dns_servers' => 'dns.example.com', 'threads' => '1', 'run_limit' => '1200', 'notification_email' => '',
		'notification_fromname' => '', 'notification_fromemail' => '', 'snmp_id' => '1', 'ping_method' => '2',
		'ping_port' => '23', 'ping_timeout' => '400', 'ping_retries' => '1', 'sched_type' => '1',
		'start_at' => '2026-12-14 08:00', 'orig_start_at' => '2026-12-14 08:00',
		'orig_sched_type' => '1', 'recur_every' => '1'
	));
} else {
	$GLOBALS['fer_request'] = array(
		'save_component_poller' => '1', 'id' => '1', 'name' => 'Main Poller', 'hostname' => '192.0.2.1',
		'timezone' => 'UTC', 'notes' => '', 'processes' => $scenario['processes'], 'threads' => $scenario['threads']
	);

	$result = form_save();
}

print json_encode(array('result' => $result, 'session' => $_SESSION, 'saved' => $GLOBALS['fer_saved']));
