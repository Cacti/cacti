<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/lib/audit.php';

test('legacy audit identifiers are safely quoted', function () {
	expect(audit_quote_identifier('max-access'))->toBe('`max-access`')
		->and(audit_quote_identifier('legacy`name'))->toBe('`legacy``name`');
});

test('missing core tables are deduplicated and sorted', function () {
	expect(audit_missing_core_tables(
		array('version', 'user_auth_row_cache', 'host', 'host', null),
		array('version', 'host', 'plugin_table', false)
	))->toBe(array('user_auth_row_cache'));
});

test('canonical schema table names support quoted and legacy unquoted declarations', function () {
	$schema = "CREATE TABLE `host` (\n  `id` int NOT NULL\n);\n"
		. "CREATE TABLE user_auth_row_cache (\n  `user_id` int NOT NULL\n);\n"
		. "CREATE TABLE `host` (\n  `id` int NOT NULL\n);";

	expect(audit_schema_table_names($schema))->toBe(array('host', 'user_auth_row_cache'))
		->and(audit_schema_table_names('SELECT 1;'))->toBe(array());
});

test('legacy hyphenated columns are matched exactly', function () {
	$columns = array(
		array('Field' => 'kind'),
		array('Field' => 'max-access'),
		array('NotField' => 'ignored'),
	);

	expect(audit_column_exists($columns, 'max-access'))->toBeTrue()
		->and(audit_column_exists($columns, 'max_access'))->toBeFalse();
});

test('the canonical row cache create statement can be extracted', function () {
	$schema = file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');

	expect($schema)->not->toBeFalse();

	if ($schema === false) {
		throw new RuntimeException('Unable to read cacti.sql');
	}

	$create = audit_extract_create_table($schema, 'user_auth_row_cache');

	expect($create)->toBeString()
		->and($create)->toContain('CREATE TABLE user_auth_row_cache (')
		->and($create)->toContain('PRIMARY KEY (`user_id`,`class`,`hash`)')
		->and($create)->toEndWith('ROW_FORMAT=Dynamic;');
});

test('create statement extraction fails closed', function () {
	$schema = "CREATE TABLE `host` (\n  `id` int NOT NULL\n) ENGINE=InnoDB;";

	expect(audit_extract_create_table($schema, 'host'))->toBe($schema)
		->and(audit_extract_create_table($schema, 'does_not_exist'))->toBeFalse()
		->and(audit_extract_create_table($schema, 'host; DROP TABLE host'))->toBeFalse();
});

test('database audit query failures fail closed', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/cli/audit_database.php');

	expect($source)->not->toBeFalse()
		->and($source)->toContain('if (!is_array($tables)) {')
		->and($source)->toContain('if (!is_array($expected_tables)) {')
		->and($source)->toContain('if ($alters === false) {')
		->and(substr_count($source, "audit_quote_identifier(\$dbc['table_field'])"))->toBe(2)
		->and($source)->toContain('audit_quote_identifier($after)')
		->and($source)->toContain('$exit_code = report_audit_results() === false ? 1 : 0;');
});

/** Column order and type, nullability and default of each column cacti.sql declares for $table. */
function audit_test_cacti_sql_columns(string $table) : array {
	$sql = file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');

	expect(preg_match('/^CREATE TABLE `?' . $table . '`? \((.*?)^\)/ms', $sql, $match))->toBe(1);
	preg_match_all('/^\s*`?(\w+)`?\s+(\w+(?:\(\d+(?:,\d+)?\))?(?: unsigned)?).*?(NOT NULL)?\s*(?:DEFAULT \'?([^\',]*)\'?)?,?$/mi', $match[1], $lines, PREG_SET_ORDER);

	$columns = array();

	foreach ($lines as $line) {
		if (in_array(strtoupper($line[1]), array('PRIMARY', 'UNIQUE', 'KEY', 'INDEX'), true)) {
			continue;
		}

		$columns[] = array($line[1], strtolower($line[2]), stripos($line[0], 'NOT NULL') !== false ? 'NO' : 'YES', $line[4] ?? null);
	}

	return $columns;
}

/** The same facts from the table_columns rows of docs/audit_schema.sql. */
function audit_test_audit_schema_columns(string $table) : array {
	$sql = file_get_contents(dirname(__DIR__, 3) . '/docs/audit_schema.sql');

	preg_match_all("/VALUES \\('" . $table . "',(\\d+),'(\\w+)','([^']+)','(YES|NO)','\\w*',(?:'([^']*)'|NULL),/", $sql, $rows, PREG_SET_ORDER);
	usort($rows, fn ($a, $b) => (int) $a[1] <=> (int) $b[1]);

	return array_map(fn ($row) => array($row[2], $row[3], $row[4], $row[5] ?? null), $rows);
}

test('the audit schema describes the columns cacti.sql creates, in the same order', function (string $table, array $columns) {
	$expected = audit_test_cacti_sql_columns($table);
	$audit    = audit_test_audit_schema_columns($table);

	expect(array_column($audit, 0))->toBe(array_column($expected, 0));

	foreach ($columns as $column) {
		$index = array_search($column, array_column($expected, 0), true);

		expect($audit[$index])->toBe($expected[$index]);
	}
})->with(array(
	'host'      => array('host', array('stream_availability', 'stream_state', 'stream_state_time')),
	'processes' => array('processes', array('connection_id')),
));
