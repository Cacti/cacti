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

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

function db_connect_charset_test_connect(): mixed {
	if (!extension_loaded('pdo_mysql')) {
		return false;
	}

	return db_connect_real(
		getenv('CACTI_TEST_DB_HOST') ?: '127.0.0.1',
		getenv('CACTI_TEST_DB_USER') ?: 'cacti',
		getenv('CACTI_TEST_DB_PASS') ?: 'cacti',
		getenv('CACTI_TEST_DB_NAME') ?: 'cacti',
		'mysql',
		(int) (getenv('CACTI_TEST_DB_PORT') ?: 3306),
		1
	);
}

it('opens the connection with the utf8mb4 character set', function () {
	$conn = db_connect_charset_test_connect();

	if (!is_object($conn)) {
		// Known only after connecting to the database.
		test()->markTestSkipped('no reachable MySQL/MariaDB connection; set CACTI_TEST_DB_* to run this test.');
	}

	$session = $conn->query('SELECT @@character_set_client, @@character_set_connection, @@character_set_results')->fetch(PDO::FETCH_NUM);

	expect($session)->toBe(['utf8mb4', 'utf8mb4', 'utf8mb4']);
});

it('stores and returns a four byte character unchanged', function () {
	$conn = db_connect_charset_test_connect();

	if (!is_object($conn)) {
		// Known only after connecting to the database.
		test()->markTestSkipped('no reachable MySQL/MariaDB connection; set CACTI_TEST_DB_* to run this test.');
	}

	// U+1F600 needs four bytes in UTF-8.  A utf8mb3 connection stores it as '????'.
	$value = "core-sw \u{1F600} \u{00E9} \u{4E2D}";

	$conn->exec('CREATE TEMPORARY TABLE db_connect_charset_test (value varchar(64) NOT NULL) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
	$conn->prepare('INSERT INTO db_connect_charset_test (value) VALUES (?)')->execute([$value]);

	$row = $conn->query('SELECT value, HEX(value) AS hex FROM db_connect_charset_test')->fetch(PDO::FETCH_ASSOC);

	expect($row['value'])->toBe($value)
		->and($row['hex'])->toBe(strtoupper(bin2hex($value)));
});
