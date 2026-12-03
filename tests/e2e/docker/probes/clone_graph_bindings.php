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

if (PHP_SAPI !== 'cli' || getenv('CACTI_E2E_GRAPH_CLONE') !== '1') {
	exit(1);
}

$root = dirname(__DIR__, 4);
require $root . '/include/cli_check.php';

foreach (['api_automation_tools', 'api_automation', 'api_data_source', 'api_graph', 'api_device',
	'api_tree', 'data_query', 'poller', 'snmp', 'sort', 'template', 'utility'] as $library) {
	require_once $root . "/lib/$library.php";
}

if (isset($argv[1], $argv[2])) {
	api_clone_device_template((int) $argv[1], 'Graph binding check', '', '', '', $argv[2], '', '', '', false, false, true);
	exit;
}

$source = db_fetch_row("SELECT ht.id AS host_template_id, q.snmp_query_id, t.id AS item_id,
	t.graph_template_id, t.task_item_id
	FROM host_template AS ht
	JOIN host_template_snmp_query AS hq ON hq.host_template_id = ht.id
	JOIN snmp_query_graph AS q ON q.snmp_query_id = hq.snmp_query_id
	JOIN snmp_query_graph_rrd AS r ON r.snmp_query_graph_id = q.id
	JOIN graph_templates_item AS t ON t.graph_template_id = q.graph_template_id
		AND t.task_item_id = r.data_template_rrd_id AND t.local_graph_id = 0
	WHERE ht.name = 'Generic SNMP Device'
	ORDER BY q.id, t.id LIMIT 1");

if (!$source) {
	throw new RuntimeException('The shipped device template has no matching data query graph item');
}

$templateItem = db_fetch_row_prepared('SELECT * FROM graph_templates_item WHERE id = ?', [$source['item_id']]);
$oldRrd       = (int) $source['task_item_id'];
$controlRrd   = db_fetch_row_prepared('SELECT * FROM data_template_rrd WHERE id = ?', [$oldRrd]);
$controlRrd['id']            = 0;
$controlRrd['local_data_id'] = sql_save(['id' => 0, 'data_template_id' => $controlRrd['data_template_id']], 'data_local');
$controlId = (int) sql_save($controlRrd, 'data_template_rrd');

if (!$controlRrd['local_data_id'] || !$controlId || $controlId === $oldRrd) {
	throw new RuntimeException('Unable to create an independent local data source');
}

$itemIds = [];
foreach (['Site A' => $oldRrd, 'Site B' => $oldRrd, 'Independent' => $controlId] as $label => $rrd) {
	$item = $templateItem;
	$item['id']                           = 0;
	$item['local_graph_id']               = sql_save(['id' => 0, 'graph_template_id' => $item['graph_template_id']], 'graph_local');
	$item['local_graph_template_item_id'] = $source['item_id'];
	$item['task_item_id']                 = $rrd;
	$item['text_format']                  = $label;
	$itemIds[]                            = sql_save($item, 'graph_templates_item');
}

$readGraphs = static function () use ($itemIds) {
	return db_fetch_assoc_prepared('SELECT id, local_graph_id, local_graph_template_item_id, text_format, task_item_id
		FROM graph_templates_item WHERE id IN (?, ?, ?) ORDER BY id', $itemIds);
};
$expected = $readGraphs();
if (count($expected) !== 3 || min(array_column($expected, 'local_graph_id')) <= 0) {
	throw new RuntimeException('Unable to create three distinct local graph fixtures');
}

$lastTemplate = (int) db_fetch_cell('SELECT MAX(id) FROM host_template');

// The release clone API exits the calling process. Read the persisted result in the parent.
$child = proc_open([PHP_BINARY, __FILE__, $source['host_template_id'], $source['snmp_query_id']],
	[STDIN, STDOUT, STDERR], $pipes);
if (!is_resource($child) || proc_close($child) !== 0) {
	throw new RuntimeException('The device template clone failed');
}

$newRrd = (int) db_fetch_cell_prepared('SELECT task_item_id FROM graph_templates_item WHERE id = ?', [$source['item_id']]);
if ($newRrd <= 0 || $newRrd === $oldRrd || $newRrd === $controlId) {
	throw new RuntimeException('The original template item did not acquire a cloned RRD item');
}

$clonedItem = db_fetch_cell_prepared('SELECT t.id
	FROM host_template_snmp_query AS hq
	JOIN snmp_query_graph AS q ON q.snmp_query_id = hq.snmp_query_id
	JOIN graph_templates_item AS t ON t.graph_template_id = q.graph_template_id
	WHERE hq.host_template_id > ? AND t.local_graph_id = 0 AND t.task_item_id = ?
	LIMIT 1', [$lastTemplate, $newRrd]);
if (!$clonedItem) {
	throw new RuntimeException('The cloned graph template is missing the replacement RRD item');
}

$expected[0]['task_item_id'] = $newRrd;
$expected[1]['task_item_id'] = $newRrd;
$actual = $readGraphs();
foreach ($actual as &$item) {
	$item['task_item_id'] = (int) $item['task_item_id'];
}
unset($item);
$expected[2]['task_item_id'] = $controlId;

if ($actual !== $expected) {
	throw new RuntimeException('The two linked graphs must follow the template and the independent graph must keep its RRD');
}

print "Graph template, existing graph bindings, local labels, and independent data source verified.\n";
