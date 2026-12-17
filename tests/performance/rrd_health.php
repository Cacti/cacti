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

if (PHP_SAPI !== 'cli') {
	http_response_code(403);

	exit;
}

require_once dirname(__DIR__) . '/bootstrap-unit.php';
require_once dirname(__DIR__) . '/fixtures/Core/Rrd/HealthSeries.php';

// Healthy definition only. Legacy comparison may repair a misconfigured heartbeat.
cacti_rrd_health_fixture(function (int $id): void {
	global $database_total_queries;

	$legacy = static function () use ($id): void {
		$info = rrdtool_function_info($id);

		if (!is_array($info) || rrdtool_cacti_compare($id, $info) ||
			!rrdtool_function_fetch($id, 1704067200, 1704067440, 60, true)) {
			throw new RuntimeException('Legacy fixture changed');
		}
	};
	$health = static function () use ($id): void {
		$report = CactiRRDHealth::inspect($id, null, intervals: 4);

		if ($report['findings'] || $report['series']['in']['value'] !== 0.0 || $report['series']['out']['known'] !== 0) {
			throw new RuntimeException('Unexpected health report');
		}
	};

	foreach (['legacy' => $legacy, 'health' => $health] as $label => $run) {
		$run();
		$times  = [];
		$before = $database_total_queries;
		$open   = count(get_resources('stream'));
		memory_reset_peak_usage();

		for ($i = 0; $i < 100; $i++) {
			$start = hrtime(true);
			$run();
			$times[] = (hrtime(true) - $start) / 1e6;
		}

		sort($times);
		printf("%s 100 reads, %.2f ms, median %.2f ms, p95 %.2f ms, peak %d bytes, SQL %d, streams %d to %d\n",
			$label, array_sum($times), ($times[49] + $times[50]) / 2, $times[94], memory_get_peak_usage(),
			$database_total_queries - $before, $open, count(get_resources('stream')));
	}
});
