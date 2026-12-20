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

declare(strict_types = 1);

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/lib/poller_metrics.php';

function poller_metrics_seed_db() : FakeMySQLPDO {
	$conn = new FakeMySQLPDO();

	$conn->exec('CREATE TABLE poller (
		id INTEGER PRIMARY KEY,
		disabled TEXT NOT NULL,
		name TEXT NOT NULL,
		status INTEGER NOT NULL,
		total_time REAL NOT NULL,
		avg_time REAL NOT NULL,
		max_time REAL NOT NULL,
		total_polls INTEGER NOT NULL
	)');
	$conn->exec('CREATE TABLE host (
		id INTEGER PRIMARY KEY,
		poller_id INTEGER NOT NULL,
		disabled TEXT NOT NULL,
		status INTEGER NOT NULL,
		bulk_walk_size INTEGER NOT NULL,
		snmp_timeout INTEGER NOT NULL
	)');
	$conn->exec('CREATE TABLE poller_output (local_data_id INTEGER, rrd_name TEXT)');
	$conn->exec('CREATE TABLE poller_output_boost (local_data_id INTEGER, rrd_name TEXT)');

	$conn->exec("INSERT INTO poller VALUES
		(1, '', 'Main Poller', 2, 12.5, 11.2, 24.0, 100),
		(2, '', 'Remote \"West\"', 2, 4.25, 4.0, 6.5, 50)");
	$conn->exec("INSERT INTO host VALUES
		(10, 1, '', 3, 10, 500),
		(11, 1, '', 1, 16, 1000),
		(12, 1, 'on', 1, 10, 500),
		(20, 2, '', 3, 10, 500)");
	$conn->exec("INSERT INTO poller_output VALUES (1, 'traffic_in'), (2, 'traffic_out')");
	$conn->exec("INSERT INTO poller_output_boost VALUES (3, 'cpu')");

	return $conn;
}

test('poller_metrics_collect and poller_metrics_render_openmetrics report per-poller stats and queues', function () : void {
	$conn = poller_metrics_seed_db();

	$all = poller_metrics_collect(0, $conn);
	expect($all)->toHaveCount(2);
	expect($all[0]['poller_id'])->toBe(1)
		->and($all[0]['hosts_total'])->toBe(2)
		->and($all[0]['hosts_down'])->toBe(1)
		->and($all[0]['output_queue_rows'])->toBe(2)
		->and($all[0]['boost_queue_rows'])->toBe(1);
	expect($all[1]['poller_id'])->toBe(2)
		->and($all[1]['hosts_total'])->toBe(1)
		->and($all[1]['hosts_down'])->toBe(0);

	$single = poller_metrics_collect(2, $conn);
	expect($single)->toHaveCount(1)
		->and($single[0]['name'])->toBe('Remote "West"');

	$om = poller_metrics_render_openmetrics($all);
	expect($om)->toContain('# TYPE cacti_poller_total_time_seconds gauge')
		->and($om)->toContain('cacti_poller_hosts_down{poller_id="1",name="Main Poller"} 1')
		->and($om)->toContain('cacti_poller_hosts_total{poller_id="2",name="Remote \"West\""} 1')
		->and($om)->toContain('# EOF');
});

test('cli/poller_metrics.php --help exits cleanly', function () : void {
	$cli = dirname(__DIR__, 3) . '/cli/poller_metrics.php';
	$out = [];
	$rc  = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --help', $out, $rc);

	expect($rc)->toBe(0)
		->and(implode("\n", $out))->toContain('usage: poller_metrics.php');
});
