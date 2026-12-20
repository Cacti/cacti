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
require_once dirname(__DIR__, 3) . '/lib/snmp_adaptive.php';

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
	$conn->exec('CREATE TABLE poller_item (host_id INTEGER, poller_id INTEGER, snmp_timeout INTEGER)');
	$conn->exec('INSERT INTO poller_item VALUES (11, 1, 1000), (11, 1, 3000), (20, 2, 500), (20, 1, 500)');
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

test('snmp_adaptive_recommend handles TooBig, timeout backoff, and healthy recovery', function () : void {
	$tooBig = snmp_adaptive_recommend(16, 500, false, true);
	expect($tooBig['bulk_walk_size'])->toBe(8)
		->and($tooBig['snmp_timeout'])->toBe(500)
		->and($tooBig['changed'])->toBeTrue()
		->and($tooBig['reason'])->toBe('too_big_backoff');

	$timeout = snmp_adaptive_recommend(10, 1000, true, false);
	expect($timeout['bulk_walk_size'])->toBe(5)
		->and($timeout['snmp_timeout'])->toBe(1500)
		->and($timeout['changed'])->toBeTrue()
		->and($timeout['reason'])->toBe('timeout_backoff');

	$recover = snmp_adaptive_recommend(6, 1500, false, false, 5, ['max_bulk' => 10, 'min_timeout_ms' => 500]);
	expect($recover['bulk_walk_size'])->toBe(8)
		->and($recover['snmp_timeout'])->toBe(1275)
		->and($recover['changed'])->toBeTrue()
		->and($recover['reason'])->toBe('healthy_recovery');

	$steady = snmp_adaptive_recommend(10, 500, false, false, 2);
	expect($steady['changed'])->toBeFalse()
		->and($steady['reason'])->toBe('unchanged');
});

test('snmp_adaptive_apply_host persists tuned SNMP settings to the host table', function () : void {
	$conn = poller_metrics_seed_db();

	$res = snmp_adaptive_apply_host(11, true, false, 0, [], $conn);
	expect($res['bulk_walk_size'])->toBe(8)
		->and($res['snmp_timeout'])->toBe(1500)
		->and($res['changed'])->toBeTrue();

	$row = db_fetch_row_prepared('SELECT bulk_walk_size, snmp_timeout FROM host WHERE id = ?', [11], false, $conn);
	expect((int) $row['bulk_walk_size'])->toBe(8)
		->and((int) $row['snmp_timeout'])->toBe(1500);

	expect(fn () => snmp_adaptive_apply_host(999, true, false, 0, [], $conn))
		->toThrow(InvalidArgumentException::class, 'Host #999 not found.');
});

test('failed host or poller cache writes leave the previous settings in place', function (string $table) : void {
	$conn = poller_metrics_seed_db();
	$conn->exec("CREATE TRIGGER reject_update BEFORE UPDATE ON $table BEGIN SELECT RAISE(ABORT, 'rejected'); END");

	expect(fn () => snmp_adaptive_apply_host(11, true, dbConn: $conn))->toThrow(RuntimeException::class)
		->and($conn->query('SELECT bulk_walk_size, snmp_timeout FROM host WHERE id = 11')->fetch())
		->toBe(['bulk_walk_size' => 16, 'snmp_timeout' => 1000])
		->and($conn->inTransaction())->toBeFalse();
})->with(['host', 'poller_item']);

test('the next poll uses the new timeout and keeps distinct per-source timeouts', function () : void {
	$conn = poller_metrics_seed_db();

	snmp_adaptive_apply_host(11, true, dbConn: $conn);

	expect($conn->query('SELECT snmp_timeout FROM poller_item WHERE host_id = 11 ORDER BY snmp_timeout')->fetchAll(PDO::FETCH_COLUMN))
		->toBe([1500, 3000]);
});

test('remote host and poller cache follow the primary only on the assigned collector', function () : void {
	$conn   = poller_metrics_seed_db();
	$remote = poller_metrics_seed_db();

	snmp_adaptive_apply_host(20, true, dbConn: $conn, remoteConn: $remote);

	foreach ([$conn, $remote] as $db) {
		expect($db->query('SELECT bulk_walk_size, snmp_timeout FROM host WHERE id = 20')->fetch())
			->toBe(['bulk_walk_size' => 5, 'snmp_timeout' => 750])
			->and($db->query('SELECT snmp_timeout FROM poller_item WHERE host_id = 20 ORDER BY poller_id')->fetchAll(PDO::FETCH_COLUMN))
			->toBe([500, 750]);
	}
});

test('an explicit database cannot accidentally tune a different installation on the default connection', function () : void {
	$conn = poller_metrics_seed_db();

	expect(snmp_adaptive_apply_host(20, dbConn: $conn)['changed'])->toBeFalse()
		->and(fn () => snmp_adaptive_apply_host(20, true, dbConn: $conn))->toThrow(RuntimeException::class, 'Collector #2 unavailable')
		->and($conn->query('SELECT snmp_timeout FROM host WHERE id = 20')->fetchColumn())->toBe(500);
});

test('a failed remote update cannot leave a successful local backoff', function () : void {
	$conn   = poller_metrics_seed_db();
	$remote = poller_metrics_seed_db();
	$remote->exec('DELETE FROM host WHERE id = 20');

	expect(fn () => snmp_adaptive_apply_host(20, true, dbConn: $conn, remoteConn: $remote))->toThrow(RuntimeException::class)
		->and($conn->query('SELECT snmp_timeout FROM host WHERE id = 20')->fetchColumn())->toBe(500)
		->and($conn->query('SELECT snmp_timeout FROM poller_item WHERE host_id = 20 AND poller_id = 2')->fetchColumn())->toBe(500)
		->and($conn->inTransaction())->toBeFalse()
		->and($remote->inTransaction())->toBeFalse();
});

test('cli/poller_metrics.php --help exits cleanly', function () : void {
	$cli = dirname(__DIR__, 3) . '/cli/poller_metrics.php';
	$out = [];
	$rc  = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --help', $out, $rc);

	expect($rc)->toBe(0)
		->and(implode("\n", $out))->toContain('usage: poller_metrics.php');
});
