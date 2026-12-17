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
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

class DbAddIndexRecordingPDO extends FakeMySQLPDO {
	public array $alterStatements = [];

	public bool $hasPrimary = false;

	public function prepare(string $query, array $options = []): PDOStatement|false {
		if (str_starts_with(ltrim($query), 'ALTER TABLE')) {
			$this->alterStatements[] = $query;

			return parent::prepare('SELECT 1', $options);
		}

		// sqlite hides the primary key from SHOW KEYS, so report it the way MySQL names it
		if ($this->hasPrimary && preg_match('/^SHOW\s+KEYS\b/i', ltrim($query))) {
			return parent::prepare("SELECT 'PRIMARY' AS Key_name UNION ALL SELECT 'label_idx'", $options);
		}

		return parent::prepare($query, $options);
	}
}

beforeEach(function () {
	$this->conn = new DbAddIndexRecordingPDO();
	$this->conn->exec('CREATE TABLE idx_table (id INTEGER NOT NULL, label TEXT)');
	$this->conn->exec('CREATE INDEX label_idx ON idx_table (label)');
});

test('a new index is added under its name', function () {
	expect(db_add_index('idx_table', 'FULLTEXT', 'label_ft', ['label'], false, $this->conn))->toBeTrue()
		->and($this->conn->alterStatements)->toBe(['ALTER TABLE `idx_table` ADD FULLTEXT `label_ft` (`label`)']);
});

test('an existing index is dropped and added again in one statement', function (string $type) {
	expect(db_add_index('idx_table', $type, 'label_idx', ['label', 'id'], false, $this->conn))->toBeTrue()
		->and($this->conn->alterStatements)->toBe(['ALTER TABLE `idx_table` DROP INDEX `label_idx`, ADD ' . $type . ' `label_idx` (`label`,`id`)']);
})->with(['INDEX', 'UNIQUE INDEX', 'FULLTEXT', 'SPATIAL KEY']);

test('an existing primary key is replaced whatever name the caller passes', function () {
	$this->conn->hasPrimary = true;

	expect(db_add_index('idx_table', 'PRIMARY KEY', 'id', ['id', 'label'], false, $this->conn))->toBeTrue()
		->and($this->conn->alterStatements)->toBe(['ALTER TABLE `idx_table` DROP PRIMARY KEY, ADD PRIMARY KEY (`id`,`label`)']);
});

test('a primary key is added without a name', function () {
	expect(db_add_index('idx_table', 'PRIMARY KEY', 'PRIMARY', ['id'], false, $this->conn))->toBeTrue()
		->and($this->conn->alterStatements)->toBe(['ALTER TABLE `idx_table` ADD PRIMARY KEY (`id`)']);
});

test('an index type or name that is not a keyword or identifier is refused', function (string $type, string $key) {
	expect(db_add_index('idx_table', $type, $key, ['label'], false, $this->conn))->toBeFalse()
		->and($this->conn->alterStatements)->toBe([]);
})->with([
	'statement in type' => ['INDEX `x`(id), DROP COLUMN label, ADD INDEX', 'k'],
	'newline in type'   => ["INDEX\n", 'k'],
	'bare PRIMARY'      => ['PRIMARY', 'k'],
	'quote in name'     => ['INDEX', 'k` (id), DROP COLUMN label, ADD INDEX `x'],
]);
