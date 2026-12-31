<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Graph Rules associated with a Device Template decide which graphs a device
 * gets, and the automatic aggregates are built from those graphs afterwards.
 * Two graph types of one data query each have an aggregate template.
 */
require __DIR__ . '/automation_creation_bootstrap.php';
load_actual_functions($root . '/lib/functions.php', ['get_hash_cdef', '_get_hash_from_table', 'generate_hash']);

$tables = ['automation_templates', 'aggregate_graph_templates', 'aggregate_graph_templates_item', 'aggregate_graphs', 'aggregate_graphs_items',
	'aggregate_graphs_graph_item', 'automation_aggregate_graphs'];
$empty  = static function () use ($tables, $pdo) : void {
	clear_fixture();

	foreach ($tables as $table) {
		$pdo->exec("DELETE FROM $table");
	}
};

$empty();
seed_graph_template();
$pdo->exec("SET SESSION sql_mode=''");
$pdo->exec('UPDATE data_template_data SET data_input_id = 2');
$pdo->exec("INSERT INTO graph_templates (id, name, test_source) VALUES (2, 'Errors', '')");
$pdo->exec("INSERT INTO graph_templates_graph (id, graph_template_id, local_graph_id, title, height, width) VALUES (2, 2, 0, 'Errors graph', 120, 500)");
$pdo->exec("INSERT INTO graph_templates_item (id, hash, graph_template_id, task_item_id, graph_type_id, consolidation_function_id, sequence) VALUES (2, 'errors-item', 2, 1, 4, 1, 1)");
$pdo->exec("INSERT INTO snmp_query (id, name, data_input_id) VALUES (1, 'Interfaces', 2)");

$pdo->exec("INSERT INTO host (id, hostname) VALUES (3, 'switch-c')");
$pdo->exec("UPDATE host SET host_template_id = id, description = CONCAT('device-', id)");
$pdo->exec("INSERT INTO host_template (id, hash, name) VALUES (1, 'router', 'Router'), (2, 'server', 'Server'), (3, 'switch', 'Switch')");
$pdo->exec("INSERT INTO host_snmp_query (host_id, snmp_query_id, sort_field) VALUES (1, 1, 'ifName'), (2, 1, 'ifName'), (3, 1, 'ifName')");
$pdo->exec("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES
	(1, 1, 'ifName', 'Gi0/1', '1', ''), (1, 1, 'ifName', 'Gi0/2', '2', ''), (2, 1, 'ifName', 'Gi0/1', '1', ''), (3, 1, 'ifName', 'Gi0/1', '1', '')");

foreach ([1 => 'traffic', 2 => 'errors'] as $id => $name) {
	$pdo->exec("INSERT INTO snmp_query_graph (id, snmp_query_id, graph_template_id, name) VALUES ($id, 1, $id, '$name')");
	$pdo->exec("INSERT INTO snmp_query_graph_rrd VALUES ($id, 1, 1, 'counter$id')");
	$pdo->exec("INSERT INTO automation_graph_rules (id, name, snmp_query_id, graph_type_id, enabled) VALUES ($id, '$name', 1, $id, 'on')");
	$pdo->exec("INSERT INTO automation_graph_rule_items (rule_id, sequence, operation, field, operator, pattern) VALUES ($id, 1, 0, 'ifName', " . AUTOMATION_OP_BEGINS . ", 'Gi')");
	$pdo->exec("INSERT INTO automation_match_rule_items (rule_id, rule_type, sequence, field, operator, pattern) VALUES ($id, " . AUTOMATION_RULE_TYPE_GRAPH_MATCH . ", 1, 'h.description', " . AUTOMATION_OP_CONTAINS . ", 'device')");
	$pdo->exec("INSERT INTO aggregate_graph_templates (id, name, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id,
		automation_enabled, automation_pattern, automation_title, automation_max_members) VALUES ($id, '$name', $id, '', 4, 0, 0, '', 0, 1, 'on', '/./', '|host_description| |aggregate_template_name|', 1000)");
	$pdo->exec("INSERT INTO aggregate_graph_templates_item (aggregate_template_id, graph_templates_item_id, sequence, color_template, item_skip, item_total) VALUES ($id, $id, 1, 0, '', '')");
}

// The Router template names the first Graph Rule, the Switch template the second, and the Server template none.
$pdo->exec('INSERT INTO automation_templates (id, host_template, sequence) VALUES (1, 1, 1), (3, 3, 2)');
$pdo->exec('INSERT INTO automation_templates_rules (id, template_id, rule_id, rule_type, sequence) VALUES (1, 1, 1, 1, 1), (3, 3, 2, 1, 1)');

// the number of graphs of each graph type
$graphs     = static fn (int $host_id) : array => $pdo->query("SELECT sqg.name, COUNT(*) FROM graph_local AS gl INNER JOIN snmp_query_graph AS sqg ON sqg.id = gl.snmp_query_graph_id
	WHERE gl.host_id = $host_id GROUP BY sqg.name ORDER BY sqg.id")->fetchAll(PDO::FETCH_KEY_PAIR);
$aggregates = static fn (int $host_id) : array => $pdo->query("SELECT aam.aggregate_template_id, CONCAT(gtg.title_cache, ': ', COUNT(agi.local_graph_id), ' of device ', GROUP_CONCAT(DISTINCT gl.host_id))
	FROM automation_aggregate_graphs AS aam
	INNER JOIN aggregate_graphs AS ag ON ag.local_graph_id = aam.local_graph_id
	INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = aam.local_graph_id
	INNER JOIN aggregate_graphs_items AS agi ON agi.aggregate_graph_id = ag.id
	INNER JOIN graph_local AS gl ON gl.id = agi.local_graph_id
	WHERE aam.host_id = $host_id GROUP BY aam.aggregate_template_id, gtg.title_cache ORDER BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);

automation_update_device(1);
automation_update_device(2);
automation_update_device(3);
$scoped  = ['graphs' => $graphs(1), 'aggregates' => $aggregates(1)];
$general = ['graphs' => $graphs(2), 'aggregates' => $aggregates(2)];
$other   = ['graphs' => $graphs(3), 'aggregates' => $aggregates(3)];

// A reindex runs the data query rules, then the aggregates: the new interface joins the one aggregate.
$pdo->exec("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES (1, 1, 'ifName', 'Gi0/3', '3', '')");
automation_execute_data_query(1, 1);
automation_reconcile_device_aggregates(1);
$reindexed = ['graphs' => $graphs(1), 'aggregates' => $aggregates(1)];

// Naming the second rule as well adds its graphs and its aggregate, and leaves the first alone.
$pdo->exec('INSERT INTO automation_templates_rules (id, template_id, rule_id, rule_type, sequence) VALUES (2, 1, 2, 1, 2)');
automation_update_device(1);
$extended = ['graphs' => $graphs(1), 'aggregates' => $aggregates(1)];
automation_update_device(1);
$repeated = ['graphs' => $graphs(1), 'aggregates' => $aggregates(1)];

$logs = $review_logs;
$empty();

$errors = array_values(preg_grep('/ERROR|WARNING/', $logs));
emit_result('scoped aggregates', compact('scoped', 'general', 'other', 'reindexed', 'extended', 'repeated', 'errors'));
