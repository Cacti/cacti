<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// CACTI_TEST_DB_HOST/PORT/USER/PASS select a disposable MariaDB server.
// The account needs CREATE DATABASE; the fixture removes its unique database.
test('bound IN lists and string values select the same rows against MariaDB', function () : void {
	$output = [];
	$status = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/BindSqlValues.php') . ' 2>&1', $output, $status);
	expect($status)->toBe(0, implode("\n", $output));
	expect(json_decode(implode("\n", $output), true))->toBe(['passed' => 13]);
})->skip(getenv('CACTI_BIND_REAL_DB') !== '1', 'Set CACTI_BIND_REAL_DB=1 with CACTI_TEST_DB_* to run the MariaDB proof');
