<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* replicate_out() hands replicate_out_table() the result of reading a source table.  An empty
 * result clears the collector's copy; a failed read (false) must leave it as it is. */

namespace ReplicateOutTableFailedReadTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const POLLER_VERBOSITY_NONE = 1;

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'replicate_out_table', __NAMESPACE__);

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function db_fetch_row($sql, $log = true, $conn = false) {
	return ['Table' => 'user_auth_group', 'Create Table' => 'CREATE TABLE `user_auth_group` (id int)'];
}

function db_table_exists($table, $log = true, $conn = false) {
	return true;
}

function db_execute($sql, $log = true, $conn = false) {
	$GLOBALS['replicate_sql'][] = $sql;

	return true;
}

function replicate_log($message, $level = POLLER_VERBOSITY_NONE) {
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['replicate_log'][] = $message;
}

beforeEach(function () {
	$GLOBALS['replicate_sql'] = [];
	$GLOBALS['replicate_log'] = [];
});

test('a failed source read leaves the collector table untouched and is logged', function () {
	$data = false;

	replicate_out_table('collector', $data, 'user_auth_group', 2);

	expect($GLOBALS['replicate_sql'])->toBe([])
		->and(implode("\n", $GLOBALS['replicate_log']))->toContain('user_auth_group')
		->and(implode("\n", $GLOBALS['replicate_log']))->toContain('Remote Poller 2');
});

test('an empty source table still clears the collector table', function () {
	$data = [];

	replicate_out_table('collector', $data, 'user_auth_group', 2);

	expect($GLOBALS['replicate_sql'])->toBe(['TRUNCATE TABLE user_auth_group']);
});
