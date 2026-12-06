<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// BIND_DB_HOST/PORT/USER/PASSWORD select a disposable MariaDB server.
// The account needs CREATE DATABASE; the fixture removes its unique database.
test('bound IN lists and string values select the same rows against MariaDB', function () {
	$output = [];
	$status = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/BindSqlValues.php') . ' 2>&1', $output, $status);
	expect($status)->toBe(0, implode("\n", $output));
	expect(json_decode(implode("\n", $output), true))->toBe(['passed' => 50]);
})->skip(!getenv('BIND_DB_HOST'), 'Set BIND_DB_HOST to a disposable MariaDB server');
