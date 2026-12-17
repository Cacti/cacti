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
 * cli/fix_mediumint.php widens mediumint id columns, first in a fixed list of
 * tables and then in any other table holding one of the known id columns.
 * database_fix_mediumint_columns() is loaded unchanged into a fixture
 * namespace with the real db_is_safe_identifier(); the database is replaced
 * by recording stand-ins.
 */

namespace CactiFixMediumintColumnsFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['mediumint_statements'] = [];

function debug(string $message) : void {
}

function cacti_sizeof(mixed $value) : int|false {
	return is_array($value) ? count($value) : false;
}

function cacti_strtolower(string $value) : string {
	return strtolower($value);
}

function array_rekey(array $rows, string $key, array $columns) : array {
	$result = [];

	foreach ($rows as $row) {
		$result[$row[$key]] = array_intersect_key($row, array_flip($columns));
	}

	return $result;
}

function database_get_column_attribs(string $table, string $column) : array {
	// only graph_local.id is still narrow among the known tables
	if ($table === 'graph_local' && $column === 'id') {
		return ['Type' => 'mediumint(8) unsigned', 'Null' => 'NO', 'Key' => 'PRI', 'Default' => '', 'Extra' => 'auto_increment'];
	}

	return ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => ''];
}

function db_fetch_assoc(string $sql) : array {
	if ($sql === 'SHOW TABLES') {
		return [['Tables_in_cacti' => 'graph_local'], ['Tables_in_cacti' => 'plugin_widgets'], ['Tables_in_cacti' => 'plugin_wide']];
	}

	// a plugin may keep its own wider or signed id columns, which must stay as they are
	if ($sql === 'SHOW COLUMNS FROM `plugin_wide`') {
		return [
			['Field' => 'graph_id', 'Type' => 'bigint(20)', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => ''],
			['Field' => 'data_id', 'Type' => 'int unsigned', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => ''],
		];
	}

	return [
		['Field' => 'graph_id', 'Type' => 'mediumint(8) unsigned', 'Null' => 'NO', 'Key' => '', 'Default' => '0', 'Extra' => ''],
		['Field' => 'data_id', 'Type' => 'mediumint(8) unsigned', 'Null' => 'YES', 'Key' => '', 'Default' => '', 'Extra' => ''],
		['Field' => 'title', 'Type' => 'varchar(64)', 'Null' => 'NO', 'Key' => '', 'Default' => '', 'Extra' => ''],
	];
}

function db_execute(string $sql) : bool {
	$GLOBALS['mediumint_statements'][] = $sql;

	return true;
}

if (!function_exists(__NAMESPACE__ . '\\database_fix_mediumint_columns')) {
	$root = dirname(__DIR__, 4);

	\cacti_fixture_source_function($root . '/lib/database.php', 'db_is_safe_identifier', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/cli/fix_mediumint.php', 'database_fix_mediumint_columns', __NAMESPACE__);
}

test('each mediumint column of another table is widened in its own statement', function () {
	$GLOBALS['database_default']     = 'cacti';
	$GLOBALS['mediumint_statements'] = [];

	expect(database_fix_mediumint_columns())->toBe(3)
		->and($GLOBALS['mediumint_statements'])->toBe([
			'ALTER TABLE graph_local MODIFY COLUMN id int(10) unsigned NOT NULL AUTO_INCREMENT',
			'ALTER TABLE `plugin_widgets` MODIFY COLUMN `graph_id` int(10) unsigned NOT NULL default "0"',
			'ALTER TABLE `plugin_widgets` MODIFY COLUMN `data_id` int(10) unsigned DEFAULT NULL',
		]);
});
