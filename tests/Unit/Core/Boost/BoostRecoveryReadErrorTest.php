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
