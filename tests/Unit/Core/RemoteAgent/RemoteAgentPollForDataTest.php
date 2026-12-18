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
 * remote_agent.php?action=polldata answers the main server's realtime request
 * with a JSON list.  A malformed poller id gets an empty list, an SNMP item
 * takes the retries of its own device, and a script server that cannot be
 * started gives 'U' instead of an error.
 */

namespace RemoteAgentPollForDataTest;

require_once dirname(__DIR__, 4) . '/tests/Helpers/SourceSlice.php';

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['poll_data_request'][$name] ?? $default;
}

function get_filter_request_var($name) {
	return $GLOBALS['poll_data_request'][$name] ?? '';
}

function input_validate_input_number($value) {
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['poll_data_items'];
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return count(array_filter($GLOBALS['poll_data_items'], function ($item) {
		return $item['action'] == POLLER_ACTION_SCRIPT_PHP;
	}));
}

/* the devices by id */
function db_fetch_row_prepared($sql, $params = array()) {
	$GLOBALS['poll_data_device_lookups'][] = $params;

	return $GLOBALS['poll_data_devices'][$params[0]] ?? array();
}

function cacti_snmp_session($hostname, $community, $version, $username, $password, $auth_proto, $priv_pass, $priv_proto, $context, $engine_id, $port, $timeout, $retries, $max_oids) {
	$GLOBALS['poll_data_session'] = array($hostname, $retries, $max_oids);

	return false;
}

function prepare_validate_result(&$output) {
	return is_numeric($output);
}

function read_config_option($name) {
	return '/usr/bin/php';
}

function cacti_escapeshellcmd($command) {
	return $command;
}

function cacti_escapeshellarg($arg) {
	return "'" . $arg . "'";
}

/* the script server cannot be started */
function proc_open($command, $descriptors, &$pipes) {
	return false;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['poll_data_log'][] = $message;
}

if (!function_exists(__NAMESPACE__ . '\\poll_for_data')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/remote_agent.php', 'poll_for_data', __NAMESPACE__);
}

function poll_data_run(array $request) {
	$GLOBALS['poll_data_request'] = $request;
	$GLOBALS['poll_data_log']     = array();

	$warnings = array();

	set_error_handler(function ($errno, $message) use (&$warnings) {
		$warnings[] = $message;

		return true;
	});

	ob_start();

	try {
		poll_for_data();
	} finally {
		$output = ob_get_clean();

		restore_error_handler();
	}

	return array('output' => $output, 'warnings' => $warnings);
}

beforeEach(function () {
	$this->config = $GLOBALS['config'];

	$GLOBALS['config']['base_path']      = '/cacti';
	$GLOBALS['poll_data_items']          = array();
	$GLOBALS['poll_data_devices']        = array();
	$GLOBALS['poll_data_device_lookups'] = array();
});

afterEach(function () {
	$GLOBALS['config'] = $this->config;

	unset($GLOBALS['poll_data_request'], $GLOBALS['poll_data_items'], $GLOBALS['poll_data_devices'], $GLOBALS['poll_data_device_lookups'], $GLOBALS['poll_data_session']);
});

it('answers a malformed poller id with an empty list', function ($poller_id) {
	expect(poll_data_run(array('poller_id' => $poller_id, 'host_id' => 5, 'local_data_ids' => array(9))))
		->toBe(array('output' => '[]', 'warnings' => array()));
})->with(array(
	'missing' => array(null),
	'a list'  => array(array('1')),
	'symbols' => array('1;2'),
));

it('opens the SNMP session with the retries of the requested device', function ($devices, $retries, $max_oids) {
	$GLOBALS['poll_data_devices'] = $devices;
	$GLOBALS['poll_data_items']   = array(array(
		'action'               => POLLER_ACTION_SNMP,
		'hostname'             => 'router.example.net',
		'snmp_version'         => 2,
		'snmp_community'       => 'public',
		'snmp_username'        => '',
		'snmp_password'        => '',
		'snmp_auth_protocol'   => '',
		'snmp_priv_passphrase' => '',
		'snmp_priv_protocol'   => '',
		'snmp_context'         => '',
		'snmp_engine_id'       => '',
		'snmp_port'            => 161,
		'snmp_timeout'         => 500,
		'arg1'                 => '.1.3.6.1.2.1.1.3.0',
		'rrd_name'             => 'uptime',
	));

	$result = poll_data_run(array('poller_id' => '1', 'host_id' => 5, 'local_data_ids' => array(9)));

	expect($result['warnings'])->toBe(array())
		->and($GLOBALS['poll_data_device_lookups'])->toBe(array(array(5)))
		->and($GLOBALS['poll_data_session'])->toBe(array('router.example.net', $retries, $max_oids))
		->and(json_decode($result['output'], true))->toBe(array(array('value' => 'U', 'rrd_name' => 'uptime', 'local_data_id' => 9)));
})->with(array(
	'device found'   => array(array(5 => array('ping_retries' => 3, 'max_oids' => 20)), 3, 20),
	'device missing' => array(array(), 1, 1),
));

it('returns U when the script server cannot be started', function () {
	$GLOBALS['poll_data_items'] = array(array(
		'action'   => POLLER_ACTION_SCRIPT_PHP,
		'arg1'     => 'ss_fake.php ss_fake',
		'rrd_name' => 'value',
	));

	$result = poll_data_run(array('poller_id' => '1', 'host_id' => 5, 'local_data_ids' => array(9)));

	expect($result['warnings'])->toBe(array())
		->and($GLOBALS['poll_data_log'])->toBe(array('ERROR: Unable to start the PHP Script Server'))
		->and(json_decode($result['output'], true))->toBe(array(array('value' => 'U', 'rrd_name' => 'value', 'local_data_id' => 9)));
});
