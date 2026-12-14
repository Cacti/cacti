<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A page that renders its footer calls db_close(), which kills the default
 * connection on the server before the audit finalizer runs at shutdown.  The
 * real db_close() runs here against the real finalizer, so the finalizer has
 * to reach the database again on a connection of its own.
 */

const AUDIT_FINALIZE_GLOBALS = [
	'database_hostname',
	'database_port',
	'database_default',
	'database_persist',
	'database_sessions',
	'database_details',
	'error_logged',
];

/**
 * Records the default connection, and whether it is still alive, each time
 * the finalizer writes its event.
 *
 * @return void
 */
function audit_finalize_test_watch() {
	audit_test_mock_db('db_execute_prepared', 'UPDATE audit_log', function () {
		$connection = audit_test_default_connection();

		$GLOBALS['__test_finalized'][] = [$connection, is_object($connection) && empty($connection->killed)];

		return true;
	});
}

beforeEach(function () {
	audit_test_reset_db_mocks();

	$GLOBALS['__test_finalize_saved'] = [];

	foreach (AUDIT_FINALIZE_GLOBALS as $name) {
		if (array_key_exists($name, $GLOBALS)) {
			$GLOBALS['__test_finalize_saved'][$name] = $GLOBALS[$name];
		}
	}

	$GLOBALS['database_hostname']     = 'database';
	$GLOBALS['database_port']         = 3306;
	$GLOBALS['database_default']      = 'cacti';
	$GLOBALS['database_persist']      = false;
	$GLOBALS['database_sessions']     = [];
	$GLOBALS['database_details']      = [];
	$GLOBALS['error_logged']          = [];
	$GLOBALS['__test_connects']       = [];
	$GLOBALS['__test_finalized']      = [];
	$GLOBALS['__test_schema_checked'] = [];
	$GLOBALS['__test_unreachable']    = false;

	audit_finalize_test_watch();
});

afterEach(function () {
	foreach (AUDIT_FINALIZE_GLOBALS as $name) {
		if (array_key_exists($name, $GLOBALS['__test_finalize_saved'])) {
			$GLOBALS[$name] = $GLOBALS['__test_finalize_saved'][$name];
		} else {
			unset($GLOBALS[$name]);
		}
	}

	unset($GLOBALS['__test_finalize_saved'], $GLOBALS['__test_connects'], $GLOBALS['__test_finalized'],
		$GLOBALS['__test_schema_checked'], $GLOBALS['__test_unreachable']);
});

test('an event captured before the footer closed the connection is finalized on a new one', function () {
	$captured = audit_test_open_connection();
	$details  = audit_connection_details($captured);

	expect(db_close())->toBeTrue()
		->and($captured->killed)->toBeTrue();

	audit_finalize_on_connection($captured, 5, microtime(true), null, $details);

	[$used, $alive] = $GLOBALS['__test_finalized'][0];

	expect($GLOBALS['__test_connects'])->toBe([['database', 'cactiuser', 'secret', 'cacti', 3306, false]])
		->and($GLOBALS['__test_schema_checked'])->toBe([true])
		->and($used)->not->toBe($captured)
		->and($alive)->toBeTrue()
		// the finalizer closes the connection it opened and leaves the slot as it found it
		->and($used->killed)->toBeTrue()
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBeNull()
		->and($GLOBALS['database_details'])->toBe([]);
});

test('an event whose connection is still open is finalized on it without reconnecting', function () {
	$captured = audit_test_open_connection();

	audit_finalize_on_connection($captured, 6, microtime(true), null, audit_connection_details($captured));

	expect($GLOBALS['__test_connects'])->toBe([])
		->and(array_unique(array_map('spl_object_hash', array_column($GLOBALS['__test_finalized'], 0))))->toBe([spl_object_hash($captured)])
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBe($captured)
		->and(isset($captured->killed))->toBeFalse();
});

test('an event is not finalized and a warning is logged when its database cannot be reached again', function () {
	$captured = audit_test_open_connection();
	$details  = audit_connection_details($captured);

	db_close();

	$GLOBALS['__test_unreachable'] = true;

	audit_finalize_on_connection($captured, 7, microtime(true), null, $details);

	expect($GLOBALS['__test_finalized'])->toBe([])
		->and(implode("\n", $GLOBALS['__test_logs']))->toContain('audit event 7 could not be finalized')
		->and($GLOBALS['database_hostname'])->toBe('database')
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBeNull();
});

test('a localhost connection on another port is reached again at the address it was opened on', function () {
	$GLOBALS['database_hostname'] = 'localhost';
	$GLOBALS['database_port']     = 3307;

	// db_connect_real() keeps the slot name but records 127.0.0.1 for a TCP port
	$captured = audit_test_open_connection('localhost', 3307, 'cacti', '127.0.0.1');
	$details  = audit_connection_details($captured);

	db_close();

	audit_finalize_on_connection($captured, 8, microtime(true), null, $details);

	[$used, $alive] = $GLOBALS['__test_finalized'][0];

	expect($GLOBALS['__test_connects'][0][0])->toBe('127.0.0.1')
		->and($GLOBALS['__test_schema_checked'])->toBe([true])
		->and($alive)->toBeTrue()
		->and($used->killed)->toBeTrue()
		// the default connection names the configured server again
		->and($GLOBALS['database_hostname'])->toBe('localhost')
		->and($GLOBALS['database_port'])->toBe(3307)
		->and($GLOBALS['database_sessions']['localhost:3307:cacti'])->toBeNull()
		->and($GLOBALS['database_sessions']['127.0.0.1:3307:cacti'])->toBeNull();
});

test('a remote collector event is finalized on its local connection after the switch to the main database', function () {
	$local   = audit_test_open_connection();
	$details = audit_connection_details($local);

	// db_switch_remote_to_main() replaces the slot without closing the local connection
	$main = audit_test_open_connection();

	audit_finalize_on_connection($local, 9, microtime(true), null, $details);

	expect($GLOBALS['__test_connects'])->toBe([])
		->and(array_unique(array_map('spl_object_hash', array_column($GLOBALS['__test_finalized'], 0))))->toBe([spl_object_hash($local)])
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBe($main)
		->and(isset($main->killed))->toBeFalse();
});

test('a live connection to the same database is used and left open', function () {
	$captured = audit_test_open_connection();
	$details  = audit_connection_details($captured);

	db_close();

	$live = audit_test_open_connection();

	audit_finalize_on_connection($captured, 10, microtime(true), null, $details);

	expect($GLOBALS['__test_connects'])->toBe([])
		->and(array_unique(array_map('spl_object_hash', array_column($GLOBALS['__test_finalized'], 0))))->toBe([spl_object_hash($live)])
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBe($live)
		->and(isset($live->killed))->toBeFalse();
});

test('a connection without recorded details has none to reconnect with', function () {
	expect(audit_connection_details(null))->toBeNull()
		->and(audit_connection_details(new stdClass()))->toBeNull();

	$captured = audit_test_open_connection();

	expect(audit_connection_details($captured))->not->toHaveKey('database_conn')
		->toMatchArray(['database_hostname' => 'database', 'database_default' => 'cacti']);
});
