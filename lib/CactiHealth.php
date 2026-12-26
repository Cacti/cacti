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
 */

use Cacti\Cache\SharedCache;
use Cacti\Clock\Clock;
use Cacti\Lock\Backend\FileBackend;
use Cacti\Lock\Locker;
use Cacti\Lock\TakeOutcome;

require_once __DIR__ . '/cache.php';

/**
 * Read-only diagnostics for the current collector. A check returns a reason
 * from its catalog. Only the code and timing cross the worker boundary.
 *
 * @phpstan-type Label array{string, string, 2?: string}
 * @phpstan-type Result array{id: string, owner: string, scope: string, poller_id: int, status: string, reason: string, observed_at: ?int, duration_ms: ?int, stale: bool, summary: string, next_step: ?string}
 */
final class CactiHealth {
	/** The lock directory under the cache path, apart from cache/locks so a refresh run as another user cannot claim the poller's run lock directory. */
	public const string LOCK_DIRECTORY = 'health';

	private const LIMIT = 16;

	/** @var array<string, array{probe: callable(int): string, labels: array<string, Label>, ttl: int}> */
	private array $checks = [];

	private bool $core = true;

	private function __construct() {
		$this->register('core.poller', self::poller(...), [
			'current'     => ['healthy', __('Running')],
			'late'        => ['warning', __('Warning'), __('Poller Stats')],
			'missed'      => ['critical', __('Failed'), __('Poller Stats')],
			'no_run'      => ['unknown', __('Never')],
			'clock_skew'  => ['unknown', __('Time')],
		]);

		$this->register('core.queue', self::queue(...), [
			'operational'  => ['healthy', __('OK')],
			'dead_letters' => ['critical', __('Failed'), __('Queue')],
			'unsupported'  => ['skipped', __('Not Applicable')],
		]);
		$this->core = false;
	}

	/**
	 * Build a fresh registry for Technical Support users or the local CLI.
	 * Plugins add definitions only. Loading this registry never invokes probes.
	 *
	 * @throws RuntimeException When the current user lacks Technical Support access.
	 */
	public static function registry(): self {
		self::authorize();
		$registry = new self();

		try {
			api_plugin_hook_function('health_checks', $registry);
		} catch (Throwable) {
			// A registration failure must leave the core checks available.
		}

		// A long-running caller can have a cached hook list after a plugin is disabled.
		$plugins = [];

		foreach (array_keys($registry->checks) as $id) {
			$owner = explode('.', $id)[0];

			if ($owner !== 'core') {
				$plugins[$owner] = true;
			}
		}

		if ($plugins) {
			$marks   = implode(',', array_fill(0, count($plugins), '?'));
			$enabled = db_fetch_assoc_prepared("SELECT directory FROM plugin_config
				WHERE status = 1 AND directory IN ($marks)", array_keys($plugins), false);
			$owners  = is_array($enabled) ? array_column($enabled, 'directory') : [];

			foreach (array_keys($registry->checks) as $id) {
				$owner = explode('.', $id)[0];

				if ($owner !== 'core' && !in_array($owner, $owners, true)) {
					unset($registry->checks[$id]);
				}
			}
		}

		return $registry;
	}

	private static function authorize(): void {
		if ((!CACTI_CLI || isset($_SESSION[SESS_USER_ID])) && !is_realm_allowed(15)) {
			throw new RuntimeException('FORBIDDEN');
		}
	}

	/**
	 * Register a collector check, keeping the first definition on collision.
	 *
	 * @param string               $id     Plugin directory and check name separated by a dot.
	 * @param callable(int):string $probe  Receives the local collector ID and returns a declared reason.
	 * @param array<string, Label> $labels Reason to status, localized summary and optional next step.
	 * @param int                  $ttl    Observation lifetime in seconds, 1 to 86400.
	 *
	 * @return bool False for invalid, duplicate or excess definitions.
	 */
	public function register(string $id, callable $probe, array $labels, int $ttl = 600): bool {
		if (isset($this->checks[$id]) || (!$this->core && str_starts_with($id, 'core.')) || count($this->checks) >= self::LIMIT ||
			!preg_match('/^[a-z][a-z0-9_]{0,31}\.[a-z][a-z0-9_]{0,47}$/D', $id) ||
			$ttl < 1 || $ttl > 86400 || !$labels || count($labels) > 32) {
			return false;
		}

		foreach ($labels as $code => $label) {
			if (isset(self::failures()[$code]) || !preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $code) || !self::validLabel($label)) {
				return false;
			}
		}

		$this->checks[$id] = ['probe' => $probe, 'labels' => $labels, 'ttl' => $ttl];

		return true;
	}

	private static function validLabel(mixed $label): bool {
		return is_array($label) && array_is_list($label) && count($label) <= 3 &&
			in_array($label[0] ?? null, ['healthy', 'warning', 'critical', 'skipped', 'unknown'], true) &&
			self::validText($label[1] ?? null) && (count($label) === 2 || self::validText($label[2]));
	}

	private static function validText(mixed $text): bool {
		return is_string($text) && $text !== '' && strlen($text) <= 512 && preg_match('//u', $text) === 1;
	}

	/** @return array<string, Label> Localized transport and observation failures. */
	private static function failures(): array {
		return [
			'not_observed' => ['unknown', __('Never')],
			'timeout'      => ['unknown', __('Timeout')],
			'unavailable'  => ['unknown', __('Unavailable')],
			'budget'       => ['skipped', __('[Skipped]')],
		];
	}

	private static function cache(): SharedCache {
		return new SharedCache('health_' . POLLER_ID, ['cache_dir' => CACTI_PATH_CACHE, 'backends' => ['file']]);
	}

	/**
	 * Read the most recent observations. Never enqueue work or refresh data.
	 *
	 * @return list<Result> One entry per registered check, in registration order.
	 *
	 * @throws RuntimeException For a user without Technical Support access.
	 */
	public function results(): array {
		self::authorize();
		$snapshot = self::cache()->fetch();
		$now      = Clock::get()->now()->getTimestamp();
		$results  = [];

		foreach ($this->checks as $id => $check) {
			$reading = $snapshot[$id] ?? null;
			$labels  = self::failures() + $check['labels'];

			if (!is_array($reading) || !is_string($reading['reason'] ?? null) || !isset($labels[$reading['reason']]) ||
				!is_int($reading['observed_at'] ?? null) || !is_int($reading['duration_ms'] ?? null)) {
				$reading = ['reason' => 'not_observed', 'observed_at' => null, 'duration_ms' => null];
			}

			$at        = $reading['observed_at'];
			$label     = $labels[$reading['reason']];
			$results[] = [
				'id'          => $id,
				'owner'       => explode('.', $id)[0],
				'scope'       => 'collector',
				'poller_id'   => (int) POLLER_ID,
				'status'      => $label[0],
				'reason'      => $reading['reason'],
				'observed_at' => $at,
				'duration_ms' => $reading['duration_ms'],
				'stale'       => $at !== null && ($at > $now || $now - $at >= $check['ttl']),
				'summary'     => $label[1],
				'next_step'   => $label[2] ?? null,
			];
		}

		return $results;
	}

	/**
	 * Collect fresh observations from a scheduled CLI task. One writer per collector.
	 *
	 * @return bool False if another refresh owns the lock or the cache cannot be shared.
	 *
	 * @throws RuntimeException Outside a sessionless CLI, or if the lock is unavailable.
	 */
	public function refresh(): bool {
		self::requireCli();

		require_once __DIR__ . '/CactiHealthRunner.php';

		$lock = (new Locker(new FileBackend(CACTI_PATH_CACHE . '/' . self::LOCK_DIRECTORY)))->lock('health_' . POLLER_ID, null);

		if ($lock->take() !== TakeOutcome::Taken) {
			return false;
		}

		try {
			$readings = CactiHealthRunner::collect(array_keys($this->checks));

			return self::cache()->store($readings);
		} finally {
			$lock->release();
		}
	}

	/** @internal Only for the supervised CLI worker. */
	public function probe(string $id): string {
		self::requireCli();

		try {
			$check = $this->checks[$id] ?? null;

			if ($check !== null) {
				$code = $check['probe']((int) POLLER_ID);

				if (isset($check['labels'][$code])) {
					return $code;
				}
			}
		} catch (Throwable) {
			// Never copy a driver message, configuration or exception into a report.
		}

		return 'unavailable';
	}

	private static function requireCli(): void {
		if (!CACTI_CLI || isset($_SESSION[SESS_USER_ID])) {
			throw new RuntimeException('FORBIDDEN');
		}
	}

	private static function poller(int $collector): string {
		$last     = (int) read_config_option('poller_lastrun_' . $collector, true);
		$interval = (int) read_config_option('poller_interval', true) ?: 300;
		$age      = Clock::get()->now()->getTimestamp() - $last;

		return match (true) {
			$last <= 0             => 'no_run',
			$age < 0               => 'clock_skew',
			$age >= 3 * $interval  => 'missed',
			$age >= 2 * $interval  => 'late',
			default                => 'current',
		};
	}

	private static function queue(): string {
		require_once __DIR__ . '/api_queue.php';

		$transport = api_queue_transport('default');

		if (!$transport instanceof CactiQueueAdminTransportInterface) {
			return 'unsupported';
		}

		$health = $transport->health();

		if (!is_array($health['counts'] ?? null)) {
			return 'unavailable';
		}

		foreach ($health['counts'] as $count) {
			if (!is_int($count) || $count < 0) {
				return 'unavailable';
			}
		}

		return ($health['counts']['dead'] ?? 0) > 0 ? 'dead_letters' : 'operational';
	}
}
