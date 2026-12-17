<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace DiscoveryWorkerSnmpStatsFixture;

use RuntimeException;

/*
 * Runs discoverDevices() for one address that answers SNMP Get (the network's
 * availability method) and reports the counters and the thread summary.
 * Scenarios:
 *   named        - the agent reports a sysName and the device is added
 *   empty-name   - the agent answers but reports an empty sysName
 *   add-fails    - the device matches a template but automation_add_device() returns 0
 */

require dirname(__DIR__, 2) . '/include/global_constants.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$scenario = $argv[1] ?? 'named';
$address = '192.0.2.10';
$served = false;
$up_counts = 0;
$snmp_counts = 0;
$matches = 0;
$host_adds = 0;
$found = [];
$logs = [];

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/poller_automation.php', 'discoverDevices', __NAMESPACE__);

function db_fetch_row_prepared(string $sql, array $params): array {
	if (str_contains($sql, 'FROM automation_networks')) {
		return ['name' => 'fixture', 'dns_servers' => '', 'enable_netbios' => '',
			'snmp_id' => 7, 'poller_id' => 1, 'site_id' => 0, 'ping_retries' => 0,
			'ping_port' => 0, 'ping_method' => PING_SNMP, 'same_sysname' => 'on',
			'add_to_cacti' => 'on'];
	}
	if (str_contains($sql, 'FROM automation_ips')) {
		if ($GLOBALS['served']) {
			return [];
		}
		$GLOBALS['served'] = true;
		return ['ip_address' => $GLOBALS['address']];
	}
	if (str_contains($sql, 'FROM host')) {
		return [];
	}
	throw new RuntimeException('Unexpected database lookup');
}

function db_fetch_assoc(string $sql): array {
	return [];
}

function db_fetch_cell_prepared(string $sql, array $params): string|int {
	if (str_contains($sql, 'SELECT command')) {
		return 'running';
	}
	if (str_contains($sql, 'FROM graph_local')) {
		return 2;
	}
	if (str_contains($sql, 'FROM host')) {
		return 0;
	}
	throw new RuntimeException('Unexpected database count');
}

function db_execute_prepared(string $sql, array $params): bool {
	if (str_contains($sql, 'REPLACE INTO automation_devices')) {
		$GLOBALS['found'][] = $params[2];
	}
	return true;
}

function automation_debug(string $message): void {
}

function cacti_log(mixed $message, mixed ...$args): void {
	$GLOBALS['logs'][] = $message;
}

function automation_get_pid(): string {
	return 'fixture';
}

function cacti_sizeof(mixed $value): int {
	return is_array($value) ? count($value) : 0;
}

function markIPRunning(string $address, int $network_id): void {
}

function markIPDone(string $address, int $network_id): void {
}

function automation_valid_snmp_device(array &$device): bool {
	$device['snmp_sysName']  = $GLOBALS['scenario'] === 'empty-name' ? '' : 'router.example';
	$device['snmp_sysDescr'] = 'Fixture OS';
	return true;
}

function gethostbyaddr(string $address): string {
	return $address;
}

function is_ipaddress(string $address): bool {
	return filter_var($address, FILTER_VALIDATE_IP) !== false;
}

function addUpDevice(int $network_id, int $pid): void {
	$GLOBALS['up_counts']++;
}

function addSNMPDevice(int $network_id, int $pid): void {
	$GLOBALS['snmp_counts']++;
}

function automation_find_os(string $description, string $oid, string $name): array|false {
	$GLOBALS['matches']++;
	return ['name' => 'Fixture OS', 'host_template' => 3, 'availability_method' => 2];
}

function automation_add_device(array $device): int {
	$GLOBALS['host_adds']++;
	return $GLOBALS['scenario'] === 'add-fails' ? 0 : 55;
}

function automation_update_device(int $host_id): void {
}

final class Net_Ping {
	public array $host = [];
	public int $retries = 0;
	public int $port = 0;
}

discoverDevices(7, 1);

echo json_encode(compact('up_counts', 'snmp_counts', 'matches', 'host_adds', 'found', 'logs'), JSON_THROW_ON_ERROR), PHP_EOL;
