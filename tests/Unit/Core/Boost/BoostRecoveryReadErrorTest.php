<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A data collector that cannot read its own Boost rows has not recovered. The
 * test runs the recovery block of poller_recovery.php with a database that
 * answers false, as db_fetch_cell() and db_fetch_assoc_prepared() do on error.
 */

namespace BoostRecoveryReadErrorTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function db_fetch_cell(...$arguments) {
	return array_shift($GLOBALS['recovery_reads']);
}

function db_fetch_assoc_prepared(...$arguments) {
	return array_shift($GLOBALS['recovery_reads']);
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['recovery_writes'][] = preg_replace('/\s+/', ' ', trim($sql));

	return true;
}

function poller_push_reindex_data_to_poller(...$arguments) {
}

function cacti_log(...$arguments) {
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function sleep($seconds) {
	if ($GLOBALS['recovery_reads'] === array()) {
		throw new \RuntimeException('the recovery reads the same rows forever');
	}
}

function run_recovery(array $reads) {
	$GLOBALS['recovery_reads']  = $reads;
	$GLOBALS['recovery_writes'] = array();

	$result = \cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/poller_recovery.php',
		__NAMESPACE__,
		'/^(if \(\$run\) \{\n\t\$my_pid.*?^\})(?= else \{\n\tdebug\(\'Recovery process still running)/ms',
		array(
			'run'              => true,
			'poller_id'        => 2,
			'record_limit'     => 10,
			'sleep_time'       => 1,
			'transfer_failed'  => false,
			'records_inserted' => 0,
			'local_db_cnn_id'  => false,
			'remote_db_cnn_id' => false,
		)
	);

	return array(
		'failed' => $result['transfer_failed'],
		'online' => count(preg_grep('/SET status = 2/', $GLOBALS['recovery_writes'])),
	);
}

test('a collector is online again only after its rows were read', function ($reads, $failed, $online) {
	expect(run_recovery($reads))->toBe(array('failed' => $failed, 'online' => $online));
})->with(array(
	'no rows left'        => array(array(null), false, 1),
	'the time is unread'  => array(array(false), true, 0),
	'the rows are unread' => array(array('2026-01-01 00:00:00', false), true, 0),
));

/* Data Sources that the main server still assigns to this collector */
function boost_poller_owned_local_data_ids($local_data_ids, $poller_id, $conn = false) {
	return array_values(array_intersect($local_data_ids, $GLOBALS['recovery_owned']));
}

function boost_validate_poller_ownership($rows, $poller_id, $conn = false) {
	return !array_diff(array_column($rows, 'local_data_id'), $GLOBALS['recovery_owned']);
}

function db_qstr($value, $conn = false) {
	return "'" . $value . "'";
}

function boost_flush_output_batch($tuples, $conn = false) {
	$GLOBALS['recovery_sent'] = array_merge($GLOBALS['recovery_sent'], $tuples);

	return true;
}

function recovery_delete_acknowledged_rows($rows, $conn) {
	$GLOBALS['recovery_deleted'] = array_merge($GLOBALS['recovery_deleted'], array_column($rows, 'local_data_id'));

	return true;
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/poller_recovery.php', 'recovery_reassigned_local_data_ids', __NAMESPACE__);

test('a Data Source moved away while the collector was offline does not hold back the others', function () {
	$GLOBALS['recovery_owned']   = array(11);
	$GLOBALS['recovery_sent']    = array();
	$GLOBALS['recovery_deleted'] = array();

	$rows = array(
		array('local_data_id' => 11, 'rrd_name' => 'value', 'time' => '2026-01-01 00:00:00', 'output' => '1'),
		array('local_data_id' => 12, 'rrd_name' => 'value', 'time' => '2026-01-01 00:00:00', 'output' => '2'),
	);

	/* the main server has Data Source 12 on a Device of collector 3 */
	$assigned = array(array('local_data_id' => 12, 'poller_id' => 3));

	expect(run_recovery(array('2026-01-01 00:00:00', $rows, $assigned, null)))->toBe(array('failed' => false, 'online' => 1))
		->and($GLOBALS['recovery_sent'])->toBe(array("(11,'value','2026-01-01 00:00:00','1')"))
		->and($GLOBALS['recovery_deleted'])->toEqualCanonicalizing(array(11, 12));
});

test('a disabled Data Source still on this collector is sent, a deleted one is dropped', function () {
	$GLOBALS['recovery_owned']   = array();
	$GLOBALS['recovery_sent']    = array();
	$GLOBALS['recovery_deleted'] = array();

	$rows = array(
		array('local_data_id' => 13, 'rrd_name' => 'value', 'time' => '2026-01-01 00:00:00', 'output' => '3'),
		array('local_data_id' => 14, 'rrd_name' => 'value', 'time' => '2026-01-01 00:00:00', 'output' => '4'),
		array('local_data_id' => 15, 'rrd_name' => 'value', 'time' => '2026-01-01 00:00:00', 'output' => '5'),
	);

	/* 13 is disabled, so it has no poller items, but its Device is still here; 14 was
	   deleted; 15 has no Device, so its assignment can not be confirmed */
	$assigned = array(
		array('local_data_id' => 13, 'poller_id' => 2),
		array('local_data_id' => 15, 'poller_id' => null),
	);

	expect(run_recovery(array('2026-01-01 00:00:00', $rows, $assigned, null)))->toBe(array('failed' => false, 'online' => 1))
		->and($GLOBALS['recovery_sent'])->toBe(array("(13,'value','2026-01-01 00:00:00','3')", "(15,'value','2026-01-01 00:00:00','5')"))
		->and($GLOBALS['recovery_deleted'])->toEqualCanonicalizing(array(14, 13, 15));
});

test('rows are kept when the Data Source assignment can not be read', function () {
	$GLOBALS['recovery_owned']   = array();
	$GLOBALS['recovery_sent']    = array();
	$GLOBALS['recovery_deleted'] = array();

	$rows = array(array('local_data_id' => 13, 'rrd_name' => 'value', 'time' => '2026-01-01 00:00:00', 'output' => '3'));

	expect(run_recovery(array('2026-01-01 00:00:00', $rows, false)))->toBe(array('failed' => true, 'online' => 0))
		->and($GLOBALS['recovery_sent'])->toBe(array())
		->and($GLOBALS['recovery_deleted'])->toBe(array());
});
