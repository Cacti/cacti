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

/*
 * db_in_params() (issue#9106) returns bound placeholders for an IN list.  The
 * numeric filter must keep exactly the values db_in_clause() keeps, so the
 * two are compared on the same inputs.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

test('numeric values become one placeholder each, as integers', function () {
	expect(db_in_params([3, '7', ' 9 ']))->toBe(['?, ?, ?', [3, 7, 9]]);
});

test('an empty list returns an empty placeholder string and no parameters', function () {
	expect(db_in_params([]))->toBe(['', []])
		->and(db_in_params([], false))->toBe(['', []]);
});

test('a list that numeric filtering empties is treated as empty', function () {
	expect(db_in_params(['abc', '1) OR 1=1 --', '', null]))->toBe(['', []]);
});

test('numeric mode drops what db_in_clause drops and keeps what it keeps', function () {
	$values = ['5', 'abc', '5', '0', ' 12', '1) UNION SELECT', '3.7', '', null, -4];

	[$in, $params] = db_in_params($values);

	expect($params)->toBe([5, 0, 12, 3, -4])
		->and("(id IN ($in))")->toBe('(id IN (' . implode(', ', array_fill(0, 5, '?')) . '))')
		->and(db_in_clause('id', $values))->toBe('(id IN (' . implode(',', $params) . '))');
});

test('string mode binds each value unchanged, quotes included', function () {
	[$in, $params] = db_in_params(["O'Brien", 'a"b', 'x\\y', '%'], false);

	expect($in)->toBe('?, ?, ?, ?')
		->and($params)->toBe(["O'Brien", 'a"b', 'x\\y', '%']);
});

test('string mode drops empty strings and nulls like db_in_clause', function () {
	expect(db_in_params(['a', '', null, 'b'], false))->toBe(['?, ?', ['a', 'b']]);
});

test('parameters are a list so they line up with the placeholders', function () {
	[, $params] = db_in_params([4 => 'x', 9 => '2', 11 => '2']);

	expect(array_is_list($params))->toBeTrue()
		->and($params)->toBe([2]);
});

test('the placeholders bind quoted strings and match only the listed rows', function () {
	$conn = new FakeMySQLPDO();
	$conn->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT)');
	$conn->exec("INSERT INTO people VALUES (1, 'O''Brien'), (2, 'Smith'), (3, 'x')");

	[$in, $params] = db_in_params(["O'Brien", 'x'], false);

	$rows = db_fetch_assoc_prepared("SELECT id FROM people WHERE name IN ($in) ORDER BY id", $params, true, $conn);

	expect(array_column($rows, 'id'))->toBe([1, 3]);
});
