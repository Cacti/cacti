<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Console\Command;

// Only the isolated device tests load these recording doubles.
final class DeviceFixture {
	public static array $rows      = [];
	public static array $actions   = [];
	public static array $writes    = [];
	public static array $logs      = [];
	public static bool $success    = true;
	public static array $saves     = [];
	public static array $removed   = [];
	public static array $prechecks = [];
	public static array $clones    = [];
	public static array $warnings  = [];
	public static array $errors    = [];
}

function db_fetch_assoc_prepared(string $sql, array $params): array {
	foreach (DeviceFixture::$rows as $match => $result) {
		if (str_contains($sql, $match)) {
			return $result instanceof \Closure ? $result($params) : $result;
		}
	}

	throw new \LogicException("Unexpected device query: $sql");
}

function db_fetch_assoc(string $sql): array {
	return db_fetch_assoc_prepared($sql, []);
}

function db_fetch_row_prepared(string $sql, array $params): array {
	return db_fetch_assoc_prepared($sql, $params);
}

function db_fetch_cell_prepared(string $sql, array $params): int {
	return $params === [8] ? 8 : 0;
}

function db_execute_prepared(string $sql, array $params): bool {
	DeviceFixture::$writes[] = [$sql, $params];

	return true;
}

function db_switch_remote_to_main(): void {
	DeviceFixture::$actions[] = 'switch';
}

function cacti_log(string $message, bool $output, string $category): void {
	DeviceFixture::$logs[] = $message;
}

function getHostTemplates(): array {
	return [8 => 'Router', 9 => 'Switch'];
}

function displayHostTemplates(array $templates): void {
	DeviceFixture::$actions[] = ['templates', $templates];
}

function api_device_save(mixed ...$args): int {
	DeviceFixture::$saves[] = $args;

	return DeviceFixture::$success ? $args[0] : 0;
}

function api_device_remove_multi(array $ids): void {
	DeviceFixture::$removed[] = $ids;
}

function is_error_message(): bool {
	return DeviceFixture::$errors !== [];
}

function run_data_query(int $host, int $query): void {
	DeviceFixture::$actions[] = ['query', $host, $query];
}

function object_cache_get_totals(string $type, int $host, bool $refresh = false): void {
	DeviceFixture::$actions[] = [$type, $host, $refresh];
}

function object_cache_update_totals(string $mode): void {
	DeviceFixture::$actions[] = ['update', $mode];
}

function automation_hook_graph_template(int $host, int $template): void {
	DeviceFixture::$actions[] = ['automation', $host, $template];
}

function api_plugin_hook_function(string $hook, array $values): void {
	DeviceFixture::$actions[] = [$hook, $values];
}

function api_clone_device_template_check_for_errors(mixed ...$args): array {
	DeviceFixture::$prechecks[] = $args;

	return ['errors' => DeviceFixture::$errors, 'warnings' => DeviceFixture::$warnings];
}

function api_clone_device_template(mixed ...$args): bool {
	DeviceFixture::$clones[] = $args;

	return DeviceFixture::$success;
}
