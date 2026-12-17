<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// Compare in-memory computations on identical known, aligned samples.
if (PHP_SAPI !== 'cli') {
	http_response_code(403);

	exit;
}

require_once dirname(__DIR__) . '/bootstrap-unit.php';
require_once CACTI_PATH_LIBRARY . '/CactiRRDStatistics.php';

function measure_rrd_statistics(string $name, callable $calculate, int $iterations): void {
	global $database_total_queries;
	$queries = $database_total_queries;
	$open    = count(get_resources('stream'));
	$times   = [];
	memory_reset_peak_usage();
	$start = hrtime(true);

	for ($n = 0; $n < $iterations; $n++) {
		$before = hrtime(true);
		$calculate();
		$times[] = (hrtime(true) - $before) / 1e6;
	}

	$elapsed = (hrtime(true) - $start) / 1e9;
	sort($times);
	$middle = intdiv($iterations, 2);
	printf("%s %d calls, %.3f s, %.1f/s, median %.3f ms, p95 %.3f ms, peak %d bytes, %d SQL statements, streams %d->%d\n",
		$name, $iterations, $elapsed, $iterations / $elapsed, ($times[$middle - 1] + $times[$middle]) / 2,
		$times[(int) ceil(0.95 * $iterations) - 1], memory_get_peak_usage(), $database_total_queries - $queries,
		$open, count(get_resources('stream')));
}

foreach ([120 => 1000, 8928 => 100, 50000 => 20] as $size => $iterations) {
	$a = $b = [];

	for ($i = 1; $i <= $size; $i++) {
		$a[$i * 300] = ($i * 31 % 997) / 8;
		$b[$i * 300] = ($i * 73 % 4093) / 8;
	}

	$end    = $size * 300;
	$inputs = [['samples' => $a, 'step' => 300], ['samples' => $b, 'step' => 300]];
	$legacy = static fn () => cacti_stats_calc($a);
	$stats  = static fn () => CactiRRDStatistics::summarize($a, 300, 0, $end, [25, 50, 75, 90, 95]);
	$graphs = static function () use ($a, $b) {
		$ids   = [1 => ['in', 'out']];
		$fetch = [1 => ['data_source_names' => ['in', 'out'], 'values' => [$a, $b]]];

		return nth_percentile_fetch_statistics(95, $ids, $fetch, 'AVERAGE');
	};
	$aggregate = static fn () => CactiRRDStatistics::summarizeSum($inputs, 0, $end);

	if ($stats()->percentiles[95] !== (float) $legacy()['p95n'] || $aggregate()->percentiles[95] !== (float) $graphs()['nth_percentile_sum']) {
		throw new RuntimeException('Percentile mismatch');
	}

	printf("PHP %s, %d timestamps per series, five-minute step, no missing values\n", PHP_VERSION, $size);
	measure_rrd_statistics('single-legacy', $legacy, $iterations);
	measure_rrd_statistics('single-api', $stats, $iterations);
	measure_rrd_statistics('graph-all', $graphs, $iterations);
	measure_rrd_statistics('sum-api', $aggregate, $iterations);
}
