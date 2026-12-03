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

// Load only the helper: other unit tests define global stubs for lib/database.php functions.
if (!function_exists('db_column_type_is_numeric')) {
	$source = file_get_contents(dirname(__DIR__, 2) . '/lib/database.php');

	if (!preg_match('/^function db_column_type_is_numeric\\(.*?^\\}\\n/ms', $source, $match)) {
		throw new RuntimeException('db_column_type_is_numeric() not found in lib/database.php');
	}

	$file = tempnam(sys_get_temp_dir(), 'cacti-sql-save-');
	file_put_contents($file, "<?php\n" . $match[0]);
	require $file;
	unlink($file);
}

test('numeric column types are numeric', function () {
	foreach (array(
		'tinyint(1)', 'smallint(5) unsigned', 'mediumint(8)', 'int(10) unsigned', 'int',
		'INT(11)', 'bigint(20) unsigned', 'decimal(10,2)', 'numeric(5,0)',
		'float', 'double', 'double precision', 'real', ' int(10) ',
	) as $type) {
		expect(db_column_type_is_numeric($type))->toBeTrue($type);
	}
});

test('enum, set and text column types are not numeric even when their values look numeric', function () {
	foreach (array(
		"enum('normal','double','triple')",
		"enum('int','float')",
		"set('decimal','bigint')",
		'varchar(20)', 'text', 'point', 'timestamp', 'date', 'char(1)', '', null,
	) as $type) {
		expect(db_column_type_is_numeric($type))->toBeFalse((string) $type);
	}
});

test('sql_save decides numeric columns with db_column_type_is_numeric', function () {
	$source = file_get_contents(dirname(__DIR__, 2) . '/lib/database.php');
	$start  = strpos($source, 'function sql_save(');
	$end    = strpos($source, "\nfunction ", $start + 1);
	$body   = substr($source, $start, $end - $start);

	expect($body)->toContain("if (db_column_type_is_numeric(\$cols[\$key]['type'])) {")
		->and($body)->not->toContain("strstr(\$cols[\$key]['type'], 'double')");
});
