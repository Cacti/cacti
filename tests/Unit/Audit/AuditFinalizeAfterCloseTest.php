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
 * to reach the server again on a connection of its own.
 */

namespace AuditFinalizeAfterCloseTest;

function cacti_object_hash($object) {
	return spl_object_hash($object);
}

function db_execute($sql, $log = true, $db_conn = false) {
	if ($sql === 'KILL CONNECTION CONNECTION_ID()' && is_object($db_conn)) {
		$db_conn->killed = true;
	}

	return true;
}

function db_connect_real($device, $user, $pass, $db_name, $db_type = 'mysql', $port = 3306, $retries = 20,
	$db_ssl = false, $db_ssl_key = '', $db_ssl_cert = '', $db_ssl_ca = '', $db_ssl_capath = '',
	$db_ssl_verify_server_cert = true, $persist = false) {
	$GLOBALS['audit_close_connects'][] = [$device, $user, $pass, $db_name, $port, $persist];

	if (!empty($GLOBALS['audit_close_unreachable'])) {
		return false;
	}

	$connection = register_connection($device, $port, $db_name);

	// db_connect_real() checks the schema on the default connection
	$GLOBALS['audit_close_schema_checked'][] = default_connection() === $connection;

	return $connection;
}

function default_connection() {
	return $GLOBALS['database_sessions'][$GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default']] ?? null;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP') {
	$GLOBALS['audit_close_logs'][] = $message;
}

function audit_finalize_request($id, $started_at = null, $verifier = null) {
	$connection = default_connection();

	$GLOBALS['audit_close_finalized'][] = [$id, $connection, is_object($connection) && empty($connection->killed)];
}

function extract_function(string $source, string $name): string {
	if (preg_match('/^function ' . $name . '\(.*?^}\R/ms', $source, $matches) !== 1) {
		throw new \RuntimeException("Unable to extract $name() for the audit finalize test.");
	}

	return $matches[0];
}

$root     = dirname(__DIR__, 3);
$database = file_get_contents($root . '/lib/database.php');
$audit    = file_get_contents($root . '/lib/audit.php');

if ($database === false || $audit === false) {
	throw new \RuntimeException('Unable to read the libraries for the audit finalize test.');
}

$code = extract_function($database, 'db_close');

foreach (['audit_default_connection', 'audit_connection_details', 'audit_reconnect', 'audit_finalize_on_connection'] as $name) {
	$code .= extract_function($audit, $name);
}

eval('namespace AuditFinalizeAfterCloseTest;' . $code); // nosemgrep: php.lang.security.eval-use.eval-use

function register_connection($host = 'database', $port = 3306, $name = 'cacti', $recorded = null) {
	$connection = new \stdClass();

	$GLOBALS['database_sessions']["$host:$port:$name"] = $connection;
	$GLOBALS['database_details'][spl_object_hash($connection)] = [
		'database_conn'     => $connection,
		'database_hostname' => $recorded ?? $host,
		'database_username' => 'cactiuser',
		'database_password' => 'secret',
		'database_default'  => $name,
		'database_type'     => 'mysql',
		'database_port'     => $port,
		'database_persist'  => false,
	];

	return $connection;
}

const AUDIT_CLOSE_GLOBALS = [
	'config',
	'database_hostname',
	'database_port',
	'database_default',
	'database_persist',
	'database_sessions',
	'database_details',
	'error_logged',
];

beforeEach(function () {
	$GLOBALS['audit_close_saved'] = [];

	foreach (AUDIT_CLOSE_GLOBALS as $name) {
		if (array_key_exists($name, $GLOBALS)) {
			$GLOBALS['audit_close_saved'][$name] = $GLOBALS[$name];
		}
	}

	$GLOBALS['config']                  = [];
	$GLOBALS['database_hostname']       = 'database';
	$GLOBALS['database_port']           = 3306;
	$GLOBALS['database_default']        = 'cacti';
	$GLOBALS['database_persist']        = false;
	$GLOBALS['database_sessions']       = [];
	$GLOBALS['database_details']        = [];
	$GLOBALS['error_logged']            = [];
	$GLOBALS['audit_close_connects']    = [];
	$GLOBALS['audit_close_finalized']   = [];
	$GLOBALS['audit_close_logs']        = [];
	$GLOBALS['audit_close_unreachable'] = false;
	$GLOBALS['audit_close_schema_checked'] = [];
});

afterEach(function () {
	foreach (AUDIT_CLOSE_GLOBALS as $name) {
		if (array_key_exists($name, $GLOBALS['audit_close_saved'])) {
			$GLOBALS[$name] = $GLOBALS['audit_close_saved'][$name];
		} else {
			unset($GLOBALS[$name]);
		}
	}

	unset($GLOBALS['audit_close_saved'], $GLOBALS['audit_close_connects'], $GLOBALS['audit_close_finalized'],
		$GLOBALS['audit_close_logs'], $GLOBALS['audit_close_unreachable'], $GLOBALS['audit_close_schema_checked']);
});

test('an event captured before the footer closed the connection is finalized on a new one', function () {
	$captured = register_connection();
	$details  = audit_connection_details($captured);

	expect(db_close())->toBeTrue()
		->and($captured->killed)->toBeTrue();

	audit_finalize_on_connection($captured, 5, microtime(true), null, $details);

	[$id, $used, $alive] = $GLOBALS['audit_close_finalized'][0];

	expect($GLOBALS['audit_close_connects'])->toBe([['database', 'cactiuser', 'secret', 'cacti', 3306, false]])
		->and($GLOBALS['audit_close_schema_checked'])->toBe([true])
		->and($id)->toBe(5)
		->and($used)->not->toBe($captured)
		->and($alive)->toBeTrue()
		// the finalizer closes the connection it opened and leaves the slot as it found it
		->and($used->killed)->toBeTrue()
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBeNull()
		->and($GLOBALS['database_details'])->toBe([]);
});

test('an event whose connection is still open is finalized on it without reconnecting', function () {
	$captured = register_connection();

	audit_finalize_on_connection($captured, 6, microtime(true), null, audit_connection_details($captured));

	expect($GLOBALS['audit_close_connects'])->toBe([])
		->and($GLOBALS['audit_close_finalized'])->toBe([[6, $captured, true]])
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBe($captured);
});

test('an event is not finalized and a warning is logged when its database cannot be reached again', function () {
	$captured = register_connection();
	$details  = audit_connection_details($captured);

	db_close();

	$GLOBALS['audit_close_unreachable'] = true;

	audit_finalize_on_connection($captured, 7, microtime(true), null, $details);

	expect($GLOBALS['audit_close_finalized'])->toBe([])
		->and($GLOBALS['audit_close_logs'])->toHaveCount(1)
		->and($GLOBALS['audit_close_logs'][0])->toContain('audit event 7 could not be finalized')
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBeNull();
});

test('a connection without recorded details has none to reconnect with', function () {
	expect(audit_connection_details(null))->toBeNull()
		->and(audit_connection_details(new \stdClass()))->toBeNull();

	$captured = register_connection();

	expect(audit_connection_details($captured))->not->toHaveKey('database_conn')
		->toMatchArray(['database_hostname' => 'database', 'database_default' => 'cacti']);
});

test('a localhost connection on another port is reached again at the address it was opened on', function () {
	$GLOBALS['database_hostname'] = 'localhost';
	$GLOBALS['database_port']     = 3307;

	// db_connect_real() keeps the slot name but records 127.0.0.1 for a TCP port
	$captured = register_connection('localhost', 3307, 'cacti', '127.0.0.1');
	$details  = audit_connection_details($captured);

	db_close();

	audit_finalize_on_connection($captured, 8, microtime(true), null, $details);

	[, $used, $alive] = $GLOBALS['audit_close_finalized'][0];

	expect($GLOBALS['audit_close_connects'][0][0])->toBe('127.0.0.1')
		->and($GLOBALS['audit_close_schema_checked'])->toBe([true])
		->and($alive)->toBeTrue()
		->and($used->killed)->toBeTrue()
		// the default connection names the configured server again
		->and($GLOBALS['database_hostname'])->toBe('localhost')
		->and($GLOBALS['database_port'])->toBe(3307)
		->and($GLOBALS['database_sessions']['localhost:3307:cacti'])->toBeNull()
		->and($GLOBALS['database_sessions']['127.0.0.1:3307:cacti'])->toBeNull();
});

test('a remote collector event is finalized on its local connection after the switch to the main database', function () {
	$local   = register_connection();
	$details = audit_connection_details($local);

	// db_switch_remote_to_main() replaces the slot without closing the local connection
	$main = register_connection();

	audit_finalize_on_connection($local, 9, microtime(true), null, $details);

	expect($GLOBALS['audit_close_connects'])->toBe([])
		->and($GLOBALS['audit_close_finalized'])->toBe([[9, $local, true]])
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBe($main)
		->and(isset($main->killed))->toBeFalse();
});

test('a live connection to the same database is used and left open', function () {
	$captured = register_connection();
	$details  = audit_connection_details($captured);

	db_close();

	$live = register_connection();

	audit_finalize_on_connection($captured, 10, microtime(true), null, $details);

	expect($GLOBALS['audit_close_connects'])->toBe([])
		->and($GLOBALS['audit_close_finalized'])->toBe([[10, $live, true]])
		->and($GLOBALS['database_sessions']['database:3306:cacti'])->toBe($live)
		->and(isset($live->killed))->toBeFalse();
});
