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
 * answers false, as db_fetch_cell_prepared() and db_fetch_assoc_prepared() do on error.
 */

namespace BoostRecoveryReadErrorTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
// Start request coverage before the block is compiled, so its lines are credited to poller_recovery.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';

function db_fetch_cell_prepared(...$arguments) {
	return array_shift($GLOBALS['recovery_reads']);
}

function db_fetch_assoc_prepared(...$arguments) {
	return array_shift($GLOBALS['recovery_reads']);
}

function db_execute($sql) {
	return true;
}

function db_execute_prepared($sql, $params = []) {
	$GLOBALS['recovery_writes'][] = preg_replace('/\s+/', ' ', trim($sql));

	return true;
}

function poller_push_reindex_data_to_poller(...$arguments) {
}

function admin_notifications_recover($local_conn, $main_conn, $poller_id) {
	return empty($GLOBALS['recovery_notifications_fail']);
}

function cacti_log(...$arguments) {
	$GLOBALS['recovery_logs'][] = $arguments[0];
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function sleep($seconds) {
	if ($GLOBALS['recovery_reads'] === []) {
		throw new \RuntimeException('the recovery reads the same rows forever');
	}
}

function run_recovery(array $reads, bool $notifications_fail = false) {
	$GLOBALS['recovery_notifications_fail'] = $notifications_fail;
	$GLOBALS['recovery_reads']              = $reads;
	$GLOBALS['recovery_writes']             = [];
	$GLOBALS['recovery_logs']               = [];

	$result = \cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/poller_recovery.php',
		__NAMESPACE__,
		'/^(if \(\$run\) \{\n\t\$my_pid.*?^\})(?= else \{\n\tdebug\(\'Recovery process still running)/ms',
		[
			'run'              => true,
			'poller_id'        => 2,
			'record_limit'     => 10,
			'sleep_time'       => 1,
			'transfer_failed'  => false,
			'records_inserted' => 0,
			'local_db_cnn_id'  => false,
			'remote_db_cnn_id' => false,
		]
	);

	return [
		'failed' => $result['transfer_failed'],
		'online' => count(preg_grep('/SET status ?= ?2/', $GLOBALS['recovery_writes'])),
		'errors' => count(preg_grep('/^RECOVERY ERROR: Unable to read the local Boost rows/', $GLOBALS['recovery_logs'])),
	];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('recovery_logs', 'recovery_notifications_fail', 'recovery_reads', 'recovery_writes');
});

test('a recovery that cannot read its rows ends and is reported as failed', function ($reads, $failed, $errors) {
	expect(run_recovery($reads))->toBe(['failed' => $failed, 'online' => 1, 'errors' => $errors]);
})->with([
	'no rows left'        => [[null], false, 0],
	'the time is unread'  => [[false], true, 1],
	'the rows are unread' => [['2026-01-01 00:00:00', false], true, 1],
]);

test('a collector stays in recovery when its Admin Notifications were not sent', function () {
	expect(run_recovery([null], true)['failed'])->toBeTrue()
		->and($GLOBALS['recovery_logs'])->toContain('RECOVERY ERROR: Unable to send the Admin Notifications recorded while offline; they will be sent by the next run.');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
