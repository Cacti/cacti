<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A data collector that cannot read its own Boost rows has not recovered.
 * tests/fixtures/Core/BoostRecoveryProbe.php runs the recovery block of
 * poller_recovery.php with a database that answers false, as db_fetch_cell()
 * and db_fetch_assoc_prepared() do on error.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function run_recovery(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BoostRecoveryProbe.php', array(json_encode($scenario)));
}

function recovery_rows() : array {
	return array(
		array('local_data_id' => 11, 'rrd_name' => 'value', 'time' => '2026-01-01 00:00:00', 'output' => '1'),
		array('local_data_id' => 12, 'rrd_name' => 'value', 'time' => '2026-01-01 00:00:00', 'output' => '2'),
	);
}

test('a collector is online again only after its rows were read', function ($reads, $failed, $online) {
	$result = run_recovery(array('reads' => $reads));

	expect(array('failed' => $result['failed'], 'online' => $result['online']))->toBe(array('failed' => $failed, 'online' => $online));
})->with(array(
	'no rows left'        => array(array(null), false, 1),
	'the time is unread'  => array(array(false), true, 0),
	'the rows are unread' => array(array('2026-01-01 00:00:00', false), true, 0),
));

test('a Data Source moved away while the collector was offline does not hold back the others', function () {
	$result = run_recovery(array('reads' => array('2026-01-01 00:00:00', recovery_rows(), null), 'owned' => array(11)));

	expect($result['failed'])->toBeFalse()
		->and($result['online'])->toBe(1)
		->and($result['sent'])->toBe(array("(11,'value','2026-01-01 00:00:00','1')"))
		->and($result['deleted'])->toEqualCanonicalizing(array(11, 12))
		->and($result['log'])->toContain('RECOVERY WARNING: Discarding 1 records of Data Sources no longer assigned to this Data Collector DS[12]');
});

test('rows of Data Sources that all moved away are removed without sending anything', function () {
	$result = run_recovery(array('reads' => array('2026-01-01 00:00:00', recovery_rows(), null), 'owned' => array()));

	expect($result['failed'])->toBeFalse()
		->and($result['sent'])->toBe(array())
		->and($result['deleted'])->toEqualCanonicalizing(array(11, 12));
});

test('the rows are kept when their ownership can not be read or the discarded rows can not be removed', function ($scenario) {
	$result = run_recovery(array('reads' => array('2026-01-01 00:00:00', recovery_rows())) + $scenario);

	expect($result['failed'])->toBeTrue()
		->and($result['online'])->toBe(0)
		->and($result['sent'])->toBe(array());
})->with(array(
	'ownership unread'  => array(array('owned' => false)),
	'removal failed'    => array(array('owned' => array(11), 'delete_fails' => true)),
));
