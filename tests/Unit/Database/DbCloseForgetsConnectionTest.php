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

namespace DbCloseForgetsConnectionTest;

function cacti_object_hash($object) {
	return spl_object_hash($object);
}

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

	$GLOBALS['database_sessions']['database:3306:cacti'] = $connection;
	$GLOBALS['database_details'][spl_object_hash($connection)] = array(
		'database_conn'     => $connection,
		'database_hostname' => 'database',
		'database_port'     => 3306,
		'database_default'  => 'cacti',
	);

	return $connection;
}

beforeEach(function () {
	$GLOBALS['database_hostname'] = 'database';
	$GLOBALS['database_port']     = 3306;
	$GLOBALS['database_default']  = 'cacti';
	$GLOBALS['database_sessions'] = array();
	$GLOBALS['database_details']  = array();
	$GLOBALS['error_logged']      = array();
});

test('closing the default connection forgets its details', function () {
	$connection = register_connection();
	$reference  = \WeakReference::create($connection);
	unset($connection);

	expect(db_close())->toBeTrue()
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBeNull()
		->and($GLOBALS['database_details'])->toBe(array())
		// Nothing else holds the closed connection, so PHP can free it.
		->and($reference->get())->toBeNull();
});

test('repeated reconnects do not accumulate connection details', function () {
	for ($i = 0; $i < 50; $i++) {
		register_connection();
		db_close();
	}

	expect($GLOBALS['database_details'])->toBe(array());
});

test('closing the default connection keeps the details of other connections', function () {
	$other = new \stdClass();
	$GLOBALS['database_details'][spl_object_hash($other)] = array('database_conn' => $other, 'database_hostname' => 'remote');

	register_connection();
	db_close();

	expect($GLOBALS['database_details'])->toHaveCount(1)
		->and($GLOBALS['database_details'][spl_object_hash($other)]['database_hostname'])->toBe('remote');
});

test('closing with no default connection changes nothing', function () {
	$other = new \stdClass();
	$GLOBALS['database_details'][spl_object_hash($other)] = array('database_conn' => $other);
	// An earlier db_close() leaves the session slot null.
	$GLOBALS['database_sessions']['database:3306:cacti'] = null;

	expect(db_close())->toBeFalse()
		->and($GLOBALS['database_details'])->toHaveCount(1);
});

test('closing a connection notes it when connection debugging is on', function () {
	$saved  = $GLOBALS['config'] ?? null;
	$log    = tempnam(sys_get_temp_dir(), 'cacti-db-close-');
	$before = ini_set('error_log', $log);

	$GLOBALS['config']['DEBUG_SQL_CONNECT'] = true;

	try {
		register_connection();
		db_close();
	} finally {
		ini_set('error_log', $before);
		$GLOBALS['config'] = $saved;
		$logged            = file_get_contents($log);
		unlink($log);
	}

	expect($logged)->toContain('NOTE: Disconnecting from database:3306/cacti.');
});
