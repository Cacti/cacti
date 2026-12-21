<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace CactiAutomationInvalidRuleMatchingFixture;

/*
 * A rule whose items do not form a valid condition (here a trailing AND)
 * must match nothing during an automation run and log one warning, instead
 * of sending SQL that fails. The unchanged production functions run their
 * SQL on SQLite.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';

foreach (['get_matching_hosts', 'get_matching_graphs', 'build_matching_objects_filter', 'build_rule_item_filter',
	'automation_rule_items_valid', 'automation_rule_valid', 'create_dq_graphs'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_automation.php', $function, __NAMESPACE__);
}

function automation_function_with_pid(string $function) : string {
	return $function;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(mixed $message, bool $output = false, string $environ = '', mixed $level = '') : void {
	if ($environ === 'AUTOM8') {
		$GLOBALS['invalid_rule_log'][] = $message;
	}
}

function invalid_rule_query(string $sql, array $params = []) : array {
	try {
		$statement = $GLOBALS['invalid_rule_pdo']->prepare($sql);
		$statement->execute($params);

		return $statement->fetchAll(\PDO::FETCH_ASSOC);
	} catch (\PDOException $e) {
		/* like db_fetch_assoc(): the error is logged and the caller gets no rows */
		$GLOBALS['invalid_rule_sql_errors'][] = $e->getMessage();

		return [];
	}
}

function db_fetch_assoc(string $sql, bool $log = true) : array {
	return invalid_rule_query($sql);
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return invalid_rule_query($sql, $params);
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$row = invalid_rule_query($sql, $params);

	return $row ? reset($row[0]) : false;
}

function db_qstr(string $value) : string {
	return $GLOBALS['invalid_rule_pdo']->quote($value);
}

function sanitize_sql_column(string $column) : string {
	return preg_match('/^[A-Za-z0-9_.]+$/', $column) ? $column : '';
}

function api_automation_sensitive_host_columns() : array {
	return ['snmp_community'];
}

function array_rekey(array $array, string $key, string $value) : array {
	return array_column($array, $value, $key);
}

function get_best_data_query_index_type(mixed $host_id, mixed $snmp_query_id) : string {
	return 'ifIndex';
}

/* the items of rule 1, of the given type; a pattern of 'zz' matches nothing */
function invalid_rule_items(int $rule_type, array ...$items) : void {
	$pdo    = $GLOBALS['invalid_rule_pdo'];
	$table  = $rule_type === AUTOMATION_RULE_TYPE_GRAPH_ACTION ? 'automation_graph_rule_items' : 'automation_match_rule_items';
	$insert = $pdo->prepare("INSERT INTO $table (rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (1, ?, ?, ?, ?, ?, ?)"); // NOSONAR SQLite fixture, $table is one of two fixed table names from the caller

	foreach ($items as $sequence => [$operation, $field, $pattern]) {
		$insert->execute([$rule_type, $sequence + 1, $operation, $field, AUTOMATION_OP_CONTAINS, $pattern]);
	}
}

beforeEach(function () {
	$pdo = new \PDO('sqlite::memory:');
	$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$pdo->exec("CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, description TEXT, disabled TEXT DEFAULT '',
		status INTEGER DEFAULT 3, host_template_id INTEGER DEFAULT 0, deleted TEXT DEFAULT '')");
	$pdo->exec('CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)');
	$pdo->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)');
	$pdo->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER)');
	$pdo->exec('CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_id INTEGER, height INTEGER,
		width INTEGER, title_cache TEXT)');
	$pdo->exec('CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, field_name TEXT, field_value TEXT, snmp_index TEXT)');
	$pdo->exec('CREATE TABLE automation_graph_rules (id INTEGER PRIMARY KEY, name TEXT)');

	$item_columns = '(id INTEGER PRIMARY KEY, rule_id INTEGER, rule_type INTEGER, sequence INTEGER,
		operation INTEGER, field TEXT, operator INTEGER, pattern TEXT)';

	foreach (['automation_match_rule_items', 'automation_graph_rule_items'] as $table) {
		$pdo->exec("CREATE TABLE $table $item_columns"); // NOSONAR SQLite fixture, the table names are the two literals above
	}

	$pdo->exec("INSERT INTO host (id, hostname, description) VALUES (1, 'router', 'core router'), (2, 'switch', 'edge switch')");
	$pdo->exec("INSERT INTO graph_local VALUES (10, 1, 0), (20, 2, 0)");
	$pdo->exec("INSERT INTO graph_templates_graph VALUES (10, 10, 1, 1, 'router traffic'), (20, 20, 1, 1, 'switch traffic')");
	$pdo->exec("INSERT INTO host_snmp_cache VALUES (1, 5, 'ifName', 'eth0', '1')");
	$pdo->exec("INSERT INTO automation_graph_rules VALUES (1, 'Interfaces')");

	$GLOBALS['invalid_rule_pdo']        = $pdo;
	$GLOBALS['invalid_rule_log']        = [];
	$GLOBALS['invalid_rule_sql_errors'] = [];
	$GLOBALS['automation_oper']         = [AUTOMATION_OPER_NULL => '', AUTOMATION_OPER_AND => 'AND', AUTOMATION_OPER_OR => 'OR',
		AUTOMATION_OPER_LEFT_BRACKET => '(', AUTOMATION_OPER_RIGHT_BRACKET => ')'];
	$GLOBALS['automation_op_array']     = ['op' => [AUTOMATION_OP_CONTAINS => 'LIKE'], 'binary' => [AUTOMATION_OP_CONTAINS => true],
		'pre' => [AUTOMATION_OP_CONTAINS => '%'], 'post' => [AUTOMATION_OP_CONTAINS => '%']];
});

test('a valid Tree Rule matches its devices and graphs without a warning', function () {
	invalid_rule_items(AUTOMATION_RULE_TYPE_TREE_MATCH,
		[AUTOMATION_OPER_LEFT_BRACKET, 'h.hostname', 'router'], [AUTOMATION_OPER_RIGHT_BRACKET, '', ''],
		[AUTOMATION_OPER_OR, '', ''], [AUTOMATION_OPER_LEFT_BRACKET, 'h.description', 'edge'], [AUTOMATION_OPER_RIGHT_BRACKET, '', '']);

	expect(array_column(get_matching_hosts(['id' => 1], AUTOMATION_RULE_TYPE_TREE_MATCH, 'h.id=2'), 'host_id'))->toBe([2])
		->and(array_column(get_matching_graphs(['id' => 1], AUTOMATION_RULE_TYPE_TREE_MATCH, 'gl.id=10'), 'local_graph_id'))->toBe([10])
		->and($GLOBALS['invalid_rule_log'])->toBe([])
		->and($GLOBALS['invalid_rule_sql_errors'])->toBe([]);
});

test('a Tree Rule ending in AND matches no device and logs one warning', function () {
	invalid_rule_items(AUTOMATION_RULE_TYPE_TREE_MATCH, [AUTOMATION_OPER_NULL, 'h.hostname', 'router'], [AUTOMATION_OPER_AND, '', '']);

	expect(get_matching_hosts(['id' => 1], AUTOMATION_RULE_TYPE_TREE_MATCH, 'h.id=1'))->toBe([])
		->and($GLOBALS['invalid_rule_sql_errors'])->toBe([])
		->and($GLOBALS['invalid_rule_log'])->toBe(['WARNING: Automation Tree Rule[1] has Rule Items that do not form a valid condition.  It matches nothing until they are fixed.']);
});

test('a Tree Rule with an unclosed bracket matches no graph and logs one warning', function () {
	invalid_rule_items(AUTOMATION_RULE_TYPE_TREE_MATCH, [AUTOMATION_OPER_LEFT_BRACKET, 'h.hostname', 'router']);

	expect(get_matching_graphs(['id' => 1], AUTOMATION_RULE_TYPE_TREE_MATCH, 'gl.id=10'))->toBe([])
		->and($GLOBALS['invalid_rule_sql_errors'])->toBe([])
		->and($GLOBALS['invalid_rule_log'])->toHaveCount(1);
});

test('a Graph Rule whose Data Query items end in OR creates no graphs and logs one warning', function () {
	invalid_rule_items(AUTOMATION_RULE_TYPE_GRAPH_ACTION, [AUTOMATION_OPER_NULL, 'ifName', 'eth'], [AUTOMATION_OPER_OR, '', '']);

	expect(create_dq_graphs(1, 5, ['id' => 1, 'name' => 'Interfaces', 'snmp_query_id' => 5, 'graph_type_id' => 7]))->toBeFalse()
		->and($GLOBALS['invalid_rule_sql_errors'])->toBe([])
		->and($GLOBALS['invalid_rule_log'])->toBe(['WARNING: Automation Rule[Interfaces] for Device[1] - DQ[5] has Rule Items that do not form a valid condition.  Can not continue.']);
});

test('a valid Graph Rule runs its Data Query filter without a warning', function () {
	invalid_rule_items(AUTOMATION_RULE_TYPE_GRAPH_ACTION, [AUTOMATION_OPER_NULL, 'ifName', 'zz'], [AUTOMATION_OPER_OR, 'ifName', 'yy']);

	create_dq_graphs(1, 5, ['id' => 1, 'name' => 'Interfaces', 'snmp_query_id' => 5, 'graph_type_id' => 7]);

	expect($GLOBALS['invalid_rule_sql_errors'])->toBe([])
		->and($GLOBALS['invalid_rule_log'])->toBe([]);
});

test('automation_rule_valid reads the items of the rule and type it is asked about', function () {
	/* only rule 1's device match items end in AND; reading another table or type gives another verdict */
	invalid_rule_items(AUTOMATION_RULE_TYPE_GRAPH_ACTION, [AUTOMATION_OPER_NULL, 'ifName', 'eth']);
	invalid_rule_items(AUTOMATION_RULE_TYPE_GRAPH_MATCH, [AUTOMATION_OPER_NULL, 'h.hostname', 'router'], [AUTOMATION_OPER_AND, '', '']);
	invalid_rule_items(AUTOMATION_RULE_TYPE_TREE_MATCH, [AUTOMATION_OPER_NULL, 'h.hostname', 'router']);

	expect(automation_rule_valid(1, AUTOMATION_RULE_TYPE_GRAPH_ACTION))->toBeTrue()
		->and(automation_rule_valid(1, AUTOMATION_RULE_TYPE_GRAPH_MATCH))->toBeFalse()
		->and(automation_rule_valid(1, AUTOMATION_RULE_TYPE_TREE_MATCH))->toBeTrue()
		->and(automation_rule_valid(2, AUTOMATION_RULE_TYPE_GRAPH_MATCH))->toBeTrue()
		->and($GLOBALS['invalid_rule_sql_errors'])->toBe([]);
});
