<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

test('the timeout sweep ages each row in SQL and ends only the process that registered it', function () {
	$output = [];
	$status = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/Core/Poller/TimeoutKillRegisteredAgeMariaDb.php') . ' 2>&1', $output, $status);
	expect($status)->toBe(0, implode("\n", $output));
	expect(json_decode(implode("\n", $output), true))->toBe(['passed' => 7]);
})->skip(!getenv('PROCESS_DB_HOST') || !is_dir('/proc/self') || !function_exists('posix_kill'), 'Set PROCESS_DB_HOST to a disposable server with CREATE DATABASE permission; needs Linux procfs and posix');
