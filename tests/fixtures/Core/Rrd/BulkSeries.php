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

require_once __DIR__ . '/ReadSeries.php';
require_once CACTI_PATH_LIBRARY . '/CactiRRDBulk.php';

/** Use independent, byte-identical files so both readers do the same filesystem work. */
function cacti_bulk_rrd_fixture(int $count, callable $test, bool $native = true): void {
	cacti_rrd_read_fixture(function ($first, $path, $db) use ($count, $test, $native): void {
		$start = 1704067200;
		$end   = $start + 360;

		if ($native) {
			$pipe  = rrd_init(false);

			try {
				if (!rrdtool_is_process($pipe) || !rrdtool_execute(['create', $path, '--start', (string) $start, '--step', '60',
					'DS:in:GAUGE:60:U:U', 'DS:out:GAUGE:60:U:U',
					'RRA:AVERAGE:0.5:1:60', 'RRA:AVERAGE:0.5:3:60', 'RRA:MAX:0.5:3:60'], false, RRDTOOL_OUTPUT_BOOLEAN, $pipe)
					|| !rrdtool_execute(['update', $path, '1704067260:0:1', '1704067320:2:U', '1704067380:4:5',
						'1704067440:6:7', '1704067500:8:9', '1704067560:10:0'], false, RRDTOOL_OUTPUT_BOOLEAN, $pipe)) {
					throw new RuntimeException('Could not create the native RRD fixture.');
				}
			} finally {
				rrd_close($pipe);
			}
		} else {
			// Process tests still run when the native archive utility is unavailable.
			cacti_rrd_command_fixture($path, <<<'SCRIPT'
<?php
while (($line = fgets(STDIN)) !== false && trim($line) !== 'quit') {
	echo "in out\n1704067260: 0 nan\n1704067320: 2 3\nOK u:0.0 s:0.0 r:0.0\n";
	flush();
}
SCRIPT
			);
		}

		$paths  = [$first => $path];
		$local  = $db->prepare('INSERT INTO data_local (id, host_id) VALUES (?, 9)');
		$source = $db->prepare("INSERT INTO data_template_data VALUES (?, 'traffic', ?, 1)");
		$items  = $db->prepare('INSERT INTO data_template_rrd (local_data_id) VALUES (?), (?)');

		for ($id = $first + 1; $id < $first + $count; $id++) {
			$paths[$id] = dirname($path) . "/$id.rrd";
			CactiFilesystem::copy($path, $paths[$id]);
			$local->execute([$id]);
			$source->execute([$id, $paths[$id]]);
			$items->execute([$id, $id]);
		}

		$test(array_keys($paths), $paths, $db, $start, $end);
	});
}
