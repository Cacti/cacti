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
function poller_metrics_collect(int $pollerId = 0, mixed $dbConn = false) : array {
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
		return [];
	}

	$hostCounts = [];
	$hostRows   = db_fetch_assoc(
		"SELECT poller_id, COUNT(*) AS total_hosts,
		 SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS down_hosts
		 FROM host
		 WHERE disabled = ''
		 GROUP BY poller_id",
		false,
		$dbConn
	);

	if (is_array($hostRows)) {
		foreach ($hostRows as $row) {
			$pid              = (int) ($row['poller_id'] ?? 0);
			$hostCounts[$pid] = [
				'total' => (int) ($row['total_hosts'] ?? 0),
				'down'  => (int) ($row['down_hosts'] ?? 0),
			];
		}
	}

	$outputQueue = (int) db_fetch_cell('SELECT COUNT(*) FROM poller_output', '', false, $dbConn);
	$boostQueue  = db_table_exists('poller_output_boost', false, $dbConn)
		? (int) db_fetch_cell('SELECT COUNT(*) FROM poller_output_boost', '', false, $dbConn)
		: 0;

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
			'output_queue_rows' => $pid === 1 ? $outputQueue : 0,
			'boost_queue_rows'  => $pid === 1 ? $boostQueue : 0,
		];
	}

	return $metrics;
}

function poller_metrics_escape_label(string $value) : string {
	return str_replace(['\\', '"', "\n"], ['\\\\', '\"', '\n'], $value);
}

/**
 * Render collected poller metrics in OpenMetrics / Prometheus text exposition format.
 *
 * @param array<int, array<string, mixed>> $metrics
 */
function poller_metrics_render_openmetrics(array $metrics) : string {
	$lines = [
		'# HELP cacti_poller_total_time_seconds Last poller cycle duration in seconds.',
		'# TYPE cacti_poller_total_time_seconds gauge',
		'# HELP cacti_poller_avg_time_seconds Average poller cycle duration in seconds.',
		'# TYPE cacti_poller_avg_time_seconds gauge',
		'# HELP cacti_poller_hosts_total Active hosts assigned to the poller.',
		'# TYPE cacti_poller_hosts_total gauge',
		'# HELP cacti_poller_hosts_down Down hosts assigned to the poller.',
		'# TYPE cacti_poller_hosts_down gauge',
		'# HELP cacti_poller_polls_total Total completed poller cycles.',
		'# TYPE cacti_poller_polls_total counter',
		'# HELP cacti_poller_output_queue_rows Pending rows in poller_output.',
		'# TYPE cacti_poller_output_queue_rows gauge',
		'# HELP cacti_poller_boost_queue_rows Pending rows in poller_output_boost.',
		'# TYPE cacti_poller_boost_queue_rows gauge',
	];

	foreach ($metrics as $m) {
		$labels = sprintf(
			'poller_id="%d",name="%s"',
			(int) ($m['poller_id'] ?? 0),
			poller_metrics_escape_label((string) ($m['name'] ?? ''))
		);

		$lines[] = sprintf('cacti_poller_total_time_seconds{%s} %.6F', $labels, (float) ($m['total_time'] ?? 0.0));
		$lines[] = sprintf('cacti_poller_avg_time_seconds{%s} %.6F', $labels, (float) ($m['avg_time'] ?? 0.0));
		$lines[] = sprintf('cacti_poller_hosts_total{%s} %d', $labels, (int) ($m['hosts_total'] ?? 0));
		$lines[] = sprintf('cacti_poller_hosts_down{%s} %d', $labels, (int) ($m['hosts_down'] ?? 0));
		$lines[] = sprintf('cacti_poller_polls_total{%s} %d', $labels, (int) ($m['total_polls'] ?? 0));
		$lines[] = sprintf('cacti_poller_output_queue_rows{%s} %d', $labels, (int) ($m['output_queue_rows'] ?? 0));
		$lines[] = sprintf('cacti_poller_boost_queue_rows{%s} %d', $labels, (int) ($m['boost_queue_rows'] ?? 0));
	}

	$lines[] = '# EOF';

	return implode("\n", $lines) . "\n";
}
