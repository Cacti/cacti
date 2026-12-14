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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

namespace Cacti\Test\DataQueryDeadlock;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/data_query.php', 'data_query_update_host_cache_from_buffer', __NAMESPACE__);

/* The database layer leaves the server error in $database_last_error and returns false. */
function fail_insert() {
	$GLOBALS['dq_insert_calls']++;
	$error = array_shift($GLOBALS['dq_insert_errors']);

	if ($error === null) {
		$GLOBALS['dq_written'] = true;

		return true;
	}

	$GLOBALS['database_last_error'] = $error;

	return false;
}

function db_begin_transaction() { $GLOBALS['dq_events'][] = 'begin'; return true; }
function db_commit_transaction() { $GLOBALS['dq_events'][] = 'commit'; return true; }
function db_rollback_transaction() { $GLOBALS['dq_events'][] = 'rollback'; return true; }
function db_fetch_cell_prepared($sql, $params = array(), $col = '', $log = true) { return 1; }
function db_execute($sql, $log = true) { return fail_insert(); }
function db_execute_prepared($sql, $params = array(), $log = true) { return true; }
function cacti_log($message, $output = false, $environ = 'CMDPHP') { $GLOBALS['dq_logs'][] = $message; }
function usleep($microseconds) { $GLOBALS['dq_sleeps'][] = $microseconds; }

beforeEach(function () {
	$GLOBALS['dq_events']           = $GLOBALS['dq_logs'] = $GLOBALS['dq_sleeps'] = array();
	$GLOBALS['dq_insert_calls']     = 0;
	$GLOBALS['dq_written']          = false;
	$GLOBALS['database_last_error'] = '';
});

function refresh_cache() {
	$records = array("(5,16,'ifOperStatus','Up','1','',1)");
	$empty   = array();

	return data_query_update_host_cache_from_buffer(5, 16, $records, $empty);
}

test('a lock conflict on the first attempt is retried in a new transaction', function ($error) {
	$GLOBALS['dq_insert_errors'] = array($error);

	expect(refresh_cache())->toBeTrue()
		->and($GLOBALS['dq_written'])->toBeTrue()
		->and($GLOBALS['dq_events'])->toBe(array('begin', 'rollback', 'begin', 'commit'))
		->and($GLOBALS['dq_sleeps'])->toHaveCount(1)
		->and($GLOBALS['dq_logs'])->toHaveCount(1)
		->and($GLOBALS['dq_logs'][0])->toStartWith('WARNING: Device[5] DQ[16] host_snmp_cache refresh failed: Unable to write cache batch (lock conflict, retrying, attempt 1 of 3)');
})->with(array(
	'deadlock'                => 'DB Exec Failed!, Error 1213: Deadlock found when trying to get lock; try restarting transaction',
	'lock wait timeout'       => 'DB Exec Failed!, Error 1205: Lock wait timeout exceeded; try restarting transaction',
	'deadlock exception mode' => 'DB Exec Failed!, Error 40001: SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock',
));

test('a persistent deadlock gives up after a bounded number of attempts', function () {
	$deadlock = 'DB Exec Failed!, Error 1213: Deadlock found when trying to get lock';
	$GLOBALS['dq_insert_errors'] = array($deadlock, $deadlock, $deadlock, $deadlock);

	expect(refresh_cache())->toBeFalse()
		->and($GLOBALS['dq_insert_calls'])->toBe(3)
		->and($GLOBALS['dq_sleeps'])->toHaveCount(2)
		->and(end($GLOBALS['dq_logs']))->toBe('ERROR: Device[5] DQ[16] host_snmp_cache refresh failed: Unable to write cache batch');
});

test('other errors are not retried', function () {
	$GLOBALS['dq_insert_errors'] = array('DB Exec Failed!, Error 1062: Duplicate entry 1213 for key PRIMARY');

	expect(refresh_cache())->toBeFalse()
		->and($GLOBALS['dq_insert_calls'])->toBe(1)
		->and($GLOBALS['dq_sleeps'])->toBe(array())
		->and($GLOBALS['dq_events'])->toBe(array('begin', 'rollback'))
		->and($GLOBALS['dq_logs'])->toBe(array('ERROR: Device[5] DQ[16] host_snmp_cache refresh failed: Unable to write cache batch'));
});
