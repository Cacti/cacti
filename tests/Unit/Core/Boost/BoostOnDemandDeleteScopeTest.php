<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * On-demand Boost reads the live rows of one data source, writes them to the
 * RRD file and then deletes them. Other writers, such as poller_recovery.php
 * forwarding samples a Remote Data Collector stored while offline, can insert
 * older samples between the read and the delete. Only the rows that were read
 * may be deleted. The real SQL runs against SQLite with the two MySQL time
 * functions it uses registered as the identity on Unix timestamps, so time
 * zones are covered by Integration/BoostOnDemandDeleteDstMariaDbTest.php.
 */

namespace BoostOnDemandDeleteScopeFixture;

use PDO;

require_once dirname(__DIR__, 3) . '/Helpers/BoostOnDemandHarness.php';

/* Returns the (local_data_id, rrd_name, time) keys left in poller_output_boost. */
function remaining() {
	return $GLOBALS['boost_ods']['pdo']->query('SELECT local_data_id, rrd_name, time
		FROM poller_output_boost
		ORDER BY local_data_id, time, rrd_name')->fetchAll(PDO::FETCH_NUM);
}

function seed($rows) {
	$statement = $GLOBALS['boost_ods']['pdo']->prepare('INSERT INTO poller_output_boost VALUES (?, ?, ?, ?)');

	foreach ($rows as $row) {
		$statement->execute($row);
	}
}

/* Returns one sample of Local Data ID 7 every ten seconds. */
function samples($count) {
	$rows = array();

	for ($i = 1; $i <= $count; $i++) {
		$rows[] = array(7, 'value', $i * 10, (string) $i);
	}

	return $rows;
}

function run() {
	return \BoostOnDemandHarness\run();
}

beforeEach(function () {
	$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT));
	$pdo->sqliteCreateFunction('FROM_UNIXTIME', static fn ($value) => (string) (int) $value, 1);
	$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn ($value) => (string) (int) $value, 1);
	$pdo->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, data_template_id INTEGER NOT NULL)');
	$pdo->exec("CREATE TABLE poller_output_boost (local_data_id INTEGER NOT NULL, rrd_name TEXT NOT NULL DEFAULT '',
		time INTEGER NOT NULL, output TEXT NOT NULL, PRIMARY KEY (local_data_id, time, rrd_name))");
	$pdo->exec('INSERT INTO data_local VALUES (7, 1), (8, 1)');

	\BoostOnDemandHarness\reset(array(
		'pdo'        => $pdo,
		'concurrent' => array(),
		/* a concurrent writer stores samples while RRDtool is busy */
		'on_update'  => static function () use ($pdo) {
			foreach ($GLOBALS['boost_on_demand']['concurrent'] as $row) {
				$pdo->prepare('INSERT INTO poller_output_boost VALUES (?, ?, ?, ?)')->execute($row);
			}

			$GLOBALS['boost_on_demand']['concurrent'] = array();
		},
	));
	$GLOBALS['boost_ods'] = &$GLOBALS['boost_on_demand'];
});

test('an older sample inserted while the read rows are written is retained', function () {
	seed(array(array(7, 'value', 1000, '1'), array(7, 'value', 3000, '3')));

	/* recovery forwards a sample from inside the window that was already read */
	$GLOBALS['boost_ods']['concurrent'] = array(array(7, 'value', 2000, '2'));

	expect(run())->toBe(2)
		->and($GLOBALS['boost_ods']['updates'])->toBe(array(' 1000:1 3000:3'))
		->and(remaining())->toBe(array(array(7, 'value', 2000)));
});

test('every row that was read is deleted and other data sources are untouched', function () {
	$rows   = samples(1203);
	$rows[] = array(8, 'value', 500, '9');
	seed($rows);

	expect(run())->toBe(1203)
		->and(remaining())->toBe(array(array(8, 'value', 500)));
});

test('rows are retained when the RRD update is not acknowledged', function () {
	seed(array(array(7, 'value', 1000, '1')));
	$GLOBALS['boost_ods']['update_result'] = 'ERROR: busy';

	expect(run())->toBe(-1)
		->and(remaining())->toBe(array(array(7, 'value', 1000)))
		->and(implode("\n", $GLOBALS['boost_ods']['executed']))->not->toContain('DELETE FROM poller_output_boost');
});

test('a failed delete stops at that statement and reports the rows as retained', function () {
	seed(samples(1001));
	$GLOBALS['boost_ods']['fail_deletes'] = 1;

	$deletes = static fn () => count(array_filter($GLOBALS['boost_ods']['executed'], static fn ($sql) => str_starts_with($sql, 'DELETE')));

	expect(run())->toBe(-1)
		->and($deletes())->toBe(1)
		->and(remaining())->toHaveCount(1001);
});
