<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace AuditColumnDefaultCompareTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * report_audit_results() normalized each column attribute with
 * "! $value ?: str_replace(...)", so '', '0' and NULL all became true and
 * then '1', and a default that drifted between them was never reported
 * (issue#9260). These tests run the unchanged column comparison block of
 * cli/audit_database.php against one column of SHOW COLUMNS output and the
 * matching table_columns row.
 */

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

	foreach (['make_column_props', 'make_column_alter'] as $function) {
		cacti_fixture_source_function(dirname(__DIR__, 3) . '/cli/audit_database.php', $function, __NAMESPACE__);
	}
});

/**
 * Compare one live column with its audit schema row.
 *
 * @param array<string, mixed> $c   The SHOW COLUMNS row
 * @param array<string, mixed> $dbc The table_columns row
 *
 * @return array{errors: int, alters: array<int, string>}
 */
function audit_compare_column(array $c, array $dbc) : array {
	$locals = cacti_fixture_source_block(
		dirname(__DIR__, 3) . '/cli/audit_database.php',
		__NAMESPACE__,
		'~(foreach \(\$cols as \$dbcol => \$col\) \{\n.*?\n\t{7}\})~s',
		[
			'cols' => [
				'table_type'    => 'Type',
				'table_null'    => 'Null',
				'table_key'     => 'Key',
				'table_default' => 'Default',
				'table_extra'   => 'Extra',
			],
			'c'          => $c + ['Field' => 'demo', 'Type' => 'char(2)', 'Null' => 'NO', 'Key' => '', 'Default' => '', 'Extra' => ''],
			'dbc'        => $dbc + ['table_field' => 'demo', 'table_type' => 'char(2)', 'table_null' => 'NO', 'table_key' => '', 'table_default' => '', 'table_extra' => ''],
			'collation'  => 'utf8mb4',
			'output'     => false,
			'table_name' => 'demo_table',
			'alter_cmds' => [],
			'col_alter'  => [],
			'errors'     => 0,
		]
	);

	return ['errors' => $locals['errors'], 'alters' => $locals['alter_cmds']];
}

it('reports a default that differs between an empty value, 0 and 1', function (string $live, string $saved) {
	$result = audit_compare_column(['Default' => $live], ['table_default' => $saved]);

	expect($result['errors'])->toBe(1)
		->and($result['alters'])->toBe(["MODIFY COLUMN `demo` char(2) NOT NULL DEFAULT '" . $saved . "'"]);
})->with([
	'empty against 0' => ['', '0'],
	'0 against 1'     => ['0', '1'],
	'1 against empty' => ['1', ''],
]);

it('still treats equal spellings as the same value', function (mixed $live, mixed $saved, string $column) {
	$result = audit_compare_column([$column => $live], ['table_' . strtolower($column) => $saved]);

	expect($result['errors'])->toBe(0);
})->with([
	'no default against an empty default' => [null, '', 'Default'],
	'matching 0 defaults'                 => ['0', '0', 'Default'],
	'MariaDB current_timestamp()'         => ['current_timestamp()', 'CURRENT_TIMESTAMP', 'Default'],
	'MariaDB on update spelling'          => ['on update current_timestamp()', 'ON UPDATE CURRENT_TIMESTAMP', 'Extra'],
	'MySQL 8 DEFAULT_GENERATED'           => ['DEFAULT_GENERATED', '', 'Extra'],
]);
