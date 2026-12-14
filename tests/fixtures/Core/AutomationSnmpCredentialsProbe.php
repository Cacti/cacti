<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Tries two SNMP option sets against a device that answers none of them and
 * against one that answers the second, and prints the credentials each device
 * is left with as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('HOST_DOWN', 1);
define('HOST_UP', 3);

class ProbeSnmpSession {
	public function close() {
	}
}

$GLOBALS['probe_answers'] = '';

function cacti_oid_numeric_format() {
}

function automation_debug($text) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$item = array('snmp_id' => 1, 'snmp_port' => 161, 'snmp_timeout' => 500, 'snmp_retries' => 1,
		'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '',
		'snmp_context' => '', 'snmp_engine_id' => '', 'max_oids' => 10, 'bulk_walk_size' => 0);

	return array(
		array_merge($item, array('snmp_version' => 2, 'snmp_community' => 'public', 'snmp_username' => '', 'snmp_password' => '')),
		array_merge($item, array('snmp_version' => 3, 'snmp_community' => '', 'snmp_username' => 'admin', 'snmp_password' => 'secret')),
	);
}

function cacti_snmp_session($hostname, $community, $version, $username, ...$args) {
	return ($GLOBALS['probe_answers'] === $username ? new ProbeSnmpSession() : false);
}

function cacti_snmp_session_get($session, $oid) {
	return ($oid == '.1.3.6.1.2.1.1.2.0' ? '.1.3.6.1.4.1.8072.3.2.10' : '');
}

function cacti_snmp_select_uptime($uptime, $engine_time) {
	return false;
}

cacti_fixture_source_function($root . '/lib/api_automation.php', 'automation_valid_snmp_device', '');

$result = array();

foreach (array('silent' => 'nobody', 'second' => 'admin') as $case => $answers) {
	$GLOBALS['probe_answers'] = $answers;

	$device = array('ip_address' => '192.0.2.10', 'snmp_id' => 1);
	$up     = automation_valid_snmp_device($device);

	$result[$case] = array(
		'up'             => $up,
		'snmp_version'   => $device['snmp_version'],
		'snmp_community' => $device['snmp_community'],
		'snmp_username'  => $device['snmp_username'],
		'snmp_password'  => $device['snmp_password'],
	);
}

print json_encode($result);
