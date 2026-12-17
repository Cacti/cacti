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

/*
 * db_index_matches() tells the installer and the schema checks whether an
 * index has exactly the wanted columns: 0 for an exact match, -1 when a wanted
 * column is missing and 1 when the index has extra columns.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('database_log');
});

beforeEach(function () : void {
	$this->conn = new FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE t (a INTEGER, b INTEGER, c INTEGER)');
	$this->conn->exec('CREATE INDEX idx_ab ON t (a, b)');
	$this->conn->exec('CREATE INDEX idx_c ON t (c)');
});

it('returns the match state of an index', function (array $columns, int $expected) : void {
	expect(db_index_matches('t', 'idx_ab', $columns, false, $this->conn))->toBe($expected);
})->with([
	'exact'                  => [['a', 'b'], 0],
	'order does not matter'  => [['b', 'a'], 0],
	'index has extra column' => [['a'], 1],
	'wanted column missing'  => [['a', 'b', 'c'], -1],
	'wrong column'           => [['c'], -1],
]);

it('reports a missing index as not matching', function () : void {
	expect(db_index_matches('t', 'no_such_index', ['a'], false, $this->conn))->toBe(-1);
});

it('looks only at the named index', function () : void {
	expect(db_index_matches('t', 'idx_c', ['c'], false, $this->conn))->toBe(0)
		->and(db_index_matches('t', 'idx_c', ['a'], false, $this->conn))->toBe(-1);
});

it('restores the database log setting it switches off', function () : void {
	global $database_log;

	$database_log = true;
	db_index_matches('t', 'idx_ab', ['a', 'b'], false, $this->conn);

	expect($database_log)->toBeTrue();
});

afterEach(function () : void {
	$this->restoreGlobals();
});
