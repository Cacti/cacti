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

require_once dirname(__DIR__, 3) . '/lib/database.php';

/*
 * A remote Data Collector opens its local database first and the main one
 * second.  The session settings db_connect_real() makes belong on the
 * connection it opens, not on whichever one is the default.
 */
it('sets the SQL mode on the connection it opens, not on the default connection', function () {
	global $database_hostname, $database_port, $database_default;

	if (!extension_loaded('pdo_mysql')) {
		test()->markTestSkipped('pdo_mysql is not loaded.');
	}

	$host = getenv('CACTI_TEST_DB_HOST') ?: '127.0.0.1';
	$user = getenv('CACTI_TEST_DB_USER') ?: 'cacti';
	$pass = getenv('CACTI_TEST_DB_PASS') ?: 'cacti';
	$name = getenv('CACTI_TEST_DB_NAME') ?: 'cacti';
	$port = (int) (getenv('CACTI_TEST_DB_PORT') ?: 3306);

	$saved = array($database_hostname, $database_port, $database_default);

	$default = db_connect_real($host, $user, $pass, $name, 'mysql', $port, 1);

	if (!is_object($default)) {
		test()->markTestSkipped('no reachable MySQL/MariaDB connection; set CACTI_TEST_DB_* to run this test.');
	}

	$database_hostname = $host;
	$database_port     = $port;
	$database_default  = $name;

	// db_connect_real() hands later tests this cached connection, so its mode is put back afterwards
	$mode = $default->query('SELECT @@SESSION.sql_mode')->fetchColumn();

	try {
		$default->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");

		$second = db_connect_real($host, $user, $pass, 'information_schema', 'mysql', $port, 1);

		expect(explode(',', $second->query('SELECT @@SESSION.sql_mode')->fetchColumn()))
			->toContain('ALLOW_INVALID_DATES')
			->not->toContain('STRICT_TRANS_TABLES');

		expect($default->query('SELECT @@SESSION.sql_mode')->fetchColumn())->toBe('STRICT_TRANS_TABLES');
	} finally {
		$default->prepare('SET SESSION sql_mode = ?')->execute(array($mode));

		list($database_hostname, $database_port, $database_default) = $saved;
	}
});
