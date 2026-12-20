<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/Plugin/PluginApi.php';

/**
 * Returns the capability map supported by this Cacti core version so plugins
 * can negotiate features without ad-hoc function_exists() probing.
 *
 * @return array<string, bool>
 */
function cacti_plugin_capabilities(): array {
	return Cacti\Plugin\PluginApi::capabilities();
}

/**
 * Checks whether Cacti core supports a named plugin capability.
 */
function cacti_supports(string $capability): bool {
	return Cacti\Plugin\PluginApi::supports($capability);
}

/**
 * Builds a parameterized device dataset query descriptor scoped by filters so
 * plugins do not duplicate raw SQL against core host/site/poller tables.
 *
 * @param int                  $user_id Effective Cacti user id.
 * @param array<string, mixed> $filters Optional keys: site_id, poller_id, status, enabled_only, host_ids, limit, offset.
 *
 * @return array{user_id:int, sql:string, params:array<int, int|string>}
 */
function cacti_device_dataset_query(int $user_id, array $filters = []): array {
	return Cacti\Plugin\PluginApi::deviceDatasetQuery($user_id, $filters);
}

/**
 * Validates and builds an argv-only command descriptor for shell-free plugin
 * execution (rejecting empty binaries, non-scalars, or NUL bytes).
 *
 * @param string            $binary Executable path.
 * @param array<int, mixed> $args   Literal argument vector.
 *
 * @return array{ok:bool, binary:string, args:array<int, string>, error:string}
 */
function cacti_plugin_process_command(string $binary, array $args = []): array {
	return Cacti\Plugin\PluginApi::processCommand($binary, $args);
}

/**
 * Safely checks/reconnects the main Cacti database connection without exposing
 * plugins to db_check_reconnect()'s pass-by-reference parameter.
 */
function cacti_db_reconnect(bool $log = true): bool {
	return Cacti\Plugin\PluginApi::dbReconnect($log);
}

/**
 * Evaluates a sql_save() return value using Cacti's strict false-vs-id contract.
 */
function cacti_sql_save_ok(mixed $result): bool {
	return Cacti\Plugin\PluginApi::sqlSaveOk($result);
}

/**
 * Returns canonical Cacti UI CSS custom properties so plugins can theme
 * cleanly without maintaining per-theme stylesheets.
 *
 * @return array<string, string>
 */
function cacti_theme_tokens(): array {
	return Cacti\Plugin\PluginApi::themeTokens();
}

/**
 * Renders an escaped Cacti device/plugin status pill.
 */
function cacti_status_pill(string $label, string $state = 'unknown', string $title = ''): string {
	return Cacti\Plugin\PluginApi::statusPill($label, $state, $title);
}

/**
 * Registers or returns plugin-owned query resource directories so plugins do
 * not need to copy XML files into core's resource/ tree.
 *
 * @return array<string, string>
 */
function cacti_registered_query_dirs(?string $plugin = null, ?string $dir = null, bool $reset = false): array {
	return Cacti\Plugin\PluginApi::registeredQueryDirs($plugin, $dir, $reset);
}

/**
 * Registers a plugin-owned query directory.
 */
function cacti_register_query_dir(string $plugin, string $dir): bool {
	return Cacti\Plugin\PluginApi::registerQueryDir($plugin, $dir);
}

/**
 * Internal storage for the inter-plugin event bus.
 *
 * @return array<string, array<int, callable>>
 */
function cacti_plugin_event_bus(?string $event = null, ?callable $listener = null, bool $reset = false): array {
	return Cacti\Plugin\PluginApi::eventBus($event, $listener, $reset);
}

/**
 * Subscribes a listener callback to a named inter-plugin event.
 */
function cacti_plugin_event_subscribe(string $event, callable $listener): void {
	Cacti\Plugin\PluginApi::subscribe($event, $listener);
}

/**
 * Emits a named inter-plugin event and collects listener return values.
 *
 * @param array<string, mixed> $payload
 *
 * @return array<int, mixed>
 */
function cacti_plugin_event_emit(string $event, array $payload = []): array {
	return Cacti\Plugin\PluginApi::emit($event, $payload);
}

/**
 * Clears all inter-plugin event listeners (intended for tests).
 */
function cacti_plugin_event_reset(): void {
	Cacti\Plugin\PluginApi::resetEvents();
}
