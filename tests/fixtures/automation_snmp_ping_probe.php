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

namespace AutomationSnmpPingFixture;

require_once dirname(__DIR__) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

foreach (['PING_SNMP' => 2, 'AVAIL_PING' => 3, 'POLLER_VERBOSITY_MEDIUM' => 3] as $name => $value) {
	define($name, $value);
}

$GLOBALS['scenario'] = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$GLOBALS['counts']   = ['up' => 0, 'snmp' => 0, 'summary' => ''];
$GLOBALS['claimed']  = false;

class Net_Ping {
	public array $host = [];
	public int $retries;
	public int $port;

	public function ping(int ...$args) : bool {
		return true;
	}
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	if (str_contains($sql, 'automation_networks')) {
		return ['dns_servers' => '', 'enable_netbios' => '', 'snmp_id' => 1, 'poller_id' => 1, 'site_id' => 1,
			'ping_retries' => 1, 'ping_port' => 33439, 'ping_timeout' => 400,
			'ping_method' => $GLOBALS['scenario']['method'], 'same_sysname' => 'on', 'add_to_cacti' => ''];
	}

	if (str_contains($sql, 'automation_ips') && !$GLOBALS['claimed']) {
		$GLOBALS['claimed'] = true;

		return ['ip_address' => '192.0.2.10'];
	}

	return [];
}
function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return str_contains($sql, 'automation_processes') ? 'run' : 0;
}
function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}
function db_fetch_cell(string $sql) : mixed {
	return 0;
}
function db_fetch_assoc(string $sql) : array {
	return [];
}
function db_execute_prepared(string $sql, array $params = []) : bool {
	return true;
}
function db_like_escape(string $value) : string {
	return $value;
}
function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}
function cacti_log(string $message, mixed ...$args) : void {
	if (str_contains($message, 'Finished')) {
		$GLOBALS['counts']['summary'] = $message;
	}
}
function is_ipaddress(string $value) : bool {
	return filter_var($value, FILTER_VALIDATE_IP) !== false;
}
function cacti_strtolower(string $value) : string {
	return strtolower($value);
}
function gethostbyaddr(string $ip) : string {
	return $ip;
}
function automation_valid_snmp_device(array &$device) : bool {
	$device['snmp_sysName'] = $GLOBALS['scenario']['sysName'];

	return $GLOBALS['scenario']['answers'];
}
function addUpDevice(int $network, int $pid) : void {
	$GLOBALS['counts']['up']++;
}
function addSNMPDevice(int $network, int $pid) : void {
	$GLOBALS['counts']['snmp']++;
}
function updateDownDevice(int $network, string $ip) : void {
}
function markIPRunning(string $ip, int $network) : void {
}
function markIPDone(string $ip, int $network) : void {
}
function automation_find_os(mixed ...$args) : bool {
	return false;
}
function automation_debug(string $message) : void {
}
function automation_get_pid() : string {
	return '';
}

$GLOBALS['dryrun'] = false;

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['counts']);
});

cacti_fixture_source_function(dirname(__DIR__, 2) . '/poller_automation.php', 'discoverDevices', __NAMESPACE__);

discoverDevices(7, 1);
