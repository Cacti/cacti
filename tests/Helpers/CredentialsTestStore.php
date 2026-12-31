<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * An in-memory credentials store for the lib/credentials.php tests.  The real
 * database helpers run against sqlite, and the secret key is seeded through
 * the CLI settings cache so cacti_encrypt_secret() never touches a database.
 */

require_once __DIR__ . '/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/lib/credentials.php';

if (!function_exists('credentials_test_open_store')) {
	function credentials_test_open_store() : FakeMySQLPDO {
		global $config, $database_sessions, $database_hostname, $database_port, $database_default;

		$pdo = new FakeMySQLPDO();

		$pdo->exec("CREATE TABLE credentials (
			id INTEGER PRIMARY KEY,
			name TEXT NOT NULL DEFAULT '',
			description TEXT NOT NULL DEFAULT '',
			type TEXT NOT NULL DEFAULT '',
			provider_id INTEGER NOT NULL DEFAULT 0,
			user_id INTEGER NOT NULL DEFAULT 0,
			enabled TEXT NOT NULL DEFAULT 'on',
			properties TEXT NOT NULL DEFAULT '',
			create_date TEXT NOT NULL DEFAULT '2026-01-01 00:00:00',
			last_updated TEXT NOT NULL DEFAULT '2026-01-01 00:00:00')");

		$pdo->exec("CREATE TABLE credential_providers (
			id INTEGER PRIMARY KEY,
			name TEXT NOT NULL DEFAULT '',
			description TEXT NOT NULL DEFAULT '',
			type TEXT NOT NULL DEFAULT '',
			enabled TEXT NOT NULL DEFAULT 'on',
			properties TEXT NOT NULL DEFAULT '',
			create_date TEXT NOT NULL DEFAULT '2026-01-01 00:00:00',
			last_updated TEXT NOT NULL DEFAULT '2026-01-01 00:00:00')");

		$database_sessions["$database_hostname:$database_port:$database_default"] = $pdo;

		$GLOBALS['credentials_test_saved_key'] = $config[OPTIONS_CLI]['secret_encryption_key'] ?? null;

		$config[OPTIONS_CLI]['secret_encryption_key'] = base64_encode(str_repeat('k', 32));

		unset($GLOBALS['__credentials_test_drivers'], $GLOBALS['__credentials_provider_registry']);
		credentials_provider_flush_cache();

		return $pdo;
	}

	function credentials_test_close_store() : void {
		global $config, $database_sessions, $database_hostname, $database_port, $database_default;

		unset($database_sessions["$database_hostname:$database_port:$database_default"]);

		if ($GLOBALS['credentials_test_saved_key'] === null) {
			unset($config[OPTIONS_CLI]['secret_encryption_key']);
		} else {
			$config[OPTIONS_CLI]['secret_encryption_key'] = $GLOBALS['credentials_test_saved_key'];
		}

		unset($GLOBALS['__credentials_test_drivers'], $GLOBALS['__credentials_provider_registry']);
		credentials_provider_flush_cache();
	}

	/**
	 * @param array<string, mixed> $row
	 */
	function credentials_test_insert(FakeMySQLPDO $pdo, string $table, array $row) : void {
		$columns = array_keys($row);

		$statement = $pdo->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
		$statement->execute(array_values($row));
	}
}
