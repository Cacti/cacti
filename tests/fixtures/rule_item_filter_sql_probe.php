<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace RuleItemFilterSqlFixture;

/*
 * Builds a rule filter with build_rule_item_filter() from lib/api_automation.php
 * for rule items given as JSON in argv[1], then runs it as the WHERE clause of
 * a query on an SQLite table, the way the graph rule previews and
 * create_dq_graphs() use it. Reports the filter and whether the SQL runs.
 */

require dirname(__DIR__, 2) . '/include/global_constants.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$items = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$automation_oper = [AUTOMATION_OPER_NULL => '', AUTOMATION_OPER_AND => 'AND', AUTOMATION_OPER_OR => 'OR',
	AUTOMATION_OPER_LEFT_BRACKET => '(', AUTOMATION_OPER_RIGHT_BRACKET => ')'];
$automation_op_array = ['op' => [AUTOMATION_OP_CONTAINS => 'LIKE'], 'binary' => [AUTOMATION_OP_CONTAINS => true],
	'pre' => [AUTOMATION_OP_CONTAINS => '%'], 'post' => [AUTOMATION_OP_CONTAINS => '%']];

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_automation.php', 'build_rule_item_filter', __NAMESPACE__);

function automation_function_with_pid(string $name): string {
	return $name;
}

function cacti_log(mixed ...$args): void {
}

function cacti_sizeof(mixed $value): int {
	return is_array($value) ? count($value) : 0;
}

function sanitize_sql_column(mixed $column): string {
	return is_scalar($column) ? preg_replace('/[^a-zA-Z0-9_.]/', '', (string) $column) : '';
}

function api_automation_sensitive_host_columns(): array {
	return ['snmp_community'];
}

function db_qstr(string $value): string {
	return "'" . str_replace("'", "''", $value) . "'";
}

$filter = build_rule_item_filter($items, ' a.');
$pdo = new \PDO('sqlite::memory:');
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE cache (ifName TEXT, ifAlias TEXT)');
$pdo->exec("INSERT INTO cache VALUES ('eth0', 'edge'), ('lo', ''), ('wan0', 'peer')");

try {
	$rows = count($pdo->query("SELECT * FROM cache AS a WHERE ($filter)")->fetchAll()); // NOSONAR the probe runs the filter build_rule_item_filter() made, on an in-memory table
	$error = '';
} catch (\PDOException $e) {
	$rows = null;
	$error = $e->getMessage();
}

print json_encode(['filter' => $filter, 'rows' => $rows, 'error' => $error], JSON_THROW_ON_ERROR) . PHP_EOL;
