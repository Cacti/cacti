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
 * Collect per-poller latency, host status, and queue depth metrics.
 *
 * poller_output and the boost tables are local to the database read here,
 * so their depth is reported against the poller that owns that database:
 * $queuePollerId, or POLLER_ID, the poller this process runs as. The boost
 * depth is the InnoDB table-statistics estimate, which avoids scanning a
 * large boost table on every scrape.
 *
 * A collector holds only copies of the poller and host tables, so a caller
 * there passes the main database as $dbConn and its own as $queueConn, which
 * is $dbConn when it is null.
 *
 * @throws RuntimeException when a table cannot be read or $pollerId does not
 *                          exist, so a failure is not reported as a zero
 *
 * @return array<int, array{
 *   poller_id: int,
 *   name: string,
 *   disabled: bool,
 *   status: int,
 *   total_time: float,
 *   avg_time: float,
 *   max_time: float,
 *   total_polls: int,
 *   hosts_total: int,
 *   hosts_down: int,
 *   output_queue_rows: int,
 *   boost_queue_rows: int
 * }>
 */
function poller_metrics_collect(int $pollerId = 0, mixed $dbConn = false, ?int $queuePollerId = null, mixed $queueConn = null) : array {
	$queuePollerId ??= defined('POLLER_ID') ? (int) POLLER_ID : 1;
	$queueConn ??= $dbConn;

	$params = [];
	$where  = '';

	if ($pollerId > 0) {
		$where    = 'WHERE id = ?';
		$params[] = $pollerId;
	}

	$pollers = db_fetch_assoc_prepared(
		"SELECT id, name, disabled, status, total_time, avg_time, max_time, total_polls
		 FROM poller
		 {$where}
		 ORDER BY id ASC",
		$params,
		false,
		$dbConn
	);

	if (!is_array($pollers)) {
		throw new RuntimeException('The poller table could not be read.');
	}

	if ($pollerId > 0 && $pollers === []) {
		throw new RuntimeException(sprintf('Poller %d does not exist.', $pollerId));
	}

	$hostCounts = [];
	$hostRows   = db_fetch_assoc(
		"SELECT poller_id, COUNT(*) AS total_hosts,
		 SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS down_hosts
		 FROM host
		 WHERE disabled = ''
		 AND deleted = ''
		 GROUP BY poller_id",
		false,
		$dbConn
	);

	if (!is_array($hostRows)) {
		throw new RuntimeException('The host table could not be read.');
	}

	foreach ($hostRows as $row) {
		$pid              = (int) ($row['poller_id'] ?? 0);
		$hostCounts[$pid] = [
			'total' => (int) ($row['total_hosts'] ?? 0),
			'down'  => (int) ($row['down_hosts'] ?? 0),
		];
	}

	$outputQueue = db_fetch_cell('SELECT COUNT(*) FROM poller_output', '', false, $queueConn);

	if ($outputQueue === false) {
		throw new RuntimeException('The poller_output table could not be read.');
	}

	// the sum is null, not false, when there is no boost table
	$boostQueue = db_fetch_cell("SELECT SUM(TABLE_ROWS)
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = SCHEMA()
		AND (TABLE_NAME = 'poller_output_boost' OR TABLE_NAME LIKE 'poller_output_boost_arch_%')", '', false, $queueConn);

	if ($boostQueue === false) {
		throw new RuntimeException('The boost table statistics could not be read.');
	}

	$metrics = [];

	foreach ($pollers as $p) {
		$pid       = (int) $p['id'];
		$metrics[] = [
			'poller_id'         => $pid,
			'name'              => (string) ($p['name'] ?? ('poller_' . $pid)),
			'disabled'          => ($p['disabled'] ?? '') === 'on',
			'status'            => (int) ($p['status'] ?? 0),
			'total_time'        => (float) ($p['total_time'] ?? 0.0),
			'avg_time'          => (float) ($p['avg_time'] ?? 0.0),
			'max_time'          => (float) ($p['max_time'] ?? 0.0),
			'total_polls'       => (int) ($p['total_polls'] ?? 0),
			'hosts_total'       => $hostCounts[$pid]['total'] ?? 0,
			'hosts_down'        => $hostCounts[$pid]['down'] ?? 0,
			'output_queue_rows' => $pid === $queuePollerId ? (int) $outputQueue : 0,
			'boost_queue_rows'  => $pid === $queuePollerId ? (int) $boostQueue : 0,
		];
	}

	return $metrics;
}

function poller_metrics_escape_label(string $value) : string {
	return str_replace(['\\', '"', "\n"], ['\\\\', '\"', '\n'], $value);
}

/**
 * Metric families in exposition order: name, type, help, source key, and
 * whether the value is fractional. A counter's family name has no _total
 * suffix; its sample does (OpenMetrics 1.0).
 *
 * @return list<array{0: string, 1: string, 2: string, 3: string, 4: bool}>
 */
function poller_metrics_families() : array {
	return [
		['cacti_poller_total_time_seconds', 'gauge', 'Last poller cycle duration in seconds.', 'total_time', true],
		['cacti_poller_avg_time_seconds', 'gauge', 'Average poller cycle duration in seconds.', 'avg_time', true],
		['cacti_poller_max_time_seconds', 'gauge', 'Longest poller cycle duration in seconds.', 'max_time', true],
		['cacti_poller_status', 'gauge', 'Poller status code from the poller table.', 'status', false],
		['cacti_poller_disabled', 'gauge', 'Whether the poller is disabled (1) or enabled (0).', 'disabled', false],
		['cacti_poller_hosts', 'gauge', 'Enabled hosts assigned to the poller.', 'hosts_total', false],
		['cacti_poller_hosts_down', 'gauge', 'Enabled hosts assigned to the poller that are down.', 'hosts_down', false],
		['cacti_poller_polls', 'counter', 'Completed poller cycles.', 'total_polls', false],
		['cacti_poller_output_queue_rows', 'gauge', 'Pending rows in poller_output.', 'output_queue_rows', false],
		['cacti_poller_boost_queue_rows', 'gauge', 'Estimated pending rows in the boost tables, from table statistics.', 'boost_queue_rows', false],
	];
}

/**
 * Render collected poller metrics in OpenMetrics / Prometheus text exposition format.
 *
 * @param array<int, array<string, mixed>> $metrics
 */
function poller_metrics_render_openmetrics(array $metrics) : string {
	$lines = [];

	foreach (poller_metrics_families() as [$family, $type, $help, $key, $fractional]) {
		$sample  = $type === 'counter' ? $family . '_total' : $family;
		$lines[] = '# TYPE ' . $family . ' ' . $type;
		$lines[] = '# HELP ' . $family . ' ' . $help;

		foreach ($metrics as $m) {
			$labels = sprintf(
				'poller_id="%d",name="%s"',
				(int) ($m['poller_id'] ?? 0),
				poller_metrics_escape_label((string) ($m['name'] ?? ''))
			);

			$value   = $m[$key] ?? 0;
			$lines[] = $fractional
				? sprintf('%s{%s} %.6F', $sample, $labels, (float) $value)
				: sprintf('%s{%s} %d', $sample, $labels, (int) $value);
		}
	}

	$lines[] = '# EOF';

	return implode("\n", $lines) . "\n";
}
