<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Runs the real host.php form_actions() Delete confirmation and checks that
// the two Delete Method radio buttons post different delete_type values:
// 1 keeps the device's Graphs and Data Sources, 2 deletes them.

namespace CactiDeviceDeleteMethodFixture;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

cacti_fixture_source_function($root . '/host.php', 'form_actions', __NAMESPACE__);

$GLOBALS['cacti_fixture_contract'] = [
	'name'      => 'device-delete-method', 'complete' => false, 'assertions' => 0,
	'producers' => ['tests/fixtures/Core/DeviceDeleteMethod.php', 'tests/Helpers/FixtureCoverage.php', 'tests/Helpers/RequestCoverage.php'],
];

$GLOBALS['request'] = ['drp_action' => '1'];
$_POST              = ['drp_action' => '1', 'chk_5' => 'on'];

function gfrv(string $name, mixed ...$filter) : mixed {
	return $GLOBALS['request'][$name] ?? '';
}

function grv(string $name) : mixed {
	return $GLOBALS['request'][$name] ?? '';
}

function gnrv(string $name) : mixed {
	return $GLOBALS['request'][$name] ?? '';
}

function isrv(string $name) : bool {
	return isset($GLOBALS['request'][$name]);
}

// The user has no device restrictions.
function host_denied_devices(array $host_ids) : array {
	return [];
}

function add_tree_names_to_actions_array() : void {
}

function input_validate_input_number(mixed $value, string $name = '') : void {
}

function htmle(mixed $value) : string {
	return htmlspecialchars((string) $value);
}

function db_fetch_cell_prepared(string $query, array $params = []) : string {
	return 'Device ' . $params[0];
}

function db_fetch_assoc(string $query) : array {
	return [];
}

function db_fetch_assoc_prepared(string $query, array $params = []) : array {
	return [];
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function read_user_setting(string $name) : int {
	return 0;
}

function __(string $format, mixed ...$args) : string {
	return vsprintf($format, $args);
}

function api_plugin_hook_function(string $hook, mixed $data = '') : mixed {
	return $data;
}

function form_continue_confirmation(array $form_data, string $hook, array $save) : void {
	$GLOBALS['form_data'] = $form_data;
}

form_actions();

$delete_type = $GLOBALS['form_data']['options'][1]['extra']['delete_type'] ?? null;

if (!is_array($delete_type) || $delete_type['method'] !== 'radio') {
	throw new RuntimeException('The Delete confirmation has no delete_type radio field');
}

$values = [];

foreach ($delete_type['items'] as $item) {
	$values[str_starts_with($item['radio_caption'], 'Leave') ? 'leave' : 'delete'] = (int) $item['radio_value'];
}

if ($values !== ['leave' => 1, 'delete' => 2]) {
	throw new RuntimeException('Unexpected delete_type values: ' . json_encode($values));
}

$GLOBALS['cacti_fixture_contract']['assertions']++;

if ((int) $delete_type['default'] !== 2) {
	throw new RuntimeException('Delete must remain the default Delete Method');
}

$GLOBALS['cacti_fixture_contract']['assertions']++;
$GLOBALS['cacti_fixture_contract']['complete'] = true;

print "Device delete method passed\n";
