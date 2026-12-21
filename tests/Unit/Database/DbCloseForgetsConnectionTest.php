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
 * Issue #9080: db_connect_real() records each connection in $database_details
 * and that record holds a reference to the connection.  db_close() must drop
 * the record, otherwise every db_check_reconnect() in a long-running process
 * keeps one more dead connection in memory.
 */

namespace DbCloseForgetsConnectionTest;

function db_execute($sql, $log = true, $db_conn = false) {
	$GLOBALS['db_close_forgets_executed'][] = $sql;

	return true;
}

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'cacti_object_hash', __NAMESPACE__);

$source = file_get_contents(dirname(__DIR__, 3) . '/lib/database.php');

if ($source === false) {
	throw new \RuntimeException('Unable to read lib/database.php for the db_close() test.');
}

if (preg_match('/function db_close\(.*?^}\R/ms', $source, $matches) !== 1) {
	throw new \RuntimeException('Unable to extract db_close() for the db_close() test.');
}

eval('namespace DbCloseForgetsConnectionTest;' . $matches[0]); // nosemgrep: php.lang.security.eval-use.eval-use

function register_connection() {
	$connection = new \stdClass();

	$GLOBALS['database_sessions']['database:3306:cacti']         = $connection;
	$GLOBALS['database_details'][cacti_object_hash($connection)] = [
		'database_conn'     => $connection,
		'database_hostname' => 'database',
		'database_port'     => 3306,
		'database_default'  => 'cacti',
	];

	return $connection;
}

const DB_CLOSE_FORGETS_GLOBALS = [
	'database_hostname',
	'database_port',
	'database_default',
	'database_persist',
	'database_sessions',
	'database_details',
	'error_logged',
];

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('database_details', 'database_persist', 'error_logged');
});

beforeEach(function () {
	// later tests use the real connection globals, so restore them afterwards
	$GLOBALS['db_close_forgets_saved'] = [];

	foreach (DB_CLOSE_FORGETS_GLOBALS as $name) {
		if (array_key_exists($name, $GLOBALS)) {
			$GLOBALS['db_close_forgets_saved'][$name] = $GLOBALS[$name];
		}
	}

	$GLOBALS['database_hostname']         = 'database';
	$GLOBALS['database_port']             = 3306;
	$GLOBALS['database_default']          = 'cacti';
	$GLOBALS['database_persist']          = false;
	$GLOBALS['database_sessions']         = [];
	$GLOBALS['database_details']          = [];
	$GLOBALS['error_logged']              = [];
	$GLOBALS['db_close_forgets_executed'] = [];
});

afterEach(function () {
	foreach (DB_CLOSE_FORGETS_GLOBALS as $name) {
		if (array_key_exists($name, $GLOBALS['db_close_forgets_saved'])) {
			$GLOBALS[$name] = $GLOBALS['db_close_forgets_saved'][$name];
		} else {
			unset($GLOBALS[$name]);
		}
	}

	unset($GLOBALS['db_close_forgets_saved'], $GLOBALS['db_close_forgets_executed']);
});

test('closing the default connection forgets its details (#9080)', function () {
	$connection = register_connection();
	$reference  = \WeakReference::create($connection);
	unset($connection);

	expect(db_close())->toBeTrue()
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBeNull()
		->and($GLOBALS['database_details'])->toBe([])
		->and($GLOBALS['db_close_forgets_executed'])->toBe(['KILL CONNECTION CONNECTION_ID()'])
		// nothing else holds the closed connection, so PHP can free it
		->and($reference->get())->toBeNull();
});

test('closing an explicitly passed connection forgets its details (#9080)', function () {
	$connection                                                  = new \stdClass();
	$GLOBALS['database_details'][cacti_object_hash($connection)] = ['database_conn' => $connection, 'database_hostname' => 'remote'];
	$reference                                                   = \WeakReference::create($connection);

	expect(db_close($connection))->toBeTrue()
		->and($connection)->toBeNull()
		->and($GLOBALS['database_details'])->toBe([])
		->and($reference->get())->toBeNull();
});

test('closing a cached explicit connection keeps its reconnect details (#9080)', function () {
	$remote = new \stdClass();
	$hash   = cacti_object_hash($remote);

	$GLOBALS['database_sessions']['remote:3306:cacti'] = $remote;
	$GLOBALS['database_details'][$hash]                = ['database_conn' => $remote, 'database_hostname' => 'remote'];

	expect(db_close($remote))->toBeTrue()
		->and($GLOBALS['database_details'][$hash]['database_hostname'] ?? null)->toBe('remote');
});

test('repeated reconnects do not accumulate connection details (#9080)', function () {
	for ($i = 0; $i < 50; $i++) {
		register_connection();
		db_close();
	}

	expect($GLOBALS['database_details'])->toBe([]);
});

test('closing the default connection keeps the details of other connections (#9080)', function () {
	$other                                                  = new \stdClass();
	$GLOBALS['database_details'][cacti_object_hash($other)] = ['database_conn' => $other, 'database_hostname' => 'remote'];

	register_connection();
	db_close();

	expect($GLOBALS['database_details'])->toHaveCount(1)
		->and($GLOBALS['database_details'][cacti_object_hash($other)]['database_hostname'])->toBe('remote');
});

test('closing with no default connection changes nothing (#9080)', function () {
	$other                                                  = new \stdClass();
	$GLOBALS['database_details'][cacti_object_hash($other)] = ['database_conn' => $other];
	// an earlier db_close() leaves the session slot null
	$GLOBALS['database_sessions']['database:3306:cacti'] = null;

	expect(db_close())->toBeFalse()
		->and($GLOBALS['database_details'])->toHaveCount(1);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
