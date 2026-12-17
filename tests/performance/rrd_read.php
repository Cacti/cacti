<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

// Run both readers on the same warm RRD with one caller-owned process.
if (PHP_SAPI !== 'cli') {
	http_response_code(403);

	exit;
}

require_once dirname(__DIR__) . '/bootstrap-unit.php';
require_once dirname(__DIR__) . '/fixtures/Core/Rrd/ReadSeries.php';

cacti_rrd_read_fixture(function (int $id, string $path): void {
	global $database_total_queries;
	$pipe   = rrd_init(false);
	$start  = 1704067200;
	$end    = $start + 7200;
	$count  = 250;
	$update = ['update', $path];

	for ($i = 1; $i <= 120; $i++) {
		$update[] = ($start + 60 * $i) . ':' . ($i - 1) . ':' . ($i % 10 === 0 ? 'U' : $i);
	}

	try {
		if (!rrdtool_is_process($pipe) || !rrdtool_execute(['create', $path, '--start', (string) $start, '--step', '60',
			'DS:in:GAUGE:60:U:U', 'DS:out:GAUGE:60:U:U', 'RRA:AVERAGE:0.5:1:240'], false, RRDTOOL_OUTPUT_BOOLEAN, $pipe)
			|| !rrdtool_execute($update, false, RRDTOOL_OUTPUT_BOOLEAN, $pipe)) {
			throw new RuntimeException('Could not create the benchmark archive');
		}

		$readers = [
			'legacy' => static fn () => rrdtool_function_fetch($id, $start, $end, 60, true, '', 'AVERAGE', $pipe),
			'api'    => static fn () => CactiRRD::fetch($id, null, $start, $end, 60, rrdtool_pipe: $pipe),
		];

		$old = $readers['legacy']();
		$new = $readers['api']();

		if ($new->error !== null || $new->observed !== 120 || $old['data_source_names'] !== array_keys($new->series)) {
			throw new RuntimeException('Unexpected benchmark window');
		}

		foreach ($old['data_source_names'] as $index => $name) {
			foreach ($old['values'][$index] as $time => $sample) {
				if (($sample === 'U' ? null : (float) $sample) !== $new->series[$name][$time]) {
					throw new RuntimeException('Readers disagree');
				}
			}
		}

		printf("PHP %s, SQLite, 120 points x 2 series, Boost off, one shared RRDtool process\n", PHP_VERSION);

		foreach ($readers as $name => $read) {
			$durations = [];
			$queries   = $database_total_queries;
			$open      = count(get_resources('stream'));
			memory_reset_peak_usage();
			$started = hrtime(true);

			for ($i = 0; $i < $count; $i++) {
				$before      = hrtime(true);
				$result      = $read();
				$durations[] = (hrtime(true) - $before) / 1e6;

				if ($result instanceof CactiRRDFetchResult ? $result->observed !== 120 : count($result['values'][0]) !== 120) {
					throw new RuntimeException("Incomplete $name read");
				}

				unset($result);
			}

			$elapsed = (hrtime(true) - $started) / 1e9;
			sort($durations);
			printf("%s %d reads, %.3f s, %.1f/s, median %.3f ms, p95 %.3f ms, peak %d bytes, %d SQL statements, streams %d->%d, restarts %d\n",
				$name, $count, $elapsed, $count / $elapsed, ($durations[124] + $durations[125]) / 2, $durations[237], memory_get_peak_usage(),
				$database_total_queries - $queries, $open, count(get_resources('stream')), $pipe->restarts ?? 0);
		}
	} finally {
		rrd_close($pipe);
	}
});
