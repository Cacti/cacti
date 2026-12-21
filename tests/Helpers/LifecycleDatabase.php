<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Disposable MariaDB database for the device, graph and data source lifecycle
 * probes. PROCESS_DB_*, BOOST_DB_* or else FILTER_DB_* (HOST, PORT, USER,
 * PASSWORD) select a server where the account may create a database. The tables are created from
 * cacti.sql, so the probes run against the installer schema, and the database
 * is dropped when the probe exits.
 */

function lifecycle_db_env(string $name) : string {
	return (string) (getenv('PROCESS_DB_' . $name) ?: (getenv('BOOST_DB_' . $name) ?: (getenv('FILTER_DB_' . $name) ?: '')));
}

function lifecycle_db_available() : bool {
	return lifecycle_db_env('HOST') !== '';
}

/**
 * Create the database, point lib/database.php at it and create the tables.
 *
 * @param string   $root   The Cacti source root.
 * @param string[] $tables The cacti.sql tables to create.
 */
function lifecycle_db_open(string $root, array $tables) : PDO {
	$host = lifecycle_db_env('HOST');
	$port = lifecycle_db_env('PORT') ?: '3306';
	$name = 'cacti_lifecycle_' . bin2hex(random_bytes(8));
	$pdo  = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", lifecycle_db_env('USER') ?: 'root', lifecycle_db_env('PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

	$pdo->exec("CREATE DATABASE `$name`"); // NOSONAR: the name is generated above from random_bytes(), not input
	$pdo->exec("USE `$name`"); // NOSONAR: the name is generated above from random_bytes(), not input

	register_shutdown_function(static function () use ($pdo, $name) : void {
		$pdo->exec("DROP DATABASE IF EXISTS `$name`"); // NOSONAR: the name is generated above from random_bytes(), not input
	});

	$GLOBALS['database_hostname']      = $host;
	$GLOBALS['database_port']          = $port;
	$GLOBALS['database_default']       = $name;
	$GLOBALS['database_total_queries'] = 0;
	$GLOBALS['database_sessions']      = ["$host:$port:$name" => $pdo];

	$schema = file_get_contents($root . '/cacti.sql');

	foreach ($tables as $table) {
		if (preg_match('/^CREATE TABLE `?' . preg_quote($table, '/') . '`? \(.*?^\)[^;]*;/ms', $schema, $match) !== 1) {
			throw new RuntimeException("Cannot find the $table table in cacti.sql");
		}

		$pdo->exec($match[0]);
	}

	return $pdo;
}
