<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

$root = dirname(__DIR__, 4);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('managing graphs and data sources ignores the Hide Disabled Devices setting', function () use ($root) {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/HideDisabledManagementProbe.php');

	expect($res['graph_view'])->toBeFalse()
		->and($res['device_view'])->toBeFalse()
		->and($res['graph_manage'])->toBeTrue()
		->and($res['device_manage'])->toBeTrue()
		->and($res['data_source_authorized'])->toBeTrue();

	$source = file_get_contents($root . '/graphs.php');
	$body   = substr($source, strpos($source, 'function form_actions()'), 1200);

	expect($body)->toContain('is_graph_allowed((int) $local_graph_id, 0, false)');
});

test('a denied data source edit redirects to the full Data Sources page', function () {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/HideDisabledManagementProbe.php', array('denied'));

	expect($res['messages'])->toBe(array('data_source_denied'))
		->and($res['location'])->toBe('Location: data_sources.php');
});

test('graphs.php filters bulk selected_items with is_graph_allowed()', function () use ($root) {
	$source = file_get_contents($root . '/graphs.php');
	$pos = strpos($source, 'function form_actions()');
	$body = substr($source, $pos, 1200);

	expect($body)->toContain('is_graph_allowed(');
});

test('data_sources.php enforces data_source_authorized() in form_actions, ds_rrd_remove, ds_rrd_add, and ds_edit', function () use ($root) {
	$source = file_get_contents($root . '/data_sources.php');

	$actBody = substr($source, strpos($source, 'function form_actions()'), 1200);
	expect($actBody)->toContain('data_source_authorized(');

	$rmBody = substr($source, strpos($source, 'function ds_rrd_remove()'), 800);
	expect($rmBody)->toContain('data_source_authorized(');

	$addBody = substr($source, strpos($source, 'function ds_rrd_add()'), 800);
	expect($addBody)->toContain('data_source_authorized(');

	$editBody = substr($source, strpos($source, 'function ds_edit()'), 1200);
	expect($editBody)->toContain('data_source_authorized(');
});

test('api_device_remove_multi() normalizes device_ids with intval and uses prepared queries', function () use ($root) {
	$source = file_get_contents($root . '/lib/api_device.php');
	$pos = strpos($source, 'function api_device_remove_multi(');
	$body = substr($source, $pos, 3000);

	expect($body)->toContain("array_map('intval'")
		->and($body)->toContain('WHERE host_id IN ($placeholders)')
		->and($body)->not->toContain('WHERE host_id IN (\' . implode(\', \', $device_ids)');
});

test('install/functions.php disables network access when parsing template XML', function () use ($root) {
	$source = file_get_contents($root . '/install/functions.php');

	expect($source)->toContain("simplexml_load_string(\$xml, 'SimpleXMLElement', LIBXML_NONET)");
});

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function graph_management_auth_probe(string $scenario, array $request = []) : array {
	$args = [$scenario];

	foreach ($request as $name => $value) {
		$args[] = $name . '=' . $value;
	}

	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GraphManagementAuthProbe.php', $args);
}

test('the graph management guard allows a permitted graph and device and denies the others', function () : void {
	$denied  = ['returned' => false, 'messages' => ['permission_denied'], 'writes' => []];
	$allowed = ['returned' => true, 'messages' => [], 'writes' => []];

	expect(graph_management_auth_probe('graph_guard', ['local_graph_id' => 1]))->toBe($allowed)
		->and(graph_management_auth_probe('graph_guard', ['local_graph_id' => 1, 'host_id' => 10]))->toBe($allowed)
		->and(graph_management_auth_probe('graph_guard', ['local_graph_id' => 0, 'host_id' => 10]))->toBe($allowed)
		->and(graph_management_auth_probe('graph_guard', ['local_graph_id' => 2]))->toBe($denied)
		->and(graph_management_auth_probe('graph_guard', ['local_graph_id' => 1, 'host_id' => 20]))->toBe($denied)
		->and(graph_management_auth_probe('graph_guard', ['local_graph_id' => 0, 'host_id' => 20]))->toBe($denied);
});

test('the data source guard allows a permitted or deviceless data source and denies the others', function () : void {
	$denied  = ['returned' => false, 'messages' => ['permission_denied'], 'writes' => []];
	$allowed = ['returned' => true, 'messages' => [], 'writes' => []];

	expect(graph_management_auth_probe('ds_guard', ['local_data_id' => 5]))->toBe($allowed)
		->and(graph_management_auth_probe('ds_guard', ['local_data_id' => 7]))->toBe($allowed)
		->and(graph_management_auth_probe('ds_guard', ['local_data_id' => 0, 'host_id' => 10]))->toBe($allowed)
		->and(graph_management_auth_probe('ds_guard', ['local_data_id' => 6]))->toBe($denied)
		->and(graph_management_auth_probe('ds_guard', ['local_data_id' => 5, 'host_id' => 20]))->toBe($denied);
});

test('graph and data source edit, save, item and change device requests stop at the guard', function () : void {
	$denied = ['returned' => false, 'messages' => ['permission_denied'], 'writes' => []];

	foreach ([
		['graphs_form_save', ['local_graph_id' => 2, 'host_id' => 20]],
		['graphs_form_save', ['local_graph_id' => 1, 'host_id' => 20]],
		['ds_form_save', ['local_data_id' => 6, 'save_component_data_source' => 1]],
		['ds_form_save', ['local_data_id' => 5, 'host_id' => 20, 'save_component_data_source' => 1]],
		['item_remove', ['id' => 9, 'local_graph_id' => 2]],
		['item_movedown', ['id' => 9, 'local_graph_id' => 2]],
		['item_moveup', ['id' => 9, 'local_graph_id' => 2]],
		['items_form_save', ['save_component_item' => 1, 'local_graph_id' => 2]],
		['graphs_case_item', ['id' => 2]],
		['graphs_case_lock', ['id' => 2]],
		['graphs_case_edit', ['id' => 2]],
		['graphs_change_device', ['host_id' => 20]],
		['items_case_item_edit', ['local_graph_id' => 2]],
		['ds_case_data_edit', ['id' => 6]],
		['ds_change_device', ['host_id' => 20]],
	] as [$scenario, $request]) {
		expect(graph_management_auth_probe($scenario, $request))->toBe($denied, $scenario);
	}

	expect(graph_management_auth_probe('graphs_form_save', ['local_graph_id' => 1, 'host_id' => 10]))->toBe(['returned' => true, 'messages' => [], 'writes' => []])
		->and(graph_management_auth_probe('items_form_save', ['save_component_item' => 1, 'local_graph_id' => 1]))->toBe(['returned' => true, 'messages' => [], 'writes' => []])
		->and(graph_management_auth_probe('item_remove', ['id' => 9, 'local_graph_id' => 1]))->toBe(['returned' => true, 'messages' => [], 'writes' => ['DELETE FROM graph_templates_item WHERE id = ?']]);
});

test('a bulk graph or data source action says so when it skips an item the user may not use', function () : void {
	expect(graph_management_auth_probe('graphs_bulk_filter', ['selected_items' => '1,2']))->toBe(['returned' => true, 'messages' => ['permission_denied'], 'writes' => [], 'selected' => [1]])
		->and(graph_management_auth_probe('graphs_bulk_filter', ['selected_items' => '1']))->toBe(['returned' => true, 'messages' => [], 'writes' => [], 'selected' => [1]])
		->and(graph_management_auth_probe('ds_bulk_filter', ['selected_items' => '5,6,7']))->toBe(['returned' => true, 'messages' => ['permission_denied'], 'writes' => [], 'selected' => [5, 7]])
		->and(graph_management_auth_probe('ds_bulk_filter', ['selected_items' => '5,7']))->toBe(['returned' => true, 'messages' => [], 'writes' => [], 'selected' => [5, 7]]);
});
