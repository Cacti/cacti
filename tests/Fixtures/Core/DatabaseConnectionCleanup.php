<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\DatabaseConnectionCleanup;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Issue #9080: db_close() must forget a closed connection's details, which hold
 * a reference to it, unless a session slot still owns the handle and can hand it
 * out again.  db_insert_batch() asks only a PDO handle whether it is inside a
 * transaction.
 */

class_alias(\PDO::class, __NAMESPACE__ . '\\PDO');

$root = dirname(__DIR__, 3);

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function cacti_object_hash(object $object) : string {
	return spl_object_hash($object);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
	$GLOBALS['fixture_logs'][] = $message;
}

function db_execute(string $sql, bool $log = true, mixed $db_conn = false) : bool {
	$GLOBALS['fixture_executed'][] = $sql;

	return true;
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false, string $function = '') : bool {
	$GLOBALS['fixture_executed'][]                       = [$sql, $log];
	$GLOBALS['affected_rows'][spl_object_hash($db_conn)] = 1;

	return $GLOBALS['fixture_execute_result'];
}

function db_format_qualified_identifier(string $table) : string|false {
	return '`' . $table . '`';
}

function db_is_safe_identifier(string $name) : bool {
	return preg_match('/^[a-z_]+$/', $name) === 1;
}

\cacti_fixture_source_function($root . '/lib/database.php', 'db_close', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/database.php', 'db_current_connection', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/database.php', 'db_insert_batch', __NAMESPACE__);

global $database_sessions, $database_details, $database_hostname, $database_port, $database_default, $database_persist, $error_logged, $config;

$config            = [];
$database_hostname = 'database';
$database_port     = 3306;
$database_default  = 'cacti';
$database_persist  = false;

function register_connection(string $slot) : object {
	$connection = new \stdClass();

	$GLOBALS['database_sessions'][$slot]                       = $connection;
	$GLOBALS['database_details'][spl_object_hash($connection)] = ['database_conn' => $connection, 'database_hostname' => $slot];

	return $connection;
}

// closing the default connection releases its details and the connection itself
$database_sessions = [];
$database_details  = [];
$error_logged      = [];
$connection        = register_connection('database:3306:cacti');
$reference         = \WeakReference::create($connection);
unset($connection);
check(db_close() === true, 'default connection closed');
check($database_details === [] && $reference->get() === null, 'default connection details released');

// an explicit handle that no session slot owns is released too
$remote                                     = new \stdClass();
$database_details[spl_object_hash($remote)] = ['database_conn' => $remote, 'database_hostname' => 'remote'];
$reference                                  = \WeakReference::create($remote);
check(db_close($remote) === true && $remote === null, 'explicit connection closed');
check($database_details === [] && $reference->get() === null, 'explicit connection details released');

// a cached remote handle keeps its details so a reconnect reaches the same server
$remote = register_connection('remote:3306:cacti');
$hash   = spl_object_hash($remote);
check(db_close($remote) === true, 'cached connection closed');
check(($database_details[$hash]['database_hostname'] ?? '') === 'remote:3306:cacti', 'cached connection keeps its details');

// db_insert_batch() asks only a PDO handle about an open transaction
$GLOBALS['fixture_execute_result'] = false;
$GLOBALS['fixture_logs']           = [];
$GLOBALS['fixture_executed']       = [];
$plain                             = new \stdClass();
check(db_insert_batch('host', ['id'], [[1]], 200, false, [], true, $plain) === false, 'batch on a plain handle fails');
check($GLOBALS['fixture_executed'][0][1] === true && $GLOBALS['fixture_logs'] === [], 'outside a transaction the statement logs its own error');

if (extension_loaded('pdo_sqlite')) {
	$pdo = new \PDO('sqlite::memory:');
	$pdo->beginTransaction();
	$GLOBALS['fixture_executed'] = [];
	check(db_insert_batch('host', ['id'], [[1]], 200, false, [], true, $pdo) === false, 'batch inside a transaction fails');
	check($GLOBALS['fixture_executed'][0][1] === false && count($GLOBALS['fixture_logs']) === 1, 'inside a transaction the batch logs instead of retrying');
}

print json_encode(['passed' => 'database-connection-cleanup'], JSON_THROW_ON_ERROR) . "\n";
