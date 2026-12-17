<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace AutomationTemplateSaveFixture;

/*
 * Saves a Device Rule (automation template) through form_save() in
 * automation_templates.php and reports the redirect and the saved id.
 * argv[1]: error | new | existing
 */

require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$mode = $argv[1] ?? 'error';
$request = ['save_component_template' => '1', 'id' => $mode === 'existing' ? '8' : '0',
	'host_template' => $mode === 'error' ? '' : '3', 'availability_method' => '2',
	'sysDescr' => 'Linux', 'sysName' => '', 'sysOid' => ''];
$location = '';
$saved = [];
$error = false;
$filtered = [];

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/automation_templates.php', 'form_save', __NAMESPACE__);

// every request accessor reads the scenario's request array
function request_value(string $name, mixed $default = null): mixed {
	return $GLOBALS['request'][$name] ?? $default;
}

function isset_request_var(string $name): bool {
	return request_value($name) !== null;
}

function isempty_request_var(string $name): bool {
	return empty(request_value($name));
}

function get_request_var(string $name, mixed $default = ''): mixed {
	return request_value($name, $default);
}

function get_nfilter_request_var(string $name, mixed $default = ''): mixed {
	return request_value($name, $default);
}

function get_filter_request_var(string $name): int {
	$GLOBALS['filtered'][] = $name;
	$GLOBALS['request'][$name] = (int) $GLOBALS['request'][$name];
	return $GLOBALS['request'][$name];
}

function form_input_validate(mixed $value, string $name, string $regex, bool $allow_nulls, int $code): mixed {
	if ($value === '' && !$allow_nulls) {
		$GLOBALS['error'] = true;
	}
	return $value;
}

function is_error_message(): bool {
	return $GLOBALS['error'];
}

function db_fetch_cell(string $sql): int {
	return 4;
}

function sql_save(array $save, string $table): int {
	$GLOBALS['saved'][] = $save;
	return empty($save['id']) ? 12 : (int) $save['id'];
}

function raise_message(mixed $id): void {
}

function header(string $value): void {
	$GLOBALS['location'] = $value;
}

form_save();

print json_encode(['location' => $location, 'saved' => $saved, 'filtered' => $filtered], JSON_THROW_ON_ERROR) . PHP_EOL;
