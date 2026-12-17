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
 * sql_save() looked for 'int', 'float', 'double' or 'decimal' anywhere in a
 * column type, so an enum('normal','double','triple') column was treated as
 * numeric: saving 'normal' logged "contains an invalid value" and stored an empty value.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

test('numeric column types are numeric', function (string $type) {
	expect(db_column_type_is_numeric($type))->toBeTrue($type);
})->with([
	'tinyint(1)', 'smallint(5) unsigned', 'mediumint(8)', 'int(10) unsigned', 'int',
	'INT(11)', 'bigint(20) unsigned', 'decimal(10,2)', 'numeric(5,0)',
	'float', 'double', 'double precision', 'real', ' int(10) ',
]);

test('enum, set and text column types are not numeric even when their values look numeric', function (?string $type) {
	expect(db_column_type_is_numeric($type))->toBeFalse((string) $type);
})->with([
	"enum('normal','double','triple')",
	"enum('int','float')",
	"set('decimal','bigint')",
	'varchar(20)', 'text', 'point', 'timestamp', 'date', 'char(1)', '', null,
]);

test('sql_save stores a word value in a column whose type only mentions a numeric word', function () {
	$conn = new FakeMySQLPDO();

	// SQLite keeps a multi-word type name as written, so this column reports the
	// type 'enum double triple': numeric to a substring match, text to sql_save()
	$conn->exec('CREATE TABLE mode_pick (id INTEGER PRIMARY KEY AUTOINCREMENT, mode enum double triple NOT NULL, weight double)');

	sql_save(['mode' => 'normal', 'weight' => '2.5'], 'mode_pick', 'id', true, $conn);

	$row = $conn->query('SELECT mode, weight FROM mode_pick')->fetch(PDO::FETCH_ASSOC);

	expect($row['mode'])->toBe('normal')
		->and((float) $row['weight'])->toBe(2.5);
});
