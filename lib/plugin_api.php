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

/*
 * Helpers for plugins that would otherwise copy core internals. Each helper
 * is a plain cacti_ function (docs/adr/0006-php-api-conventions.md). Inter-
 * plugin events belong to core's PSR-14 event dispatcher, not to this file.
 */

/**
 * Returns the capability map supported by this Cacti core version so plugins
 * can negotiate features without ad-hoc function_exists() probing.
 *
 * @return array<string, bool>
 */
function cacti_plugin_capabilities() : array {
	return [
		'device_dataset'     => true,
		'stream_data_input'  => defined('DATA_INPUT_TYPE_STREAM'),
		'csp_nonce'          => class_exists('CactiSecureHeaders', false),
		'raise_message_html' => function_exists('raise_message_html'),
	];
}

/**
 * Checks whether Cacti core supports a named plugin capability.
 */
function cacti_supports(string $capability) : bool {
	return !empty(cacti_plugin_capabilities()[$capability]);
}

/**
 * Lists the Devices a user may see, with optional filters.
 *
 * The permission check is done here: rows come from get_allowed_devices(),
 * so the user's Device, Graph and Graph Template policies and the graph
 * permission method apply as on the Devices page. The user is never read
 * from the session; a $user_id below 1 or an unknown user returns [].
 *
 * Known limitation: get_allowed_devices() applies the hide_disabled user
 * setting through read_user_setting(), which reads the signed-in user's
 * cached settings, so that user's preference can hide disabled Devices.
 *
 * @param int                  $user_id The Cacti user the list is for.
 * @param array<string, mixed> $filters Optional keys: site_id, poller_id, status,
 *                                      enabled_only, host_ids, limit (1-5000,
 *                                      default 500), offset.
 *
 * @return list<array{id: int, description: string, hostname: string, site_id: int,
 *                    poller_id: int, status: int, disabled: string}>
 */
function cacti_device_dataset(int $user_id, array $filters = []) : array {
	if ($user_id < 1) {
		return [];
	}

	$where  = [];
	$params = [];

	if (isset($filters['host_ids']) && is_array($filters['host_ids'])) {
		$ids = array_values(array_filter(array_map('intval', $filters['host_ids']), static fn (int $id) : bool => $id > 0));

		if ($ids === []) {
			return [];
		}

		$where[] = 'h.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
		array_push($params, ...$ids);
	}

	if (isset($filters['site_id']) && is_numeric($filters['site_id']) && (int) $filters['site_id'] >= 0) {
		$where[]  = 'h.site_id = ?';
		$params[] = (int) $filters['site_id'];
	}

	if (isset($filters['poller_id']) && is_numeric($filters['poller_id']) && (int) $filters['poller_id'] > 0) {
		$where[]  = 'h.poller_id = ?';
		$params[] = (int) $filters['poller_id'];
	}

	if (isset($filters['status']) && is_numeric($filters['status'])) {
		$where[]  = 'h.status = ?';
		$params[] = (int) $filters['status'];
	}

	if (!empty($filters['enabled_only'])) {
		$where[] = "h.disabled = ''";
	}

	$limit  = max(1, min(5000, (int) ($filters['limit'] ?? 500)));
	$offset = max(0, (int) ($filters['offset'] ?? 0));

	// -1 skips the row count, which the caller does not need. The id breaks
	// ties between equal descriptions, so pages neither repeat nor skip rows.
	$total_rows = -1;
	$rows       = get_allowed_devices(implode(' AND ', $where), 'description, id', $limit . ' OFFSET ' . $offset, $total_rows, $user_id, 0, $params);

	return array_values(array_map(static fn (array $row) : array => [
		'id'          => (int) $row['id'],
		'description' => (string) $row['description'],
		'hostname'    => (string) $row['hostname'],
		'site_id'     => (int) $row['site_id'],
		'poller_id'   => (int) $row['poller_id'],
		'status'      => (int) $row['status'],
		'disabled'    => (string) $row['disabled'],
	], $rows));
}

/**
 * Safely checks/reconnects the main Cacti database connection without exposing
 * plugins to db_check_reconnect()'s pass-by-reference parameter.
 */
function cacti_db_reconnect(bool $log = true) : bool {
	$conn = false;

	return db_check_reconnect($conn, $log);
}

/**
 * Tells whether a sql_save() call succeeded. sql_save() returns false on
 * failure and otherwise the row's key, which is a string for a table
 * without an auto-increment column.
 */
function cacti_sql_save_ok(mixed $result) : bool {
	return $result !== false;
}

/**
 * Renders an escaped Cacti device/plugin status pill.
 */
function cacti_status_pill(string $label, string $state = 'unknown', string $title = '') : string {
	$allowed = [
		'up'         => 'deviceUp',
		'down'       => 'deviceDown',
		'recovering' => 'deviceRecovering',
		'disabled'   => 'deviceDisabled',
		'error'      => 'deviceError',
		'unknown'    => 'deviceUnknown',
	];

	$cls      = $allowed[$state] ?? 'deviceUnknown';
	$escLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
	$escTitle = $title !== '' ? ' title=\'' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '\'' : '';

	return '<span class=\'deviceStatus ' . $cls . '\'' . $escTitle . '>' . $escLabel . '</span>';
}
