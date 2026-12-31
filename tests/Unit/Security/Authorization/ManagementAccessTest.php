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

/* The Graphs, Graph Items and Data Sources pages refuse the edit pages, saves, item changes and
 * Change Device of a graph or data source the user may not manage, as their bulk actions do,
 * and return to the full list with a message. The bulk action confirmations offer only the
 * objects the action will change and say when they skipped some. */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function management_access(string $scenario, array $request = []) : array {
	$args = [$scenario];

	foreach ($request as $name => $value) {
		$args[] = $name . '=' . $value;
	}

	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ManagementAccessProbe.php', $args);
}

function management_result(array $changes = []) : array {
	return array_merge(['returned' => true, 'messages' => [], 'headers' => [], 'writes' => []], $changes);
}

function management_denied(string $page) : array {
	return [
		'returned' => false,
		'messages' => [$page == 'graphs' ? 'permission_denied' : 'data_source_denied'],
		'headers'  => ['Location: ' . $page . '.php'],
		'writes'   => [],
	];
}

test('the graph management check allows a permitted graph and device and denies the others', function () : void {
	expect(management_access('graph_guard', ['local_graph_id' => 1]))->toBe(management_result())
		->and(management_access('graph_guard', ['local_graph_id' => 1, 'host_id' => 10]))->toBe(management_result())
		->and(management_access('graph_guard', ['local_graph_id' => 0, 'host_id' => 10]))->toBe(management_result())
		->and(management_access('graph_guard', ['local_graph_id' => 2]))->toBe(management_denied('graphs'))
		->and(management_access('graph_guard', ['local_graph_id' => 1, 'host_id' => 20]))->toBe(management_denied('graphs'))
		->and(management_access('graph_guard', ['local_graph_id' => 0, 'host_id' => 20]))->toBe(management_denied('graphs'));
});

test('the data source check allows a permitted or deviceless data source and denies the others', function () : void {
	expect(management_access('ds_guard', ['local_data_id' => 5]))->toBe(management_result())
		->and(management_access('ds_guard', ['local_data_id' => 7]))->toBe(management_result())
		->and(management_access('ds_guard', ['local_data_id' => 0, 'host_id' => 10]))->toBe(management_result())
		->and(management_access('ds_guard', ['local_data_id' => 6]))->toBe(management_denied('data_sources'))
		->and(management_access('ds_guard', ['local_data_id' => 5, 'host_id' => 20]))->toBe(management_denied('data_sources'));
});

test('a Graph Item takes only a Data Source of a Device the user may use, and keeps the one it holds', function () : void {
	$choice = static fn (int $task_item_id, array $session = []) : bool => management_access('data_source_choice', ['task_item_id' => $task_item_id] + $session)['allowed'];
	$save   = static fn (array $request) : array => management_access('items_save_source', ['save_component_item' => 1, 'local_graph_id' => 1, 'graph_type_id' => 4] + $request);

	expect($choice(50))->toBeTrue()
		->and($choice(60))->toBeFalse()
		// none, and one without a Device, which is open to a user who may use a Device
		->and($choice(0))->toBeTrue()
		->and($choice(70))->toBeTrue()
		->and($choice(70, ['session:no_devices' => 1]))->toBeFalse()
		->and($choice(0, ['session:no_devices' => 1]))->toBeTrue()
		// the Devices the lists use decide, and not the cached count of them, which can be out of date
		->and($choice(70, ['session:cached_device_count' => 0]))->toBeTrue()
		->and($choice(70, ['session:no_devices' => 1, 'session:cached_device_count' => 1]))->toBeFalse()
		// one that does not exist, and a failed lookup
		->and($choice(90))->toBeFalse()
		->and($choice(80))->toBeFalse()
		// a user without Device restrictions, and an install without authentication
		->and($choice(60, ['session:simple_device_perms' => 1]))->toBeTrue()
		->and($choice(90, ['session:simple_device_perms' => 1]))->toBeTrue()
		->and($choice(60, ['session:config_auth_method' => 0]))->toBeTrue();

	expect($save(['task_item_id' => 60]))->toBe(management_denied('graphs'))
		->and($save(['task_item_id' => 60, 'graph_template_item_id' => 8]))->toBe(management_denied('graphs'))
		->and($save(['task_item_id' => 90]))->toBe(management_denied('graphs'))
		->and($save(['task_item_id' => 50]))->toBe(management_result())
		->and($save(['task_item_id' => 70, 'graph_template_item_id' => 8]))->toBe(management_result())
		// graph item 9 holds data source item 60
		->and($save(['task_item_id' => 60, 'graph_template_item_id' => 9]))->toBe(management_result())
		->and($save(['task_item_id' => 60, 'session:simple_device_perms' => 1]))->toBe(management_result());
});

test('the Device choices of the Graph and Data Source forms follow the Devices the user may use', function () : void {
	$where = static fn (array $session = []) : array => management_access('device_choices', $session)['where'];

	expect($where())->toBe(['id IN (10)', 'dl.host_id IN (10, 0)'])
		// the rows without a Device are open to a user who may use a Device
		->and($where(['session:no_devices' => 1]))->toBe(['1 = 0', '1 = 0'])
		// the Devices are read once for a request
		->and(management_access('device_choices')['lookups'])->toBe(1)
		// nothing is added for a user without Device restrictions, or without authentication
		->and($where(['session:simple_device_perms' => 1]))->toBe(['', ''])
		->and($where(['session:config_auth_method' => 0]))->toBe(['', '']);
});

test('graph and data source edit, save, item and change device requests stop at the check', function () : void {
	foreach ([
		['graphs_form_save', ['local_graph_id' => 2, 'host_id' => 20]],
		['graphs_form_save', ['local_graph_id' => 1, 'host_id' => 20]],
		['item_remove', ['id' => 9, 'local_graph_id' => 2]],
		['item_movedown', ['id' => 9, 'local_graph_id' => 2]],
		['item_moveup', ['id' => 9, 'local_graph_id' => 2]],
		['items_form_save', ['save_component_item' => 1, 'local_graph_id' => 2]],
		['graphs_case_item', ['id' => 2]],
		['graphs_case_lock', ['id' => 2]],
		['graphs_case_edit', ['id' => 2]],
		['graphs_change_device', ['host_id' => 20]],
		['items_case_item_edit', ['local_graph_id' => 2]],
		['items_case_item_edit', ['session:sess_gitems_local_graph_id' => 2]],
	] as [$scenario, $request]) {
		expect(management_access($scenario, $request))->toBe(management_denied('graphs'), $scenario);
	}

	foreach ([
		['ds_form_save', ['local_data_id' => 6, 'save_component_data_source' => 1]],
		['ds_form_save', ['local_data_id' => 5, 'host_id' => 20, 'save_component_data_source' => 1]],
		['ds_edit', ['id' => 6]],
		['ds_case_data_edit', ['id' => 6]],
		['ds_change_device', ['host_id' => 20]],
	] as [$scenario, $request]) {
		expect(management_access($scenario, $request))->toBe(management_denied('data_sources'), $scenario);
	}

	expect(management_access('graphs_form_save', ['local_graph_id' => 1, 'host_id' => 10]))->toBe(management_result())
		->and(management_access('items_case_item_edit', ['session:sess_gitems_local_graph_id' => 1]))->toBe(management_result())
		->and(management_access('items_case_item_edit', ['local_graph_id' => 1, 'session:sess_gitems_local_graph_id' => 2]))->toBe(management_result())
		->and(management_access('items_form_save', ['save_component_item' => 1, 'local_graph_id' => 1]))->toBe(management_result())
		->and(management_access('ds_edit', ['id' => 5]))->toBe(management_result())
		->and(management_access('ds_edit', ['id' => 7]))->toBe(management_result())
		->and(management_access('item_remove', ['id' => 9, 'local_graph_id' => 1]))->toBe(management_result(['writes' => ['DELETE FROM graph_templates_item WHERE id = ?']]));
});

test('a bulk graph or data source action says so when it skips an item the user may not manage', function () : void {
	expect(management_access('graphs_bulk_filter', ['selected_items' => '1,2']))->toBe(management_result(['messages' => ['permission_denied'], 'selected' => [1]]))
		->and(management_access('graphs_bulk_filter', ['selected_items' => '1']))->toBe(management_result(['selected' => [1]]))
		->and(management_access('ds_bulk_filter', ['selected_items' => '5,6,7']))->toBe(management_result(['messages' => ['permission_denied'], 'selected' => [5, 7]]))
		->and(management_access('ds_bulk_filter', ['selected_items' => '5,7']))->toBe(management_result(['selected' => [5, 7]]));
});

test('the bulk action confirmations list only the graphs and data sources the action will change', function () : void {
	$graphs  = management_access('graph_confirm', ['chk_1' => 'on', 'chk_2' => 'on', 'drp_action' => '1']);
	$sources = management_access('ds_confirm', ['chk_5' => 'on', 'chk_6' => 'on', 'chk_7' => 'on']);
	$forged  = management_access('graph_confirm', ['chk_2' => 'on']);
	$own     = management_access('ds_confirm', ['chk_5' => 'on']);

	expect($graphs['list'])->toBe('<li>Graph 1</li>')
		->and($graphs['array'])->toBe(['1'])
		->and($graphs['messages'])->toBe(['permission_denied'])
		->and($sources['list'])->toBe('<li>Data Source 5</li><li>Data Source 7</li>')
		->and($sources['array'])->toBe(['5', '7'])
		->and($sources['messages'])->toBe(['permission_denied'])
		->and($forged['list'])->toBe('')
		->and($forged['array'])->toBe([])
		->and($forged['messages'])->toBe(['permission_denied'])
		->and($own['list'])->toBe('<li>Data Source 5</li>')
		->and($own['messages'])->toBe([]);
});
