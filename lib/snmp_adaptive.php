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
 * Apply adaptive SNMP bulk_walk_size and snmp_timeout tuning to a host row.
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
	int $consecutiveSuccesses = 0, array $bounds = [], mixed $dbConn = false) : array {
	$host = db_fetch_row_prepared(
		'SELECT id, bulk_walk_size, snmp_timeout FROM host WHERE id = ?',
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

	if ($rec['changed']) {
		db_execute_prepared(
			'UPDATE host SET bulk_walk_size = ?, snmp_timeout = ? WHERE id = ?',
			[$rec['bulk_walk_size'], $rec['snmp_timeout'], $hostId],
			false,
			$dbConn
		);
	}

	return $rec;
}
