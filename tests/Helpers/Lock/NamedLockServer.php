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
 * A sqlite connection that reports itself as MySQL and answers the named
 * lock functions, so the named lock backend runs in unit tests. The lock
 * table is shared by every instance, which lets two instances stand in for
 * two server connections.
 */
// PHP 8.4 added Pdo\Sqlite::createFunction() and PHP 8.5 deprecates
// PDO::sqliteCreateFunction(), so extend the SQLite subclass from PHP 8.4 on.
// Check the version, not the class: a polyfill defines Pdo\Sqlite on PHP 8.3.
if (!class_exists(NamedLockServerConnection::class, false)) {
	class_alias(PHP_VERSION_ID >= 80400 ? \Pdo\Sqlite::class : PDO::class, NamedLockServerConnection::class);
}

final class NamedLockServer extends NamedLockServerConnection {
	/** @var array<string, int> lock name => owning connection */
	public static array $owners = [];

	private static int $connections = 0;

	public readonly int $connection;

	/** @var list<array{string, int}> GET_LOCK calls as [name, timeout] */
	public array $requests = [];

	/** @var list<string> */
	public array $statements = [];

	public ?int $forcedAnswer = null;

	public bool $answersNull = false;

	public bool $isGone = false;

	public ?string $schema = 'cacti_main';

	public function __construct() {
		parent::__construct('sqlite::memory:');

		$this->connection = ++self::$connections;
		// MySQL with emulated prepares returns every value as a string.
		$this->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
		$define = PHP_VERSION_ID >= 80400 ? $this->createFunction(...) : $this->sqliteCreateFunction(...);
		$define('CONNECTION_ID', fn () : int => $this->connection, 0);
		$define('DATABASE', fn () : ?string => $this->schema, 0);
		$define('GET_LOCK', $this->getLock(...), 2);
		$define('RELEASE_LOCK', $this->releaseLock(...), 1);
		$define('IS_USED_LOCK', static fn (string $name) : ?int => self::$owners[$name] ?? null, 1);
	}

	#[\Override]
	public function getAttribute(int $attribute) : mixed {
		return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
	}

	#[\Override]
	public function prepare(string $query, array $options = []) : \PDOStatement|false {
		$this->statements[] = $query;

		if ($this->isGone) {
			throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
		}

		return parent::prepare($query, $options);
	}

	public function getLock(string $name, int $timeout) : ?int {
		$this->requests[] = [$name, $timeout];

		if ($this->answersNull) {
			return null;
		}

		if ($this->forcedAnswer !== null) {
			return $this->forcedAnswer;
		}

		if ((self::$owners[$name] ?? $this->connection) !== $this->connection) {
			return 0;
		}

		self::$owners[$name] = $this->connection;

		return 1;
	}

	public function releaseLock(string $name) : ?int {
		if ((self::$owners[$name] ?? null) !== $this->connection) {
			return 0;
		}

		unset(self::$owners[$name]);

		return 1;
	}
}
