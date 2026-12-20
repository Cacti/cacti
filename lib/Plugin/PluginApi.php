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

declare(strict_types = 1);

namespace Cacti\Plugin;

use Stringable;

/**
 * Namespaced core APIs for decoupled Cacti plugins.
 */
final class PluginApi {
	/**
	 * Returns the capability map supported by this Cacti core version so plugins
	 * can negotiate features without ad-hoc function_exists() probing.
	 *
	 * @return array<string, bool>
	 */
	public static function capabilities() : array {
		return [
			'device_dataset'     => true,
			'safe_process'       => true,
			'schema_helpers'     => true,
			'theme_tokens'       => true,
			'template_registry'  => true,
			'event_bus'          => true,
			'stream_data_input'  => defined('DATA_INPUT_TYPE_STREAM'),
			'csp_nonce'          => class_exists('CactiSecureHeaders', false),
			'raise_message_html' => function_exists('raise_message_html'),
		];
	}

	/**
	 * Checks whether Cacti core supports a named plugin capability.
	 */
	public static function supports(string $capability) : bool {
		$caps = self::capabilities();

		return !empty($caps[$capability]);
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
	public static function deviceDatasetQuery(int $user_id, array $filters = []) : array {
		$where  = ["h.deleted = ''"];
		$params = [];

		if (isset($filters['host_ids']) && is_array($filters['host_ids'])) {
			$ids = array_values(array_filter(array_map('intval', $filters['host_ids']), static fn (int $id) : bool => $id > 0));

			if ($ids === []) {
				$where[] = '1 = 0';
			} else {
				$where[] = 'h.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
				array_push($params, ...$ids);
			}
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

		$sql = 'SELECT h.id, h.description, h.hostname, h.site_id, h.poller_id, h.status, h.disabled '
			. 'FROM host AS h WHERE ' . implode(' AND ', $where)
			. ' ORDER BY h.description ASC LIMIT ' . $limit . ' OFFSET ' . $offset;

		return [
			'user_id' => $user_id,
			'sql'     => $sql,
			'params'  => $params,
		];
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
	public static function processCommand(string $binary, array $args = []) : array {
		if ($binary === '' || str_contains($binary, "\0")) {
			return ['ok' => false, 'binary' => '', 'args' => [], 'error' => 'invalid_binary'];
		}

		$clean = [];

		foreach ($args as $arg) {
			if (!is_scalar($arg) && !($arg instanceof Stringable)) {
				return ['ok' => false, 'binary' => '', 'args' => [], 'error' => 'invalid_argument'];
			}

			$s = (string) $arg;

			if (str_contains($s, "\0")) {
				return ['ok' => false, 'binary' => '', 'args' => [], 'error' => 'invalid_argument'];
			}

			$clean[] = $s;
		}

		return [
			'ok'     => true,
			'binary' => $binary,
			'args'   => $clean,
			'error'  => '',
		];
	}

	/**
	 * Safely checks/reconnects the main Cacti database connection without exposing
	 * plugins to db_check_reconnect()'s pass-by-reference parameter.
	 */
	public static function dbReconnect(bool $log = true) : bool {
		if (!function_exists('db_check_reconnect')) {
			return false;
		}

		$conn = false;

		return (bool) db_check_reconnect($conn, $log);
	}

	/**
	 * Evaluates a sql_save() return value using Cacti's strict false-vs-id contract.
	 */
	public static function sqlSaveOk(mixed $result) : bool {
		return $result !== false && $result !== null && is_numeric($result) && (int) $result >= 0;
	}

	/**
	 * Returns canonical Cacti UI CSS custom properties so plugins can theme
	 * cleanly without maintaining per-theme stylesheets.
	 *
	 * @return array<string, string>
	 */
	public static function themeTokens() : array {
		return [
			'up'         => 'var(--cc-status-up, #198754)',
			'down'       => 'var(--cc-status-down, #dc3545)',
			'recovering' => 'var(--cc-status-recovering, #fd7e14)',
			'disabled'   => 'var(--cc-status-disabled, #6c757d)',
			'warning'    => 'var(--cc-status-warning, #ffc107)',
			'surface'    => 'var(--cc-surface, #ffffff)',
			'text'       => 'var(--cc-text, #212529)',
		];
	}

	/**
	 * Renders an escaped Cacti device/plugin status pill.
	 */
	public static function statusPill(string $label, string $state = 'unknown', string $title = '') : string {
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

	/**
	 * Registers or returns plugin-owned query resource directories so plugins do
	 * not need to copy XML files into core's resource/ tree.
	 *
	 * @return array<string, string>
	 */
	public static function registeredQueryDirs(?string $plugin = null, ?string $dir = null, bool $reset = false) : array {
		static $dirs = [];

		if ($reset) {
			$dirs = [];

			return $dirs;
		}

		if ($plugin !== null && $dir !== null && $plugin !== '' && $dir !== '' && !str_contains($dir, "\0") && is_dir($dir)) {
			$trimmed       = rtrim($dir, '/');
			$dirs[$plugin] = $trimmed === '' ? '/' : $trimmed;
		}

		return $dirs;
	}

	/**
	 * Registers a plugin-owned query directory.
	 */
	public static function registerQueryDir(string $plugin, string $dir) : bool {
		if ($plugin === '' || $dir === '' || str_contains($dir, "\0") || !is_dir($dir)) {
			return false;
		}

		self::registeredQueryDirs($plugin, $dir);

		return true;
	}

	/**
	 * Internal storage for the inter-plugin event bus.
	 *
	 * @return array<string, array<int, callable>>
	 */
	public static function eventBus(?string $event = null, ?callable $listener = null, bool $reset = false) : array {
		static $listeners = [];

		if ($reset) {
			$listeners = [];

			return $listeners;
		}

		if ($event !== null && $listener !== null && $event !== '') {
			$listeners[$event][] = $listener;
		}

		return $listeners;
	}

	/**
	 * Subscribes a listener callback to a named inter-plugin event.
	 */
	public static function subscribe(string $event, callable $listener) : void {
		self::eventBus($event, $listener);
	}

	/**
	 * Emits a named inter-plugin event and collects listener return values.
	 *
	 * @param array<string, mixed> $payload
	 *
	 * @return array<int, mixed>
	 */
	public static function emit(string $event, array $payload = []) : array {
		$bus     = self::eventBus();
		$results = [];

		foreach ($bus[$event] ?? [] as $listener) {
			$results[] = $listener($payload, $event);
		}

		return $results;
	}

	/**
	 * Clears all inter-plugin event listeners (intended for tests).
	 */
	public static function resetEvents() : void {
		self::eventBus(null, null, true);
	}
}
