<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/** Open an in-memory SQLite connection using the driver-specific PDO class when available. */
function cacti_test_sqlite_connection(array $options = []) : PDO {
	$driver = 'Pdo\\Sqlite';

	if (class_exists($driver) && is_callable([$driver, 'connect'])) {
		return $driver::connect('sqlite::memory:', null, null, $options);
	}

	return new PDO('sqlite::memory:', null, null, $options);
}

/** Register a SQLite function without calling the deprecated PDO alias on PHP 8.5+. */
function cacti_test_sqlite_create_function(PDO $connection, string $name, callable $callback, int $arguments = -1) : void {
	$method = method_exists($connection, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
	$connection->{$method}($name, $callback, $arguments);
}
