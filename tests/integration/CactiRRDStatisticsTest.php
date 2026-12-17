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

require_once CACTI_PATH_LIBRARY . '/CactiRRDStatistics.php';
require_once CACTI_PATH_LIBRARY . '/CactiFilesystem.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

test('statistics agree with the graph legend and export variable on the same native archive', function (): void {
	global $config, $graph_item_types, $database_sessions, $database_hostname, $database_port, $database_default, $database_total_queries;

	if (!is_executable('/usr/bin/rrdtool')) {
		$this->markTestSkipped('The graph comparison needs RRDtool.');
	}

	$saved     = [$config, $graph_item_types, $database_sessions, $database_total_queries];
	$directory = sys_get_temp_dir() . '/rrd-stats-' . bin2hex(random_bytes(8));
	$path      = $directory . '/interface.rrd';
	$id        = random_int(100000000, 999999999);
	$start     = 1704067200;
	$end       = $start + 1200;
	CactiFilesystem::mkdirPrivate($directory);

	try {
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE data_template_data (local_data_id INTEGER PRIMARY KEY, name TEXT, data_source_path TEXT)');
		$pdo->prepare("INSERT INTO data_template_data VALUES (?, 'traffic', ?)")->execute([$id, $path]);
		$database_sessions["$database_hostname:$database_port:$database_default"] = $pdo;
		$config[OPTIONS_CLI]                                                      = array_replace($config[OPTIONS_CLI] ?? [], [
			'path_rrdtool'              => '/usr/bin/rrdtool',
			'path_rrdtool_default_font' => '',
			'storage_location'          => '',
			'rrd_additional_paths'      => $directory,
			'boost_rrd_update_enable'   => '',
			'log_verbosity'             => POLLER_VERBOSITY_NONE,
		]);

		expect(rrdtool_execute(['create', $path, '--start', (string) $start, '--step', '60',
			'DS:in:GAUGE:60:U:U', 'DS:out:GAUGE:60:U:U', 'RRA:AVERAGE:0.5:1:120'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();

		$update = ['update', $path];

		for ($i = 1; $i <= 20; $i++) {
			$update[] = ($start + $i * 60) . ':' . $i . ':' . (21 - $i);
		}

		expect(rrdtool_execute($update, false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();

		$graph_item_types = [4 => 'LINE1'];
		$items            = [];

		foreach (['in', 'out'] as $index => $name) {
			$items[] = ['local_data_id' => $id, 'data_template_rrd_id' => $index + 1, 'data_source_name' => $name, 'graph_type_id' => 4];
		}

		// rrdtool_function_graph() uses this substitution for both text_format and xport metadata.
		$graph   = ['base_value' => 1000];
		$current = ['|95:bytes:0:current:2|', '95', 'bytes', '0', 'current', '2'];
		$total   = ['|95:bytes:0:total:2|', '95', 'bytes', '0', 'total', '2'];
		$legend  = variable_nth_percentile($current, $graph, $items[0], $items, $start, $end, 60);
		$export  = variable_nth_percentile($total, $graph, $items[0], $items, $start, $end, 60);
		$read    = rrdtool_function_fetch(local_data_id: $id, start_time: $start, end_time: $end, resolution: 60);
		$step    = $read['timestamp']['step'];

		// Make the file unavailable after fetching. Calculations must reuse the retrieved samples.
		CactiFilesystem::remove($path);
		$queries = $database_total_queries;
		$in      = array_map('floatval', $read['values'][0]);
		$out     = array_map('floatval', $read['values'][1]);
		$stats   = CactiRRDStatistics::summarize($in, $step, $start, $end, [50, 95]);
		$sum     = CactiRRDStatistics::summarizeSum([
			['samples' => $in, 'step' => $step],
			['samples' => $out, 'step' => $step],
		], $start, $end);

		expect($legend)->toBe('19')->and($export)->toBe('21')
			->and($stats->percentiles[95])->toBe((float) $legend)
			->and($stats->median)->toBe(10.5)->and($stats->percentiles[50])->toBe(10.0)
			->and($sum->percentiles[95])->toBe((float) $export)
			->and($sum->stddev)->toBe(0.0)->and($sum->coverage)->toBe(1.0)
			->and($database_total_queries)->toBe($queries);
	} finally {
		[$config, $graph_item_types, $database_sessions, $database_total_queries] = $saved;
		CactiFilesystem::remove($directory);
	}
});
