<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace TreeHeaderQueryFixture;

/*
 * Runs create_all_header_nodes() from lib/api_automation.php for one Tree Rule
 * action item whose field is argv[1], as a host rule. The header query is run
 * on SQLite tables with the same joins. Reports the query, whether it ran, the
 * value it returned and the header title that was created from it.
 */

require dirname(__DIR__, 2) . '/include/global_constants.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$field = $argv[1];
$sql = '';
$error = '';
$target = 'unset';
$automation_tree_header_types = [];

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_automation.php', 'create_all_header_nodes', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_automation.php', 'api_automation_column_exists', __NAMESPACE__);

$pdo = new \PDO('sqlite::memory:');
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, host_template_id INTEGER, deleted TEXT, description TEXT, snmp_community TEXT)');
$pdo->exec('CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec("INSERT INTO host VALUES (7, 1, '', 'core router', 'secret')");
$pdo->exec("INSERT INTO host_template VALUES (1, 'Router')");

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

function db_column_exists(string $table, string $column): bool {
	return $table === 'host' && in_array($column, ['description', 'snmp_community'], true);
}

function db_fetch_assoc_prepared(string $sql, array $params = []): array {
	return [['field' => $GLOBALS['field'], 'sequence' => 1]];
}

function build_matching_objects_filter(mixed $rule_id, mixed $rule_type): string {
	return '1 = 1';
}

function db_fetch_cell_prepared(string $sql, array $params = [], string $column = '', bool $log = true): mixed {
	$GLOBALS['sql'] = $sql;

	try {
		$statement = $GLOBALS['pdo']->prepare($sql);
		$statement->execute($params);

		return $statement->fetchColumn();
	} catch (\PDOException $exception) {
		$GLOBALS['error'] = $exception->getMessage();

		return false;
	}
}

function create_multi_header_node(mixed $object, array $rule, array $tree_item, mixed $parent): int {
	$GLOBALS['target'] = $object;

	return 55;
}

create_all_header_nodes(7, ['id' => 1, 'tree_id' => 3, 'tree_item_id' => 0, 'leaf_type' => TREE_ITEM_TYPE_HOST]);

echo json_encode(['sql' => preg_replace('/\s+/', ' ', $sql), 'error' => $error, 'target' => $target], JSON_THROW_ON_ERROR), PHP_EOL;
