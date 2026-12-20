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

/**
 * Compute adaptive SNMP bulk_walk_size and snmp_timeout adjustments.
 *
 * @param array{
 *   min_bulk?: int,
 *   max_bulk?: int,
 *   min_timeout_ms?: int,
 *   max_timeout_ms?: int,
 *   recover_after?: int
 * } $bounds
 *
 * @return array{bulk_walk_size: int, snmp_timeout: int, changed: bool, reason: string}
 */
function snmp_adaptive_recommend(int $bulkWalkSize, int $timeoutMs, bool $timedOut = false,
	bool $tooBig = false, int $consecutiveSuccesses = 0, array $bounds = []) : array {
	$minBulk      = max(1, (int) ($bounds['min_bulk'] ?? 1));
	$maxBulk      = max($minBulk, (int) ($bounds['max_bulk'] ?? 20));
	$minTimeout   = max(100, (int) ($bounds['min_timeout_ms'] ?? 500));
	$maxTimeout   = max($minTimeout, (int) ($bounds['max_timeout_ms'] ?? 10000));
	$recoverAfter = max(1, (int) ($bounds['recover_after'] ?? 5));

	$currentBulk    = $bulkWalkSize <= 0 ? 10 : $bulkWalkSize;
	$currentTimeout = max($minTimeout, min($maxTimeout, $timeoutMs));
	$newBulk        = max($minBulk, min($maxBulk, $currentBulk));
	$newTimeout     = $currentTimeout;
	$reason         = 'unchanged';

	if ($tooBig) {
		$newBulk = max($minBulk, intdiv($newBulk, 2));
		$reason  = 'too_big_backoff';
	} elseif ($timedOut) {
		$newBulk    = max($minBulk, intdiv($newBulk, 2));
		$newTimeout = min($maxTimeout, (int) round($currentTimeout * 1.5));
		$reason     = 'timeout_backoff';
	} elseif ($consecutiveSuccesses >= $recoverAfter) {
		if ($newBulk < $maxBulk) {
			$newBulk = min($maxBulk, $newBulk + 2);
		}

		if ($newTimeout > $minTimeout) {
			$newTimeout = max($minTimeout, (int) round($newTimeout * 0.85));
		}

		if ($newBulk !== $currentBulk || $newTimeout !== $currentTimeout) {
			$reason = 'healthy_recovery';
		}
	}

	return [
		'bulk_walk_size' => $newBulk,
		'snmp_timeout'   => $newTimeout,
		'changed'        => ($newBulk !== $currentBulk || $newTimeout !== $currentTimeout),
		'reason'         => $reason,
	];
}

/**
 * Apply adaptive SNMP tuning to the main database and the assigned collector.
 * When supplying a separate main database, also pass its remote connection
 * for remote hosts. Never route a custom database through the default pollers.
 *
 * @throws RuntimeException When a write fails or the host has changed.
 *
 * @param array{
 *   min_bulk?: int,
 *   max_bulk?: int,
 *   min_timeout_ms?: int,
 *   max_timeout_ms?: int,
 *   recover_after?: int
 * } $bounds
 *
 * @return array{bulk_walk_size: int, snmp_timeout: int, changed: bool, reason: string}
 */
function snmp_adaptive_apply_host(int $hostId, bool $timedOut = false, bool $tooBig = false,
	int $consecutiveSuccesses = 0, array $bounds = [], mixed $dbConn = false, ?PDO $remoteConn = null) : array {
	$host = db_fetch_row_prepared(
		'SELECT id, poller_id, bulk_walk_size, snmp_timeout FROM host WHERE id = ?',
		[$hostId],
		false,
		$dbConn
	);

	if (!is_array($host) || !isset($host['id'])) {
		throw new InvalidArgumentException(sprintf('Host #%d not found.', $hostId));
	}

	$rec = snmp_adaptive_recommend(
		(int) ($host['bulk_walk_size'] ?? 10),
		(int) ($host['snmp_timeout'] ?? 500),
		$timedOut,
		$tooBig,
		$consecutiveSuccesses,
		$bounds
	);

	if (!$rec['changed']) {
		return $rec;
	}

	$pollerId = (int) $host['poller_id'];
	$targets  = [$dbConn];

	if ($pollerId > 1) {
		if ($remoteConn === null && $dbConn === false && remote_poller_up($pollerId)) {
			$remoteConn = poller_push_to_remote_db_connect($pollerId, true);
		}

		if (!$remoteConn instanceof PDO) {
			throw new RuntimeException(sprintf('Collector #%d unavailable for host #%d.', $pollerId, $hostId));
		}

		$targets[] = $remoteConn;
	}

	$pending = [];

	try {
		foreach ($targets as $target) {
			if (!db_begin_transaction($target)) {
				throw new RuntimeException(sprintf('Cannot start SNMP update for host #%d.', $hostId));
			}

			$pending[] = $target;
			$updated   = db_execute_prepared(
				'UPDATE host SET bulk_walk_size = ?, snmp_timeout = ?
				WHERE id = ? AND poller_id = ? AND (bulk_walk_size = ? OR (bulk_walk_size IS NULL AND ? IS NULL))
				AND snmp_timeout = ?',
				[$rec['bulk_walk_size'], $rec['snmp_timeout'], $hostId, $pollerId, $host['bulk_walk_size'], $host['bulk_walk_size'], $host['snmp_timeout']],
				false,
				$target
			);

			if (!$updated || db_affected_rows($target) !== 1) {
				throw new RuntimeException(sprintf('Cannot update SNMP settings for host #%d.', $hostId));
			}

			// Only change items that inherited the host timeout.
			if ($rec['snmp_timeout'] !== (int) $host['snmp_timeout'] && !db_execute_prepared(
				'UPDATE poller_item SET snmp_timeout = ?
				WHERE host_id = ? AND poller_id = ? AND snmp_timeout = ?',
				[$rec['snmp_timeout'], $hostId, $pollerId, $host['snmp_timeout']],
				false,
				$target
			)) {
				throw new RuntimeException(sprintf('Cannot update poller cache for host #%d.', $hostId));
			}
		}

		// Commit the collector first so its failure still rolls back the primary.
		foreach (array_reverse($pending, true) as $key => $target) {
			if (!db_commit_transaction($target)) {
				throw new RuntimeException(sprintf('Cannot commit SNMP update for host #%d.', $hostId));
			}

			unset($pending[$key]);
		}
	} finally {
		foreach ($pending as $target) {
			db_rollback_transaction($target);
		}
	}

	if ($dbConn === false) {
		require_once __DIR__ . '/api_device.php';

		unset($_SESSION['sess_host_cache_array'][$hostId]);
		api_device_cache_crc_update($pollerId);

		if ($rec['snmp_timeout'] !== (int) $host['snmp_timeout']) {
			require_once __DIR__ . '/utility.php';

			push_out_host($hostId);
		}
	}

	return $rec;
}
