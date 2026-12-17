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
 * #9017: automation rule and action items name a host, template, site or data
 * query column that is interpolated into the rule SQL. Every save path must
 * accept only the fields its editor offers and refuse the host SNMP credential
 * columns, which would otherwise let a rule match on, or display, SNMP secrets.
 *
 * The helpers are evaluated in this namespace, so the database and data query
 * lookups below resolve to these stubs rather than to the global functions.
 */

namespace AutomationRuleFieldValidationTest;

$root   = dirname(__DIR__, 4);
$source = file_get_contents($root . '/lib/api_automation.php');

function db_column_exists(string $table, string $column) : bool {
	return in_array($column, $GLOBALS['__automation_columns'][$table] ?? [], true);
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	if (str_contains($sql, 'FROM host_snmp_cache')) {
		return in_array($params[0], $GLOBALS['__automation_cached'], true) ? $params[0] : false;
	}

	return $GLOBALS['__automation_rule_queries'][$params[0]] ?? false;
}

function get_data_query_array(int $snmp_query_id) : array {
	return $GLOBALS['__automation_queries'][$snmp_query_id] ?? [];
}

function db_qstr(string $value) : string {
	return "'" . addslashes($value) . "'";
}

$GLOBALS['__automation_columns'] = [
	'host'                  => ['description', 'hostname', 'notes', 'snmp_community', 'snmp_version'],
	'host_template'         => ['name'],
	'sites'                 => ['name', 'city', 'notes'],
	'graph_templates'       => ['name'],
	'graph_local'           => ['snmp_index'],
	'graph_templates_graph' => ['title', 'title_cache'],
];
$GLOBALS['__automation_cached']       = ['ifAlias'];
$GLOBALS['__automation_rule_queries'] = [5 => 1];
$GLOBALS['__automation_queries']      = [
	1 => ['fields' => [
		'ifName'   => ['direction' => 'input'],
		'ifIndex'  => ['direction' => 'input-output'],
		'ifInOctets' => ['direction' => 'output'],
	]],
];

foreach (['api_automation_sensitive_host_columns', 'cacti_automation_is_sensitive_host_field', 'cacti_automation_rule_field_is_valid', 'cacti_automation_graph_rule_field_is_valid', 'api_automation_column_exists', 'automation_tree_header_field_sql'] as $helper) {
	if (preg_match('/function ' . $helper . '\(.*?^}\R/ms', $source, $matches) !== 1) {
		throw new \RuntimeException('Unable to extract ' . $helper . '() from lib/api_automation.php.');
	}

	eval('namespace AutomationRuleFieldValidationTest;' . $matches[0]);
}

/**
 * Returns the source between a save branch marker and the next save branch.
 *
 * @param string $file   Page source.
 * @param string $marker Request variable that selects the save branch.
 *
 * @return string Branch source.
 */
function save_branch(string $file, string $marker) : string {
	$start = strpos($file, "isrv('" . $marker . "')");

	expect($start)->not->toBeFalse();

	$end = strpos($file, '} elseif (isrv(', $start + 1);
	$end = $end === false ? strpos($file, '} else {', $start + 1) : $end;

	return substr($file, $start, $end - $start);
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('__automation_cached', '__automation_columns', '__automation_queries', '__automation_rule_queries');
});

test('sensitive host SNMP credential columns are recognised with or without an alias', function () : void {
	foreach (['snmp_community', 'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_engine_id'] as $column) {
		expect(cacti_automation_is_sensitive_host_field($column))->toBeTrue()
			->and(cacti_automation_is_sensitive_host_field('h.' . $column))->toBeTrue()
			->and(cacti_automation_is_sensitive_host_field(' HT.' . strtoupper($column) . ' '))->toBeTrue();
	}

	expect(cacti_automation_is_sensitive_host_field('h.description'))->toBeFalse()
		->and(cacti_automation_is_sensitive_host_field('snmp_version'))->toBeFalse()
		->and(cacti_automation_is_sensitive_host_field(''))->toBeFalse()
		->and(cacti_automation_is_sensitive_host_field(null))->toBeFalse();
});

test('rule fields accept every alias the rule editor offers when the column exists', function (string $field) : void {
	expect(cacti_automation_rule_field_is_valid($field))->toBeTrue();
})->with(['h.description', 'ht.name', 's.name', 's.city', 'gt.name', 'gtg.title_cache', 'gl.snmp_index', 'hsc.ifAlias', 'description', 'ifAlias']);

test('rule fields refuse unknown aliases, missing columns, credentials and non-identifiers', function (string $field) : void {
	expect(cacti_automation_rule_field_is_valid($field))->toBeFalse();
})->with([
	'empty'                    => [''],
	'alias without a column'   => ['h.'],
	'unknown alias'            => ['x.description'],
	'column of another table'  => ['s.description'],
	'column not in the cache'  => ['hsc.ifName'],
	'missing column'           => ['h.missing'],
	'two aliases'              => ['h.h.description'],
	'quote and OR'             => ["description' OR 1=1 -- "],
	'closing parenthesis'      => ['description)'],
	'embedded space'           => ['h.desc ription'],
	'trailing newline'         => ["ifAlias\n"],
	'device credential'        => ['h.snmp_community'],
	'credential in the cache'  => ['hsc.snmp_community'],
]);

test('graph rule items accept the input fields of the rule data query before any device is polled', function () : void {
	expect(cacti_automation_graph_rule_field_is_valid(5, 'ifName'))->toBeTrue()
		->and(cacti_automation_graph_rule_field_is_valid(5, 'ifIndex'))->toBeTrue()
		->and(cacti_automation_graph_rule_field_is_valid(5, 'ifInOctets'))->toBeFalse()
		->and(cacti_automation_graph_rule_field_is_valid(6, 'ifName'))->toBeFalse()
		->and(cacti_automation_graph_rule_field_is_valid(5, 'ifAlias'))->toBeTrue()
		->and(cacti_automation_graph_rule_field_is_valid(5, 'snmp_community'))->toBeFalse()
		->and(cacti_automation_graph_rule_field_is_valid(5, "ifName'"))->toBeFalse();
});

test('every automation rule item save path validates the field name', function () use ($root) : void {
	$graph = file_get_contents($root . '/automation_graph_rules.php');
	$tree  = file_get_contents($root . '/automation_tree_rules.php');

	$branches = [
		[save_branch($graph, 'save_component_automation_graph_rule_item'), 'cacti_automation_graph_rule_field_is_valid((int) $save[\'rule_id\'], $save[\'field\'])'],
		[save_branch($graph, 'save_component_automation_match_item'), 'cacti_automation_rule_field_is_valid($save[\'field\'])'],
		[save_branch($tree, 'save_component_automation_match_item'), 'cacti_automation_rule_field_is_valid($save[\'field\'])'],
		[save_branch($tree, 'save_component_automation_tree_rule_item'), 'cacti_automation_rule_field_is_valid($save[\'field\'])'],
	];

	foreach ($branches as [$branch, $check]) {
		expect($branch)->toContain($check)
			->and($branch)->not->toContain('db_qstr($field_name)');
	}
});

test('#9084: tree creation headers read site and cached data query fields from their own source', function () : void {
	expect(automation_tree_header_field_sql('s.name', TREE_ITEM_TYPE_HOST))->toBe("COALESCE(s.name, '')")
		->and(automation_tree_header_field_sql('h.description', TREE_ITEM_TYPE_GRAPH))->toBe("COALESCE(h.description, '')")
		->and(automation_tree_header_field_sql('notes', TREE_ITEM_TYPE_HOST))->toBe("COALESCE(h.notes, '')")
		->and(automation_tree_header_field_sql('name', TREE_ITEM_TYPE_HOST))->toBe("COALESCE(ht.name, '')");

	$device = automation_tree_header_field_sql('hsc.ifAlias', TREE_ITEM_TYPE_HOST);
	$graph  = automation_tree_header_field_sql('hsc.ifAlias', TREE_ITEM_TYPE_GRAPH);

	expect($device)->toContain('hsc_f.host_id = h.id')
		->and($device)->toContain("hsc_f.field_name = 'ifAlias'")
		->and($device)->not->toContain('GROUP BY')
		->and($graph)->toContain('hsc_f.snmp_index = gl.snmp_index')
		->and($graph)->toContain('hsc_f.snmp_query_id = gl.snmp_query_id');

	foreach (['h.snmp_community', 'hsc.snmp_community', 's.description', 'hsc.ifName', "s.name' OR 1=1"] as $field) {
		expect(automation_tree_header_field_sql($field, TREE_ITEM_TYPE_HOST))->toBeFalse();
	}
});

test('#9084: tree creation joins sites, does not reapply the match filter, and the graph match query keeps its WHERE', function () use ($source) : void {
	preg_match('/^function create_all_header_nodes\(.*?^}\R/ms', $source, $create);
	preg_match('/^function get_matching_graphs\(.*?^}\R/ms', $source, $graphs);

	expect(substr_count($create[0], 'LEFT JOIN sites AS s'))->toBe(2)
		->and($create[0])->not->toContain('build_matching_objects_filter(')
		->and($create[0])->toContain('automation_tree_header_field_sql($tree_item[\'field\']')
		->and($graphs[0])->toContain("\$sql_filter = ' WHERE gl.id=gtg.local_graph_id AND '");
});

afterEach(function () : void {
	$this->restoreGlobals();
});
