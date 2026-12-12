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

namespace Cacti\Tests\Helpers\RateLimiter;

use PDO;

/**
 * Connects to the disposable MariaDB database used by the rate limiter
 * integration tests.
 *
 * CACTI_RATELIMIT_DB_HOST, _PORT, _USER and _NAME locate it; the password
 * comes from CACTI_RATELIMIT_DB_PASS or from the file named by
 * CACTI_RATELIMIT_DB_PASS_FILE, so it never has to appear on a command line.
 * Without those, the server the changed-coverage workflows already provide
 * (CACTI_DQ_DB_*) is used. The database name must start with
 * cacti_ratelimit_ because the tests drop and recreate tables in it; it is
 * created when missing.
 */
final class TestDatabase {
	/** Key secret shared by every test client, as one installation shares its own. */
	public const string SECRET = 'cacti rate limiter test secret';

	public static function configured() : bool {
		return self::setting('HOST') !== '';
	}

	public static function serverDsn() : string {
		return sprintf('mysql:host=%s;port=%d;charset=utf8mb4', self::setting('HOST'), (int) (self::setting('PORT') ?: 3306));
	}

	public static function username() : string {
		return self::setting('USER') ?: 'root';
	}

	public static function name() : string {
		$name = getenv('CACTI_RATELIMIT_DB_NAME') ?: 'cacti_ratelimit_test';

		if (preg_match('/^cacti_ratelimit_[a-z0-9_]+$/D', $name) !== 1) {
			throw new \RuntimeException('The rate limiter tests only run against a cacti_ratelimit_ database.');
		}

		return self::scoped($name);
	}

	/**
	 * $name for this test process: under pest --parallel each process has a
	 * TEST_TOKEN and gets databases of its own, since the tests drop tables.
	 */
	public static function scoped(string $name) : string {
		$token = getenv('TEST_TOKEN');

		if (!is_string($token) || preg_match('/^[0-9]+$/D', $token) !== 1 || str_ends_with($name, '_p' . $token)) {
			return $name;
		}

		return $name . '_p' . $token;
	}

	public static function connect() : PDO {
		return self::connectTo(self::name());
	}

	/**
	 * Connect to a cacti_ratelimit_ database, creating it with $collation as
	 * its default when it is missing.
	 */
	public static function connectTo(string $name, string $collation = '') : PDO {
		if (preg_match('/^cacti_ratelimit_[a-z0-9_]+$/D', $name) !== 1 || preg_match('/^[a-z0-9_]*$/D', $collation) !== 1) {
			throw new \RuntimeException('The rate limiter tests only run against a cacti_ratelimit_ database.');
		}

		$password = self::password();
		$server   = self::serverDsn();
		$user     = self::username();
		$options  = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5];

		(new PDO($server, $user, $password, $options))->exec('CREATE DATABASE IF NOT EXISTS ' . $name . ($collation !== '' ? ' COLLATE ' . $collation : ''));

		return new PDO($server . ';dbname=' . $name, $user, $password, $options);
	}

	/**
	 * Create a cacti.sql table, exactly as cacti.sql defines it, in place of
	 * any table of that name.
	 */
	public static function createCactiTable(PDO $pdo, string $table) : void {
		$sql = (string) file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');

		if (preg_match('/^CREATE TABLE `' . preg_quote($table, '/') . '` \(.*?;$/ms', $sql, $match) !== 1) {
			throw new \RuntimeException('cacti.sql does not define ' . $table . '.');
		}

		$pdo->exec('DROP TABLE IF EXISTS ' . $table);
		$pdo->exec($match[0]);
	}

	public static function password() : string {
		$file = getenv('CACTI_RATELIMIT_DB_PASS_FILE');

		return $file !== false && $file !== '' ? trim((string) file_get_contents($file)) : (getenv('CACTI_RATELIMIT_DB_PASS') ?: (string) getenv('CACTI_DQ_DB_PASSWORD'));
	}

	private static function setting(string $name) : string {
		return (string) (getenv('CACTI_RATELIMIT_DB_' . $name) ?: getenv('CACTI_DQ_DB_' . $name));
	}

	/** The CREATE TABLE statement for rate_limiter_state exactly as cacti.sql has it. */
	public static function freshSchema() : string {
		$sql = (string) file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');

		if (preg_match('/^CREATE TABLE `rate_limiter_state` \(.*?;$/ms', $sql, $match) !== 1) {
			throw new \RuntimeException('cacti.sql does not define rate_limiter_state.');
		}

		return $match[0];
	}

	public static function createTable(PDO $pdo) : void {
		$pdo->exec('DROP TABLE IF EXISTS rate_limiter_state');
		$pdo->exec(self::freshSchema());
	}
}
