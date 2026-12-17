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

/*
 * sql_save() empty-value handling on numeric columns in lib/database.php
 * (issue #7023).
 *
 * A nullable numeric column with an empty incoming value must be saved as
 * SQL NULL rather than silently coerced to 0. A NOT-NULL numeric column
 * with no default has no safe NULL fallback, so it must keep coercing to 0.
 */

/** Save one row with the given values and read it back. */
function sql_save_nullable_round_trip(array $values) : array {
	$conn = new FakeMySQLPDO();

	// 'double' because SQLite reports int types in upper case; see SqlSaveNullableNumericRuntimeTest
	$conn->exec('CREATE TABLE metric (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, threshold double, hits double NOT NULL)');

	sql_save(['name' => 'row'] + $values, 'metric', 'id', true, $conn);

	return $conn->query('SELECT threshold, hits FROM metric')->fetch(PDO::FETCH_ASSOC);
}

test('sql_save assigns NULL for nullable numeric columns on empty value', function () {
	expect(sql_save_nullable_round_trip(['threshold' => '', 'hits' => 1])['threshold'])->toBeNull()
		->and(sql_save_nullable_round_trip(['threshold' => null, 'hits' => 1])['threshold'])->toBeNull();
});

test('sql_save no longer coerces nullable numeric columns to 0', function () {
	$row = sql_save_nullable_round_trip(['threshold' => '', 'hits' => 1]);

	expect($row['threshold'])->not->toBe(0)
		->and($row['threshold'])->not->toBe('0')
		->and($row['threshold'])->toBeNull();
});

test('sql_save still coerces NOT-NULL numeric columns with no default to 0', function () {
	$row = sql_save_nullable_round_trip(['threshold' => 1, 'hits' => '']);

	expect($row['hits'])->not->toBeNull()
		->and((int) $row['hits'])->toBe(0);
});
