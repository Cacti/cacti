<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 4) . '/lib/poller.php';

test('filtered replication classes perform no full-table reads or writes', function (string $class) : void {
	global $database_sessions, $database_hostname, $database_port, $database_default, $database_total_queries;

	$saved_sessions = $database_sessions;
	$queries_before = $database_total_queries;
	$sentinel       = new Cacti_TestDbSentinel();

	try {
		$database_sessions["$database_hostname:$database_port:$database_default"] = $sentinel;

		replicate_out_full_tables($sentinel, $class, 2);

		expect($database_total_queries)->toBe($queries_before);
	} finally {
		$database_sessions      = $saved_sessions;
		$database_total_queries = $queries_before;
	}
})->with(['data', 'settings']);
