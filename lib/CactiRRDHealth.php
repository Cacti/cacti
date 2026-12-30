<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

use Cacti\Clock\Clock;

require_once __DIR__ . '/CactiRRD.php';
require_once __DIR__ . '/CactiHealth.php';

/**
 * Read a bounded sample from one local data source without flushing pending writes.
 *
 * @phpstan-type Series array{reason: string, last_known: ?int, value: ?float, known: int, coverage: ?float}
 * @phpstan-type Finding array{component: string, key: string, field: string}
 * @phpstan-type Report array{local_data_id: int, observed_at: int, reason: string, pending: ?bool, last_update: ?int, update_status: string, interval: ?int, start: ?int, end: int, step: ?int, expected: ?int, observed: int, series: array<string, Series>, findings: list<Finding>}
 */
final class CactiRRDHealth {
	private const MAX_SERIES   = 32;
	private const MAX_ARCHIVES = 128;

	/**
	 * Contribute one file to an enabled plugin's health_checks hook. Recheck visibility
	 * during registration, including when a viewer reads a collector-owned snapshot.
	 * Never run RRDtool while building the registry.
	 *
	 * @param CactiHealth $registry      Registry supplied by the hook.
	 * @param string      $plugin        Installed plugin directory.
	 * @param int         $local_data_id Source ID on this collector.
	 *
	 * @return bool False for denied, absent, duplicate or invalid registrations.
	 */
	public static function register(CactiHealth $registry, string $plugin, int $local_data_id): bool {
		if ($local_data_id < 1 || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $plugin) || $plugin === 'core') {
			return false;
		}

		$source = db_fetch_row_prepared('SELECT dl.host_id, h.poller_id
			FROM data_local AS dl LEFT JOIN host AS h ON h.id = dl.host_id
			WHERE dl.id = ?', [$local_data_id], false);

		if (!is_array($source) || !$source || ($source['host_id'] && !$source['poller_id']) ||
			(POLLER_ID > 1 && (int) $source['poller_id'] !== POLLER_ID)) {
			return false;
		}

		$user = CactiRRD::sessionUser();

		if ($user !== null && ($user < 1 || ($source['host_id'] && !is_device_allowed((int) $source['host_id'], $user)))) {
			return false;
		}

		return $registry->register($plugin . '.rrd_' . $local_data_id,
			static fn (): string => self::inspect($local_data_id, null)['reason'], [
				'observed'                 => ['healthy', __('OK')],
				'zero'                     => ['healthy', __('OK')],
				'unknown'                  => ['unknown', __('Unknown')],
				'stale'                    => ['warning', __('Warning'), __('Poller Stats')],
				'missing_file'             => ['critical', __('Missing')],
				'missing_series'           => ['critical', __('Missing')],
				'structure_mismatch'       => ['critical', __('Failed')],
				'pending_writes'           => ['unknown', __('Unknown')],
				'pending_unknown'          => ['unknown', __('Unknown')],
				'non_flushing_unavailable' => ['skipped', __('Not Applicable')],
				'wrong_collector'          => ['skipped', __('Not Applicable')],
				'not_found'                => ['unknown', __('Missing')],
				'definition_unavailable'   => ['unknown', __('Missing')],
				'access_denied'            => ['skipped', __('Not Applicable')],
				'limit_exceeded'           => ['skipped', __('Not Applicable')],
				'clock_skew'               => ['unknown', __('Time')],
				'read_failed'              => ['unknown', __('Failed')],
			]);
	}

	/**
	 * Inspect the file as visible to this user and collector. Only the scheduled
	 * CactiHealth worker should run this during a support snapshot refresh.
	 *
	 * @param int          $local_data_id Local source ID, never a file path.
	 * @param ?int         $user_id       Viewer or report owner, null only for a collector CLI job.
	 * @param list<string> $names         Select named series, or all if empty.
	 * @param int          $intervals     Look back 2 to 120 polling intervals.
	 *
	 * @return Report An error reason or a snapshot with per-series coverage.
	 *                Unknown and missing values never count as known zeros.
	 */
	public static function inspect(int $local_data_id, ?int $user_id, array $names = [], int $intervals = 12): array {
		$now    = Clock::get()->now()->getTimestamp();
		$report = [
			'local_data_id' => $local_data_id, 'observed_at' => $now, 'reason' => 'invalid_request',
			'pending'       => null, 'last_update' => null, 'update_status' => 'unknown', 'interval' => null,
			'start'         => null, 'end' => $now, 'step' => null, 'expected' => null, 'observed' => 0,
			'series'        => [], 'findings' => [],
		];

		if ($local_data_id < 1 || $intervals < 2 || $intervals > 120 || count($names) > self::MAX_SERIES || !array_is_list($names)) {
			return $report;
		}

		foreach ($names as $name) {
			if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_-]{1,19}$/D', $name)) {
				return $report;
			}
		}

		$session = CactiRRD::sessionUser();

		if ($session !== null && $session !== $user_id) {
			$report['reason'] = 'access_denied';

			return $report;
		}

		try {
			$info = CactiRRD::info($local_data_id, $user_id, flush: false);

			if ($info->error !== null) {
				$report['reason'] = $info->error;

				return $report;
			}

			$report['last_update'] = $info->last_update;

			if (count($info->ds) > self::MAX_SERIES || count($info->rra) > self::MAX_ARCHIVES) {
				$report['reason'] = 'limit_exceeded';

				return $report;
			}

			$definition = rrdtool_function_info_from_ds($local_data_id);

			if (empty($definition['ds']) || empty($definition['rra']) || $definition['step'] < 1) {
				$report['reason'] = 'definition_unavailable';

				return $report;
			}

			if (count($definition['ds']) > self::MAX_SERIES || count($definition['rra']) > self::MAX_ARCHIVES) {
				$report['reason'] = 'limit_exceeded';

				return $report;
			}

			$report['findings']      = self::findings($info, $definition);
			$interval                = max((int) read_config_option('poller_interval'), (int) $definition['step']);
			$report['interval']      = $interval;
			$report['start']         = $now - $intervals * $interval;
			$report['update_status'] = $info->last_update > $now ? 'clock_skew'
				: ($now - $info->last_update >= 2 * $interval ? 'stale' : 'current');

			// The active Boost table cannot rule out in-flight or rotated batches.
			$report['pending'] = false;

			if (read_config_option('boost_rrd_update_enable') === 'on' || read_config_option('boost_rrd_update_system_enable') === 'on') {
				$report['pending'] = db_fetch_cell_prepared('SELECT 1 FROM poller_output_boost
					WHERE local_data_id = ? LIMIT 1', [$local_data_id], '', false) ? true : null;
			}

			$data = CactiRRD::fetch($local_data_id, $user_id, $report['start'], $now, (int) $info->step, flush: false);

			if ($data->error !== null) {
				$report['reason'] = $data->error;

				return $report;
			}

			$report['observed'] = $data->observed;
			$report['expected'] = $data->expected;
			$report['step']     = $data->step;
			$priority           = ['zero', 'observed', 'unknown', 'stale', 'missing_series'];
			$severity           = 0;

			foreach ($names ?: array_keys($info->ds) as $name) {
				$sample                  = self::sample($data, (string) $name, $now, $interval, (int) $info->last_update);
				$report['series'][$name] = $sample;
				$severity                = max($severity, array_search($sample['reason'], $priority, true));
			}

			$report['reason'] = $priority[$severity];

			if ($report['findings']) {
				$report['reason'] = 'structure_mismatch';
			} elseif ($report['update_status'] === 'clock_skew') {
				$report['reason'] = 'clock_skew';
			} elseif ($report['pending'] !== false) {
				$report['reason'] = $report['pending'] ? 'pending_writes' : 'pending_unknown';
			} elseif ($report['update_status'] === 'stale') {
				$report['reason'] = 'stale';
			}
		} catch (Throwable) {
			$report['reason'] = 'read_failed';
		}

		return $report;
	}

	/**
	 * RRDtool returns a row for each step that has begun, but fills it only at the next
	 * update. Until that update is due, a row after the last one is pending, not unknown.
	 *
	 * @return Series The most recent known endpoint in this window only.
	 */
	private static function sample(CactiRRDFetchResult $data, string $name, int $now, int $interval, int $updated): array {
		$values = $data->series[$name] ?? null;
		$latest = null;
		$last   = null;
		$value  = null;
		$known  = 0;
		$due    = $now - $updated >= $interval;

		foreach ($values ?? [] as $at => $reading) {
			if ($due || $at <= $updated) {
				$latest = $at;
			}

			if ($reading !== null && is_finite($reading)) {
				// a known row after $updated was written since the last update was read
				$latest = $at;
				$last   = $at;
				$value  = $reading;
				$known++;
			}
		}

		if ($last === null) {
			$reason = $values === null ? 'missing_series' : 'unknown';
		} elseif ($now - $last >= 2 * $interval) {
			$reason = 'stale';
		} elseif ($last !== $latest) {
			$reason = 'unknown';
		} else {
			$reason = $value === 0.0 ? 'zero' : 'observed';
		}

		return ['reason' => $reason, 'last_known' => $last, 'value' => $value, 'known' => $known,
			'coverage'      => $data->expected ? (float) $known / $data->expected : null];
	}

	/**
	 * Pass a copy to the legacy comparison. Discard all advice and file paths.
	 *
	 * @param array<string, mixed> $definition Cacti's configured definition.
	 *
	 * @return list<Finding> Stable components, names or indices and changed fields.
	 */
	private static function findings(CactiRRDInfoResult $info, array $definition): array {
		$file     = ['step' => $info->step, 'ds' => $info->ds, 'rra' => $info->rra, 'filename' => ''];
		$diff     = rrdtool_compare_definitions($info->local_data_id, $file, $definition, false);
		$findings = [];

		if (isset($diff['step'])) {
			$findings[] = ['component' => 'file', 'key' => '', 'field' => 'step'];
		}

		foreach (['ds', 'rra'] as $component) {
			foreach ($diff[$component] ?? [] as $key => $fields) {
				foreach (array_keys($fields) as $field) {
					if ($field === 'error' && $component === 'ds') {
						$field = isset($info->ds[$key]) ? 'unexpected' : 'missing';
					}

					$findings[] = ['component' => $component, 'key' => (string) $key, 'field' => (string) $field];
				}
			}
		}

		return $findings;
	}
}
