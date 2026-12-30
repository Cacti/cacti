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

namespace Cacti\Lock\Backend;

use Cacti\Lock\Exception\LockMisuse;
use PDOException;

/**
 * The SQL each supported database needs for the lock table.
 *
 * A claim is one statement: it inserts the row, or, when the row exists,
 * hands it to the claimant only if the claimant already owns it or its
 * lease has ended. The server clock is used throughout so that hosts with
 * different clocks agree.
 */
enum SqlDialect : string {
	case MySql  = 'mysql';
	case Sqlite = 'sqlite';

	public static function forDriver(string $driver) : self {
		return self::tryFrom($driver) ?? throw new LockMisuse(sprintf('Database locks support MySQL, MariaDB and SQLite, not "%s".', $driver));
	}

	/**
	 * The current Unix time on the server, in whole seconds.
	 */
	public function now() : string {
		return match ($this) {
			self::MySql  => 'UNIX_TIMESTAMP()',
			self::Sqlite => "CAST(strftime('%s', 'now') AS INTEGER)",
		};
	}

	/**
	 * The claim statement; claimValues() gives its parameters.
	 *
	 * On MySQL/MariaDB the row is updated with the claim's own values bound
	 * again rather than VALUES(), which MySQL deprecates. The token is
	 * assigned first and both assignments test the same condition, so the
	 * result is the same whether the server applies them one after the
	 * other (the default) or simultaneously (MariaDB SIMULTANEOUS_ASSIGNMENT):
	 * once the token is set, "key_token = ?" holds exactly when the condition
	 * held before.
	 */
	public function claim(string $table) : string {
		$now    = $this->now();
		$insert = "INSERT INTO $table (key_id, key_token, key_expiration) VALUES (?, ?, $now + ?)";

		return match ($this) {
			self::MySql => $insert . ' ON DUPLICATE KEY UPDATE'
				. " key_token = IF(key_token = ? OR key_expiration <= $now, ?, key_token),"
				. " key_expiration = IF(key_token = ? OR key_expiration <= $now, $now + ?, key_expiration)",
			self::Sqlite => $insert . ' ON CONFLICT (key_id) DO UPDATE SET key_token = excluded.key_token, key_expiration = excluded.key_expiration'
				. " WHERE $table.key_token = excluded.key_token OR $table.key_expiration <= $now",
		};
	}

	/**
	 * The parameters of claim() for a key id, token and lease in seconds.
	 *
	 * @return list<int|string>
	 */
	public function claimValues(string $id, string $token, int $seconds) : array {
		return match ($this) {
			self::MySql  => [$id, $token, $seconds, $token, $token, $token, $seconds],
			self::Sqlite => [$id, $token, $seconds],
		};
	}

	/**
	 * The lock table. On MySQL/MariaDB tokens compare case-sensitively
	 * (utf8mb4_bin), since two tokens may differ only in case. An existing
	 * table keeps its collation; nothing is migrated.
	 */
	public function createTable(string $table) : string {
		return match ($this) {
			self::MySql => "CREATE TABLE IF NOT EXISTS $table (key_id varchar(64) NOT NULL, key_token varchar(44) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,"
				. " key_expiration int(10) unsigned NOT NULL, PRIMARY KEY (key_id)) ENGINE=InnoDB COMMENT='Cacti locks'",
			self::Sqlite => "CREATE TABLE IF NOT EXISTS $table (key_id VARCHAR(64) NOT NULL PRIMARY KEY, key_token VARCHAR(44) NOT NULL, key_expiration INTEGER NOT NULL)",
		};
	}

	public function isMissingTable(PDOException $error) : bool {
		return match ($this) {
			self::MySql  => $error->getCode() === '42S02',
			self::Sqlite => str_contains($error->getMessage(), 'no such table'),
		};
	}
}
