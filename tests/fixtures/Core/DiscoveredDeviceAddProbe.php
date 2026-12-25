<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\DiscoveredDeviceAdd;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Runs the Add action of automation_devices.php for one discovered device and
 * prints the calls it made. argv[1] is the id automation_add_device() returns.
 * With argv[2] 'gone' the discovered row no longer exists.
 */

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['host_id'] = (int) $argv[1];
$GLOBALS['calls']   = [];

const MESSAGE_LEVEL_INFO  = 1;
const MESSAGE_LEVEL_ERROR = 3;

function csrf_require_post() : void {
}

function isrv(string $name) : bool {
	return true;
}

function gnrv(string $name) : mixed {
	return $name === 'drp_action' ? '1' : 'selection';
}

function gfrv(string $name, mixed ...$filter) : mixed {
	return '1';
}

function sanitize_unserialize_selected_items(mixed $items) : array {
	return [7];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

function db_fetch_row_prepared(string $sql, array $params) : array {
	global $argv;

	if (($argv[2] ?? '') === 'gone' && str_contains($sql, 'automation_devices')) {
		return [];
	}

	if (str_contains($sql, 'automation_networks')) {
		return [];
	}

	return ['network_id' => 0, 'hostname' => 'switch', 'ip' => '192.0.2.7', 'sysName' => 'switch', 'sysDescr' => 'Fixture Switch',
		'sysLocation' => 'Rack 1', 'sysContact' => 'ops', 'sysUptime' => '12345'];
}

function db_execute_prepared(string $sql, array $params) : bool {
	$GLOBALS['calls'][] = ['update', $params];

	return true;
}

function automation_add_device(array $device, bool $web = false) : int {
	$GLOBALS['calls'][] = ['add', $device['ip']];

	return $GLOBALS['host_id'];
}

function automation_update_device(int $host_id) : void {
	$GLOBALS['calls'][] = ['rules', $host_id];
}

function raise_message(mixed ...$args) : void {
}

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['calls']);
});

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/automation_devices.php', 'form_actions', __NAMESPACE__);

form_actions();
