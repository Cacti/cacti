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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Tree, device, graph, template and aggregate fixes ported from #9018.
 *
 * Behavioural checks run the real production functions in a child process
 * (tests/fixtures/tree_device_template_aggregate_probe.php) so the Cacti
 * runtime fakes they need never reach the Pest collection process.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

$repoRoot = dirname(__DIR__, 3);
$probe    = dirname(__DIR__, 2) . '/fixtures/tree_device_template_aggregate_probe.php';

$functionBody = static function (string $relPath, string $signature) use ($repoRoot) : string {
	$source = (string) file_get_contents($repoRoot . '/' . $relPath);
	$start  = strpos($source, $signature);

	expect($start)->not->toBeFalse("Function signature not found: $signature");

	$end = strpos($source, "\nfunction ", (int) $start + strlen($signature));

	return substr($source, (int) $start, $end !== false ? $end - (int) $start : null);
};

test('#9018 structural contracts hold', function (string $relPath, string $signature, array $mustContain, array $mustNotContain) use ($functionBody) : void {
	$body = $functionBody($relPath, $signature);

	foreach ($mustContain as $needle) {
		expect($body)->toContain($needle);
	}

	foreach ($mustNotContain as $forbidden) {
		expect($body)->not->toContain($forbidden);
	}
})->with([
	'api_tree_move_node uses the scoped sibling renumber helper' => [
		'lib/api_tree.php',
		'function api_tree_move_node(',
		['api_tree_renumber_siblings(', 'api_tree_sort_branch($data[\'leaf_id\'], $tree_id, true, false)'],
		['$others = db_fetch_assoc_prepared('],
	],
	'api_tree_sort_branch has no static recursion counter' => [
		'lib/api_tree.php',
		'function api_tree_sort_branch(',
		['SET position = CASE id'],
		['static $level'],
	],
	'draw_dhtml_tree_level_graphing avoids array_merge in loops' => [
		'lib/html_tree.php',
		'function draw_dhtml_tree_level_graphing(',
		[],
		['array_merge('],
	],
	'create_site_branch avoids array_merge in loops' => [
		'lib/html_tree.php',
		'function create_site_branch(',
		[],
		['array_merge('],
	],
	'create_host_branch avoids array_merge in loops' => [
		'lib/html_tree.php',
		'function create_host_branch(',
		[],
		['array_merge('],
	],
	'grow_right_pane_tree JS-encodes and sanitizes the navBar markup' => [
		'lib/html_tree.php',
		'function grow_right_pane_tree(',
		['var navBar = <?php print cacti_js_encode(', 'DOMPurify.sanitize(navBar)'],
		['var navBar = "<div'],
	],
	'api_device_update_host_template filters host_graph by host_id' => [
		'lib/api_device.php',
		'function api_device_update_host_template(',
		['WHERE hg.host_id = ?', '[$device_id, $device_template_id, $device_id]'],
		[],
	],
	'push_out_data_source_custom_data indexes input fields by data_template_data_id' => [
		'lib/template.php',
		'function push_out_data_source_custom_data(',
		['$input_fields_by_dtd'],
		[],
	],
	'draw_aggregate_template_graph_config reads the template row only' => [
		'lib/api_aggregate.php',
		'function draw_aggregate_template_graph_config(',
		["WHERE graph_template_id = ?\n\t\tAND local_graph_id = 0"],
		[],
	],
]);

test('api_tree_get_main enforces show_tree, is_tree_allowed and enabled trees (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['tree_get_main']);

	expect($result['out_no_view'])->toBe('')
		->and($result['queries_no_view'])->toBe(0)
		->and($result['out_no_tree'])->toBe('')
		->and($result['queries_no_tree'])->toBe(0)
		->and($result['out_disabled'])->toBe('')
		->and($result['disabled_sql'])->toContain("enabled = 'on'")
		->and($result['out_allowed'])->toContain('Prod Tree')
		->and($result['out_allowed'])->toContain('</li></ul>')
		->and($result['out_disabled_branch'])->toBe('');
});

test('moving an inheriting branch under a new parent re-sorts its children by the new ordering (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['tree_move_inherit']);

	expect($result['parent'])->toBe(30)
		->and($result['children'])->toBe(['a', 'b', 'c']);
});

test('api_tree_move_node renumbers siblings within the same tree only (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['tree_move_node']);

	$siblingSelects = array_values(array_filter(
		$result['selects'],
		static fn (array $q) : bool => str_contains($q['sql'], 'AND position >= ?')
	));

	expect($siblingSelects)->toHaveCount(1)
		->and($siblingSelects[0]['sql'])->toContain('graph_tree_id = ?')
		->and($siblingSelects[0]['sql'])->toContain('ORDER BY position ASC')
		->and($siblingSelects[0]['params'])->toBe([7, 0, 10, 1]);

	$siblingUpdates = array_values(array_filter(
		$result['updates'],
		static fn (array $q) : bool => str_contains($q['sql'], 'SET position = ?') && str_contains($q['sql'], 'graph_tree_id = ?')
	));

	expect(array_column($siblingUpdates, 'params'))->toBe([[1, 7, '10'], [2, 7, 20], [3, 7, 21]]);
});

test('api_tree_delete_node_content deletes by parent and api_tree_sort_branch batches only changed positions (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['tree_delete_and_sort']);

	expect($result['config_sets'])->toBe(1)
		->and(array_column($result['deletes'], 'params'))->toBe([[1, 1, 2]])
		->and($result['non_recursive_min_queries'])->toBe(0)
		->and($result['non_recursive_updates'])->toHaveCount(1)
		->and($result['non_recursive_updates'][0])->toContain('CASE id WHEN 101 THEN 1 WHEN 100 THEN 2 END')
		->and($result['recursive_ordering_lookups'])->toBe(0)
		->and($result['recursive_updates'])->toHaveCount(2)
		->and($result['recursive_updates'][0])->toContain('CASE id WHEN 201 THEN 1 WHEN 200 THEN 2 END');
});

test('get_host_graph_list only adds non-templated graphs when requested and labels each graph with its own template (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['host_graph_list']);

	expect($result['where_filtered'])->toContain('gl.graph_template_id IN (5)')
		->and($result['where_all'])->toContain('gl.graph_template_id IN (5, 9, 0)')
		->and($result['where_zero'])->toContain('gl.graph_template_id IN (0)')
		->and($result['names'])->toBe(['Interface Traffic', 'CPU Usage', '(Non Graph Template)'])
		->and($result['dq_query']['sql'])->toContain('gl.host_id = ?')
		->and($result['dq_query']['sql'])->toContain('sq.id = ?')
		->and($result['dq_query']['params'])->toBe([4, 6]);
});

test('create_host_branch appends expanded graph template and data query branches for each grouping type (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['host_branch_expand']);

	expect($result['1'])->toContain("class='deviceUp'")->toContain('-gt-5-')->not->toContain('-dq-0-')
		->and($result['2'])->toContain('-dq-0-')->not->toContain('-gt-5-')
		->and($result['3'])->toContain('-gt-5-')->toContain('-dq-0-');
});

test('draw_dhtml_tree_level_graphing batches child counts and host statuses (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['tree_level_graphing']);

	expect($result['cell_queries'])->toBe(0)
		->and($result['assoc_query_count'])->toBe(2)
		->and($result['has_branch_a_closed'])->toBeTrue()
		->and($result['has_branch_b_open'])->toBeTrue()
		->and($result['has_host_up'])->toBeTrue()
		->and($result['has_host_down'])->toBeTrue()
		->and($result['class_unknown'])->toBe('deviceUnknown')
		->and($result['class_missing'])->toBe('');
});

test('api_device_enable_devices checks the poller cache count and flushes every 500 data sources (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['enable_devices']);

	expect($result['when_populated'])->toBe([])
		->and($result['when_empty'])->toBe([
			['ids' => 500, 'items' => 500],
			['ids' => 500, 'items' => 500],
			['ids' => 200, 'items' => 200],
		]);
});

test('api_delete_graphs filters data sources in WHERE and excludes aggregates in the orphan join (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['delete_graphs']);

	expect($result['disassoc_calls'])->toBe(2)
		->and(array_slice($result['events'], 0, 3))->toBe(['disassoc:10', 'disassoc:11', 'sql'])
		->and($result['ds_removed'])->toBe([[500]]);

	// the graph ids and data source ids are bound, never interpolated
	expect($result['sql_log'][0]['sql'])->toContain('gti.local_graph_id IN (?, ?)')
		->and($result['sql_log'][0]['params'])->toBe([10, 11]);

	$countSql = $result['sql_log'][1]['sql'];

	expect($countSql)->toContain('WHERE dtd.local_data_id IN (?)')
		->and($result['sql_log'][1]['params'])->toBe([500])
		->and($countSql)->toContain('HAVING graphs = 1')
		->and(substr($countSql, (int) strpos($countSql, 'HAVING')))->not->toContain('local_data_id');

	$orphanSql = $result['sql_log'][2]['sql'];

	expect($result['sql_log'][2]['params'])->toBe([500])
		->and($orphanSql)->toContain('NOT EXISTS')
		->and($orphanSql)->not->toContain('gti.local_graph_id NOT IN')
		->and($orphanSql)->toContain('HAVING COUNT(gti.local_graph_id) = 0');

	// A data source used only by an aggregate graph is orphaned; one used by a regular graph is not,
	// including a data source whose second RRD item no graph uses.
	$db = new PDO('sqlite::memory:');
	$db->exec('CREATE TABLE data_template_data (local_data_id INT)');
	$db->exec('CREATE TABLE data_template_rrd (id INT, local_data_id INT)');
	$db->exec('CREATE TABLE graph_templates_item (local_graph_id INT, task_item_id INT)');
	$db->exec('CREATE TABLE aggregate_graphs (local_graph_id INT)');
	$db->exec('INSERT INTO data_template_data VALUES (500), (501), (502), (503)');
	$db->exec('INSERT INTO data_template_rrd VALUES (1, 500), (2, 501), (3, 502), (4, 503), (5, 503)');
	$db->exec('INSERT INTO aggregate_graphs VALUES (99)');
	$db->exec('INSERT INTO graph_templates_item VALUES (99, 2), (77, 3), (88, 4)');

	$statement = $db->prepare(str_replace('IN (?)', 'IN (?, ?, ?, ?)', $orphanSql));
	$statement->execute([500, 501, 502, 503]);

	$found = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
	sort($found);

	expect($found)->toBe([500, 501]);
});

test('resequence_graphs keeps the caller local_graph_id across the repair loop (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['resequence_graphs']);

	expect($result['updates'])->toHaveCount(2);

	foreach ($result['updates'] as $update) {
		expect($update['sql'])->toContain('AND local_graph_id > 0')
			->and($update['sql'])->not->toContain('AND local_graph_id = ?');
	}
});

test('push_out_data_source_custom_data pushes templated values to every matching data source (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['push_out_custom_data']);

	expect($result['inserts'])->toHaveCount(1)
		->and($result['inserts'][0])->toContain("(50, 100, 7, 1000, 3, 'new_val')")
		->and($result['inserts'][0])->toContain("(50, 101, 7, 1001, 3, 'new_val')")
		->and($result['inserts'][0])->not->toContain('stray')
		->and($result['inserts'][0])->toContain("(70, 101, 7, 1001, 3, 'tmpl_host')")
		->and($result['inserts'][0])->not->toContain('(70, 100,');
});

test('aggregate rebuilds keep the stored member order when sort keys tie (#9036)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['aggregate_member_ties']);

	expect($result['by_source'])->toBe([102, 101])
		->and($result['by_graph'])->toBe([102, 101]);
});

test('aggregate helpers bind get_next_sequence, return false for unstacked graphs and prune per aggregate (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['aggregate_helpers']);

	expect($result['seq_found'])->toBe(9)
		->and($result['seq_missing'])->toBe(1)
		->and($result['stacked_zero'])->toBeFalse();

	$seqQueries = array_values(array_filter(
		$result['queries'],
		static fn (array $q) : bool => str_contains($q['sql'], 'FROM color_template_items')
	));

	expect($seqQueries[0]['fn'])->toBe('row_prepared')
		->and($seqQueries[0]['sql'])->toContain('WHERE color_template_id = ?')
		->and($seqQueries[0]['params'])->toBe([42]);

	$pruneQueries = array_values(array_filter(
		$result['queries'],
		static fn (array $q) : bool => str_contains($q['sql'], 'FROM aggregate_graphs_items AS pagi')
	));

	expect($pruneQueries[0]['sql'])->toContain('INNER JOIN aggregate_graphs AS ag')
		->and($pruneQueries[0]['sql'])->toContain('AND ag.local_graph_id = ?')
		->and($pruneQueries[0]['params'])->toBe([555]);

	$pruneDeletes = array_values(array_filter(
		$result['deletes'],
		static fn (string $sql) : bool => str_contains($sql, 'DELETE FROM aggregate_graphs_items')
	));

	expect($pruneDeletes[0])->toContain('aggregate_graph_id IN (?)')
		->and($pruneDeletes[0])->toContain('local_graph_id IN (?)')
		->and($result['delete_params'][0])->toBe([88, 701]);
});

test('api_device_update_host_template binds the device, template and device ids when dropping unused graph templates (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['update_host_template']);

	expect($result['unused_params'])->toBe([5, 2, 5])
		->and($result['executes'])->toContain(['sql' => 'DELETE FROM host_graph WHERE host_id = ? AND graph_template_id = ?', 'params' => [5, 33]]);
});

test('grow_right_pane_tree JS-encodes the navigation bar markup it hands to DOMPurify (#9018)', function () use ($probe) : void {
	$result = cacti_test_isolated_probe($probe, ['grow_right_pane_tree']);

	expect($result['nav_bar'])->not->toContain('<')
		->and(json_decode((string) $result['nav_bar']))->toBe("<div id='navBar' class='navBar'><a href='graph_view.php'>Graphs</a></div>");
});

test('a site shows the graphs of every template until a template is selected', function () use ($probe) : void {
	$site = 'h.site_id = 3';

	expect(cacti_test_isolated_probe($probe, ['site_graphs']))->toBe([
		['-1', $site, $site],
		['', $site, $site],
		['0', $site . ' AND (gl.graph_template_id IN (0))', $site . ' AND (gl.graph_template_id IN (0))'],
		['7,8', $site . ' AND (gl.graph_template_id IN (7,8))', $site . ' AND (gl.graph_template_id IN (7,8))'],
	]);
});

test('the tree pane titles and filters site graphs by each host grouping selector (#7448)', function () use ($probe) : void {
	$title = '<i class="bold">Tree:</i> Main Tree > <i class="bold">Site:</i>&nbsp;Main Site > <i class="bold">Leaf:</i> Edge';
	$group = $title . ' >  <i class="bold">Graph Template:</i> ';

	expect(cacti_test_isolated_probe($probe, ['host_group_data']))->toBe([
		'gt:4'       => [$group . 'Template 4', 'gl.graph_template_id = 4'],
		'dq:6'       => [$group . 'Query 6', 'gl.snmp_query_id = 6'],
		'dq:0'       => [$group . 'Non Query Based', 'gl.snmp_query_id = 0'],
		'dqi:6:eth0' => [$group . 'Query 6-> Index eth0 of query 6', "gl.snmp_query_id = 6 AND snmp_index = 'eth0'"],
		'dqi:6'      => [$group . 'Query 6-> Template Based', "gl.snmp_query_id = 6 AND snmp_index = ''"],
		'gt:abc'     => [$title, ''],
		'dqi:x:1'    => [$title, ''],
	]);
});

test('the pager of the tree pane keeps the whole host grouping selector', function () use ($probe) : void {
	foreach (cacti_test_isolated_probe($probe, ['pager_link']) as $selected => $linked) {
		expect($linked)->toBe($selected);
	}
});
