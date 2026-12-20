<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace Cacti\Tests\ReplicationFailures;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

const POLLER_VERBOSITY_NONE = 0;

function check(bool $ok, string $message) : void {
	if (!$ok) {
		throw new \RuntimeException($message);
	}
}

// Faults at the database boundary complement the failed INSERT and DELETE
// cases in the two-server fixture. A failed metadata read must not be
// mistaken for an empty source or a remote table we can safely replace.
function db_table_exists(string $table, bool $log = true, mixed $db_conn = false) : bool {
	return $db_conn ? !$GLOBALS['missing'] : $GLOBALS['fault'] !== 'missing source';
}

function db_fetch_assoc(string $sql, bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	check($sql === 'SHOW COLUMNS FROM poller_item', $sql);

	if (!$db_conn && $GLOBALS['fault'] === 'source columns') {
		return false;
	}

	if ($db_conn && $GLOBALS['missing']) {
		return false;
	}

	return $db_conn && $GLOBALS['fault'] === 'short schema'
		? [['Field' => 'local_data_id']]
		: [['Field' => 'local_data_id'], ['Field' => $db_conn && $GLOBALS['fault'] === 'wrong column' ? 'other' : 'rrd_name']];
}

function db_fetch_cell(string $sql, string $col_name = '', bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	check($db_conn === 2 && $sql === 'SELECT COUNT(*) FROM poller_item', $sql);

	return $GLOBALS['missing'] || $GLOBALS['fault'] === 'row count' ? false : 1;
}

function db_fetch_row(string $sql, bool $log = true, mixed $db_conn = false, float $timeout = 0) : bool|array {
	check($sql === 'SHOW CREATE TABLE poller_item' && !$db_conn, $sql);

	return $GLOBALS['fault'] === 'missing DDL' ? false : ['Create Table' => 'CREATE TABLE poller_item (local_data_id int, rrd_name text)'];
}

function db_execute(string $sql, bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	check($db_conn === 2, 'Attempted to change the main server');
	$GLOBALS['writes'][] = $sql;

	return false;
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	check(str_contains($sql, 'FROM processes') && $params === ['psync', 'POLLER:2'], 'Unexpected process query');

	return false;
}

function cacti_log(mixed $string, bool $output = false, string $environ = 'CMDPHP', mixed $level = '') : bool {
	$GLOBALS['logs'][] = $string;

	return true;
}

cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);

foreach (['db_is_safe_identifier', 'db_schema_identifiers_valid'] as $function) {
	cacti_fixture_source_function($root . '/lib/database.php', $function, __NAMESPACE__);
}

foreach (['replicate_log', 'replicate_out_table', 'poller_sync_overlaps'] as $function) {
	cacti_fixture_source_function($root . '/lib/poller.php', $function, __NAMESPACE__);
}

check(poller_sync_overlaps('POLLER:2'), 'A failed registry read allowed a concurrent sync');

$create = 'CREATE TABLE poller_item (local_data_id int, rrd_name text)';

foreach ([
	'missing source' => [],
	'source columns' => [],
	'row count'      => [],
	'missing DDL'    => [],
	'short schema'   => ['DROP TABLE IF EXISTS poller_item'],
	'missing table'  => [$create],
	'wrong column'   => [],
	'truncate'       => ['TRUNCATE TABLE poller_item'],
] as $fault => $expected) {
	$missing = in_array($fault, ['missing DDL', 'missing table'], true);

	foreach ([true, false] as $populated) {
		if (!$populated && !$missing && $fault !== 'truncate') {
			continue;
		}

		$writes = [];
		$data   = $populated ? [['local_data_id' => 17, 'rrd_name' => 'traffic']] : [];
		check(replicate_out_table(2, $data, 'poller_item', 2) === false, "$fault reported success");
		check($writes === $expected, "$fault caused unexpected collector writes");
	}
}

check(str_contains($logs[0] ?? '', 'poller_item'), 'The missing source table was not logged');
print "PASS: replication failures\n";
