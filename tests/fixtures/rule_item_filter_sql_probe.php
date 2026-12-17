<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace RuleItemFilterSqlFixture;

/*
 * Builds a rule filter with build_rule_item_filter() from lib/api_automation.php
 * for rule items given as JSON in argv[1], then runs it as the WHERE clause of
 * a query on an SQLite table, the way create_dq_graphs() uses it. Reports
 * the filter, whether the SQL runs and what automation_rule_items_valid()
 * says about the items.
 *
 * With argv[1] = 'exhaustive' and argv[2] = a length, it does the same for
 * every sequence of up to that many items built from one item of each shape,
 * and reports the sequences where the validator and SQLite disagree.
 */

require dirname(__DIR__, 2) . '/include/global_constants.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$automation_oper = [AUTOMATION_OPER_NULL => '', AUTOMATION_OPER_AND => 'AND', AUTOMATION_OPER_OR => 'OR',
	AUTOMATION_OPER_LEFT_BRACKET => '(', AUTOMATION_OPER_RIGHT_BRACKET => ')'];
$automation_op_array = ['op' => [AUTOMATION_OP_CONTAINS => 'LIKE'], 'binary' => [AUTOMATION_OP_CONTAINS => true],
	'pre' => [AUTOMATION_OP_CONTAINS => '%'], 'post' => [AUTOMATION_OP_CONTAINS => '%']];

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_automation.php', 'build_rule_item_filter', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_automation.php', 'automation_rule_items_valid', __NAMESPACE__);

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

$pdo = new \PDO('sqlite::memory:');
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE cache (ifName TEXT, ifAlias TEXT)');
$pdo->exec("INSERT INTO cache VALUES ('eth0', 'edge'), ('lo', ''), ('wan0', 'peer')");

function run_items(\PDO $pdo, array $items): array {
	$filter = build_rule_item_filter($items, ' a.');

	/* run bare, as create_dq_graphs() does: inside the brackets the other callers add,
	 * a filter such as "c ) OR ( c" also runs, but it closes their bracket and escapes
	 * the conditions they put next to it */
	try {
		$rows = count($pdo->query("SELECT * FROM cache AS a WHERE $filter")->fetchAll()); // NOSONAR the probe runs the filter build_rule_item_filter() made, on an in-memory table
		$error = '';
	} catch (\PDOException $e) {
		$rows = null;
		$error = $e->getMessage();
	}

	return ['filter' => $filter, 'rows' => $rows, 'error' => $error, 'valid' => automation_rule_items_valid($items)];
}

if ($argv[1] !== 'exhaustive') {
	print json_encode(run_items($pdo, json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR) . PHP_EOL;
	exit;
}

/* one item of each shape build_rule_item_filter() renders differently */
$shapes = [];
foreach ([AUTOMATION_OPER_NULL => 'N', AUTOMATION_OPER_AND => 'AND', AUTOMATION_OPER_OR => 'OR',
	AUTOMATION_OPER_LEFT_BRACKET => '(', AUTOMATION_OPER_RIGHT_BRACKET => ')'] as $operation => $label) {
	foreach (['ifName' => ':f', '' => ''] as $field => $suffix) {
		$shapes[$label . $suffix] = ['operation' => $operation, 'field' => $field,
			'operator' => AUTOMATION_OP_CONTAINS, 'pattern' => 'e'];
	}
}

$sequences  = [[]];
$checked    = 0;
$accepted   = 0;
$mismatches = [];

for ($length = 1; $length <= (int) $argv[2]; $length++) {
	$longer = [];

	foreach ($sequences as $sequence) {
		foreach ($shapes as $label => $shape) {
			$next = $sequence;
			$next[$label . '#' . $length] = $shape;
			$longer[] = $next;

			$result = run_items($pdo, array_values($next));
			$checked++;
			$accepted += $result['valid'] ? 1 : 0;

			if ($result['valid'] !== ($result['error'] === '')) {
				$mismatches[] = implode(' ', array_map(fn ($key) => explode('#', $key)[0], array_keys($next)));
			}
		}
	}

	$sequences = $longer;
}

print json_encode(['checked' => $checked, 'accepted' => $accepted, 'mismatches' => array_slice($mismatches, 0, 20)], JSON_THROW_ON_ERROR) . PHP_EOL;
