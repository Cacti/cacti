<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace AutomationDevicesPurgeFixture;

/*
 * Runs purge_discovery_results() from automation_devices.php after the page
 * has stored its filter, the way the controller does. argv[1] is the posted
 * network, or "missing" when the request posts none; the stored filter is
 * always "Any" (-1), as another tab may have left it. argv[2] is "confirm"
 * when the request also posts purge_all=1.
 */

require dirname(__DIR__, 2) . '/include/global_constants.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$posted = $argv[1] ?? 'missing';
$confirmed = ($argv[2] ?? '') === 'confirm';
$_POST = $posted === 'missing' ? ['action' => 'purge'] : ['action' => 'purge', 'network' => $posted];
// validate_store_request_vars() fills in the session value when the request has none
$request = ['network' => $_POST['network'] ?? '-1'];
if ($confirmed) {
	$request['purge_all'] = '1';
}
$writes = [];
$messages = [];
$location = '';

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/automation_devices.php', 'purge_discovery_results', __NAMESPACE__);

function isset_request_var(string $name): bool {
	return isset($GLOBALS['request'][$name]);
}

function get_request_var(string $name, mixed $default = ''): mixed {
	return $GLOBALS['request'][$name] ?? $default;
}

function get_filter_request_var(string $name): int {
	$GLOBALS['request'][$name] = (int) $GLOBALS['request'][$name];
	return $GLOBALS['request'][$name];
}

function db_execute_prepared(string $sql, array $params = []): bool {
	$GLOBALS['writes'][] = [$sql, $params];
	return true;
}

function db_execute(string $sql): bool {
	$GLOBALS['writes'][] = [$sql, []];
	return true;
}

function raise_message(mixed $id, mixed ...$args): void {
	$GLOBALS['messages'][] = $id;
}

function __(string $text, mixed ...$args): string {
	return $text;
}

function header(string $value): void {
	$GLOBALS['location'] = $value;
}

register_shutdown_function(static function (): void {
	print json_encode(['writes' => $GLOBALS['writes'], 'messages' => $GLOBALS['messages'], 'location' => $GLOBALS['location']], JSON_THROW_ON_ERROR) . PHP_EOL;
	exit(0);
});

// the controller notes what the request posted, then process_request_vars() stores the
// filter through set_request_var(), which also writes it into $_POST
$network_posted = isset($_POST['network']);
$_POST['network'] = $request['network'];

purge_discovery_results($network_posted);
