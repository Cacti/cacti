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

declare(strict_types = 1);

namespace Cacti\Tests\Helpers\Lock;

use PDO;

/**
 * The disposable database the lock integration and behaviour tests use.
 */
final class TestDatabase {
	/**
	 * Connection settings, or null when the tests run without a database.
	 *
	 * @return array{dsn: string, user: string, password: string}|null
	 */
	public static function settings() : ?array {
		$dsn  = getenv('CACTI_LOCK_DB_DSN');
		$file = getenv('CACTI_LOCK_DB_PASSWORD_FILE');

		if ($dsn === false || $dsn === '' || $file === false || !is_readable($file)) {
			return null;
		}

		return ['dsn' => $dsn, 'user' => (string) getenv('CACTI_LOCK_DB_USER'), 'password' => trim((string) file_get_contents($file))];
	}

	public static function connect() : PDO {
		$db = self::settings() ?? throw new \RuntimeException('No lock test database');

		return new PDO($db['dsn'], $db['user'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}
}
