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

// Compare equivalent work, including one local pipe per traversal.
if (PHP_SAPI !== 'cli') {
	http_response_code(403);

	exit;
}

require_once dirname(__DIR__) . '/bootstrap-unit.php';
require_once dirname(__DIR__) . '/fixtures/Core/Rrd/BulkSeries.php';

function rrd_single_loop(array $ids, int $start, int $end): Generator {
	$pipe = rrd_init(false);

	try {
		foreach ($ids as $id) {
			yield $id => CactiRRD::fetch($id, null, $start, $end, 60, rrdtool_pipe: $pipe);
		}
	} finally {
		rrd_close($pipe);
	}
}

function rrd_measure_loop(array $ids, int $start, int $end, bool $bulk, string $log): string {
	global $database_total_queries;
	$errors  = 0;
	$times   = [];
	$hash    = hash_init('sha256');
	$queries = $database_total_queries;
	$streams = count(get_resources('stream'));
	$active  = $streams;
	$before  = is_file($log) ? count(file($log)) : 0;
	memory_reset_peak_usage();
	$started = $last = hrtime(true);
	$reads   = $bulk ? CactiRRDBulk::fetchMany($ids, null, $start, $end, 60, timeout_ms: 120000) : rrd_single_loop($ids, $start, $end);

	foreach ($reads as $id => $read) {
		$times[] = (hrtime(true) - $last) / 1e6;
		$errors += (int) ($read->error !== null || $id !== $read->local_data_id || $read->observed !== 6);
		$active = max($active, count(get_resources('stream')));
		hash_update($hash, serialize($read));
		$last = hrtime(true);
	}

	$elapsed = (hrtime(true) - $started) / 1e9;
	$peak    = memory_get_peak_usage();
	$count   = count($times);
	$middle  = intdiv($count, 2);
	sort($times);
	$after     = count(get_resources('stream'));
	$processes = count(file($log)) - $before;

	printf("%s %d results, %.4f s, %.1f/s, median %.3f ms, p95 %.3f ms, peak %d bytes, SQL %d, processes %d, streams %d/%d/%d, errors %d\n",
		$bulk ? 'bulk' : 'single', $count, $elapsed, $count / $elapsed,
		($times[intdiv($count - 1, 2)] + $times[$middle]) / 2, $times[(int) ceil($count * 0.95) - 1],
		$peak, $database_total_queries - $queries, $processes, $streams, $active, $after, $errors);

	if ($errors || $count !== count($ids) || $after !== $streams || $processes !== 1) {
		throw new RuntimeException('Unexpected result or resource usage');
	}

	return hash_final($hash);
}

printf("PHP %s, SQLite, two series, six minutes, 60 s step, AVERAGE, no Boost, one shared local process per pass\n", PHP_VERSION);
cacti_bulk_rrd_fixture(10000, function ($ids, $paths, $db, $start, $end): void {
	global $config;
	$dir     = dirname($paths[$ids[0]]);
	$log     = $dir . '/launches';
	$wrapper = $dir . '/rrdtool';
	CactiFilesystem::dumpFile($wrapper, <<<'SH'
#!/bin/sh
echo start >> "$(dirname "$0")/launches"
exec /usr/bin/rrdtool "$@"
SH
	);
	chmod($wrapper, 0700);
	$config[OPTIONS_CLI]['path_rrdtool'] = $wrapper;

	// Warm every distinct file and source lookup before timing either reader.
	foreach (rrd_single_loop($ids, $start, $end) as $read) {
		if ($read->error !== null) {
			throw new RuntimeException('Unable to prime the reader');
		}
	}

	foreach ([1, 100, 1000, 10000] as $size) {
		$batch  = array_slice($ids, 0, $size);
		$first  = rrd_measure_loop($batch, $start, $end, false, $log);
		$second = rrd_measure_loop($batch, $start, $end, true, $log);

		if ($first !== $second) {
			throw new RuntimeException('Single and bulk results differ');
		}
	}
});
