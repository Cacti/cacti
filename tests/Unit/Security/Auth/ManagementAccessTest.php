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
 * The Graphs and Data Sources pages check the permissions of the graph or data
 * source on every edit page, save, item change and bulk action, and do not
 * apply the "Hide Disabled Devices" display setting to its management. The
 * devices, graphs and users are described in ManagementAccessProbe.php.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

const MANAGEMENT_ADMIN      = 1;
const MANAGEMENT_RESTRICTED = 3;
const MANAGEMENT_GROUP      = 5;

function management_access(string $page, int $user, array $request, array $options = []) : array {
	$scenario = ['page' => $page, 'user' => $user, 'request' => $request] + $options;

	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ManagementAccessProbe.php', [json_encode($scenario, JSON_THROW_ON_ERROR)]);
}

function management_refused(string $page) : array {
	return ['reached' => [], 'messages' => ['permission_denied'], 'location' => 'Location: ' . $page];
}

dataset('graph requests', [
	'items list'  => [['action' => 'item'], 'id', 'item'],
	'edit page'   => [['action' => 'graph_edit'], 'id', 'graph_edit'],
	'lock'        => [['action' => 'lock'], 'id', 'graph_edit'],
	'unlock'      => [['action' => 'unlock'], 'id', 'graph_edit'],
	'item order'  => [['action' => 'ajax_dnd', 'item_ids' => ['101']], 'id', 'UPDATE'],
	'item editor' => [['action' => 'item_edit'], 'local_graph_id', 'item_edit'],
	'item remove' => [['action' => 'item_remove', 'id' => 101], 'local_graph_id', 'DELETE'],
	'item up'     => [['action' => 'item_moveup', 'id' => 101], 'local_graph_id', 'move_graph_group'],
	'item down'   => [['action' => 'item_movedown', 'id' => 101], 'local_graph_id', 'move_graph_group'],
	'graph save'  => [['action' => 'save', 'save_component_graph' => 1, 'host_id' => 0], 'local_graph_id', 'save'],
	'input save'  => [['action' => 'save', 'save_component_input' => 1, 'host_id' => 0], 'local_graph_id', 'save'],
	'item save'   => [['action' => 'save', 'save_component_item' => 1, 'graph_template_item_id' => 101], 'local_graph_id', 'save'],
]);

dataset('data source requests', [
	'edit page'   => [['action' => 'ds_edit'], 'id', 'ds_edit'],
	'data page'   => [['action' => 'data_edit'], 'id', 'data_edit'],
	'enable'      => [['action' => 'ds_enable'], 'id', 'api_data_source_enable'],
	'disable'     => [['action' => 'ds_disable'], 'id', 'api_data_source_disable'],
	'add item'    => [['action' => 'rrd_add'], 'id', 'INSERT'],
	'remove item' => [['action' => 'rrd_remove', 'id' => 101], 'local_data_id', 'DELETE'],
	'data save'   => [['action' => 'save', 'save_component_data' => 1], 'local_data_id', 'save'],
	'source save' => [['action' => 'save', 'save_component_data_source' => 1, 'host_id' => 0], 'local_data_id', 'save'],
	'template'    => [['action' => 'save', 'save_component_data_source_new' => 1, 'data_template_id' => 1], 'local_data_id', 'save'],
]);

test('a graph request reaches the graphs the user may manage and no others', function (array $request, string $key, string $reached) : void {
	foreach ([
		[MANAGEMENT_ADMIN, [1, 2, 3, 4, 5, 6, 7], []],
		[MANAGEMENT_RESTRICTED, [1, 3, 7], [2, 4, 5]],
	] as [$user, $allowed, $refused]) {
		foreach ($allowed as $id) {
			$result = management_access('graphs.php', $user, [$key => $id] + $request);

			expect($result['reached'][0][0] ?? null)->toBe($reached, "user $user graph $id")
				->and($result['messages'])->toBe([]);
		}

		foreach ($refused as $id) {
			expect(management_access('graphs.php', $user, [$key => $id] + $request))->toBe(management_refused('graphs.php'), "user $user graph $id");
		}
	}
})->with('graph requests');

test('a data source request reaches the data sources the user may manage and no others', function (array $request, string $key, string $reached) : void {
	foreach ([
		[MANAGEMENT_ADMIN, [1, 2, 3, 4, 5, 6], []],
		[MANAGEMENT_RESTRICTED, [1, 3, 4], [2, 5, 6]],
	] as [$user, $allowed, $refused]) {
		foreach ($allowed as $id) {
			$result = management_access('data_sources.php', $user, [$key => $id] + $request);

			expect($result['reached'][0][0] ?? null)->toBe($reached, "user $user data source $id")
				->and($result['messages'])->toBe([]);
		}

		foreach ($refused as $id) {
			expect(management_access('data_sources.php', $user, [$key => $id] + $request))->toBe(management_refused('data_sources.php'), "user $user data source $id");
		}
	}
})->with('data source requests');

test('the disabled device setting does not change what a user may manage', function (string $hide_disabled) : void {
	foreach ([MANAGEMENT_ADMIN, MANAGEMENT_RESTRICTED] as $user) {
		$options = ['hide_disabled' => $hide_disabled];
		$graph   = management_access('graphs.php', $user, ['action' => 'actions', 'drp_action' => '1', 'delete_type' => 1, 'selected_items' => '[1,3]'], $options);
		$enable  = management_access('data_sources.php', $user, ['action' => 'actions', 'drp_action' => '3', 'selected_items' => '[1,3]'], $options);
		$delete  = management_access('data_sources.php', $user, ['action' => 'actions', 'drp_action' => '1', 'selected_items' => '[1,3]'], $options);

		expect($graph['reached'])->toBe([['api_delete_graphs', [1, 3], 1]])
			->and($enable['reached'])->toBe([['api_data_source_enable', 1], ['api_data_source_enable', 3]])
			->and($delete['reached'])->toBe([['api_data_source_remove_multi', [1, 3]]])
			->and($graph['messages'])->toBe([]);
	}
})->with(['on', '']);

test('a new graph or data source needs a permitted device or none', function () : void {
	foreach ([
		['graphs.php', ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => 0]],
		['graphs.php', ['action' => 'save', 'save_component_graph_new' => 1, 'graph_template_id' => 1]],
		['data_sources.php', ['action' => 'save', 'save_component_data_source_new' => 1, 'local_data_id' => 0, 'data_template_id' => 1]],
	] as [$page, $request]) {
		foreach ([0, -1, 10, 11] as $host_id) {
			expect(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => $host_id] + $request)['reached'])->toBe([['save']], "$page device $host_id");
		}

		expect(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => 20] + $request))->toBe(management_refused($page))
			->and(management_access($page, MANAGEMENT_ADMIN, ['host_id' => 20] + $request)['reached'])->toBe([['save']]);
	}

	expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'graph_edit'])['reached'])->toBe([['graph_edit']])
		->and(management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'ds_edit'])['reached'])->toBe([['ds_edit']]);
});

test('a save may keep the device of its object but not move it to a device the user may not use', function () : void {
	foreach ([
		['graphs.php', ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => 1]],
		['data_sources.php', ['action' => 'save', 'save_component_data_source' => 1, 'local_data_id' => 1]],
	] as [$page, $request]) {
		expect(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => 10] + $request)['reached'])->toBe([['save']])
			->and(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => 11] + $request)['reached'])->toBe([['save']])
			->and(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => 20] + $request))->toBe(management_refused($page));
	}

	/* form_save() takes the previous device when the device is not a number */
	expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => 1, 'host_id' => 'own', 'host_id_prev' => 20]))->toBe(management_refused('graphs.php'))
		->and(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => 1, 'host_id' => 'own', 'host_id_prev' => 10])['reached'])->toBe([['save']]);

	/* the device of this data source has no row, and an administrator may still save it */
	expect(management_access('data_sources.php', MANAGEMENT_ADMIN, ['action' => 'save', 'save_component_data_source' => 1, 'local_data_id' => 6, 'host_id' => 99])['reached'])->toBe([['save']]);
});

test('the item editor checks the graph it takes from the session', function () : void {
	$session = ['session' => ['sess_graphs_local_graph_id' => '2']];

	expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'item_edit'], $session))->toBe(management_refused('graphs.php'))
		->and(management_access('graphs.php', MANAGEMENT_ADMIN, ['action' => 'item_edit'], $session)['reached'])->toBe([['item_edit']])
		->and(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'item_edit', 'local_graph_id' => 1], $session)['reached'])->toBe([['item_edit']]);
});

test('the item editor draws only an item of the graph it checked', function () : void {
	$draw = fn (int $id) : array => management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'item_edit', 'local_graph_id' => 1, 'host_id' => 10, 'data_template_id' => -1, 'id' => $id], ['draw_item' => true])['reached'];

	expect($draw(101))->toBe([['item_form', 101, 'WHERE (h.id = 10) OR (dtr.id=21) ORDER BY name']])
		->and($draw(102))->toBe([['item_form', '0', 'WHERE h.id = 10 ORDER BY name']])
		->and($draw(999))->toBe([['item_form', '0', 'WHERE h.id = 10 ORDER BY name']]);
});

test('a bulk action changes only the objects the user may manage and says when it skips some', function () : void {
	foreach ([
		['graphs.php', '[1,2,3,7]', ['drp_action' => '1', 'delete_type' => 1], [['api_delete_graphs', [1, 3, 7], 1]]],
		['graphs.php', '[1,2]', ['drp_action' => '6'], [['api_reapply_suggested_graph_title', 1]]],
		['data_sources.php', '[1,2,3,4]', ['drp_action' => '1'], [['api_data_source_remove_multi', [1, 3, 4]]]],
		['data_sources.php', '[1,2]', ['drp_action' => '2'], [['api_data_source_disable', 1]]],
		['data_sources.php', '[1,2]', ['drp_action' => '4', 'host_id' => 11], [['api_data_source_change_host', [1], 11]]],
		['data_sources.php', '[1,2]', ['drp_action' => '5'], [['api_reapply_suggested_data_source_data', 1]]],
		['graphs.php', '[2]', ['drp_action' => '1'], []],
		['graphs.php', '[0]', ['drp_action' => '1'], []],
		['data_sources.php', '[2]', ['drp_action' => '1'], []],
		['data_sources.php', '[0]', ['drp_action' => '1'], []],
		['data_sources.php', '["",1]', ['drp_action' => '1'], [['api_data_source_remove_multi', [1]]]],
	] as [$page, $items, $request, $reached]) {
		$result = management_access($page, MANAGEMENT_RESTRICTED, ['action' => 'actions', 'selected_items' => $items] + $request);

		expect($result)->toBe(['reached' => $reached, 'messages' => ['permission_denied'], 'location' => 'Location: ' . $page], $page . ' ' . $items);
	}

	$admin = management_access('graphs.php', MANAGEMENT_ADMIN, ['action' => 'actions', 'selected_items' => '[1,2,3,4,5,6,7]', 'drp_action' => '1', 'delete_type' => 1]);

	expect($admin['reached'])->toBe([['api_delete_graphs', [1, 2, 3, 4, 5, 6, 7], 1]])
		->and($admin['messages'])->toBe([]);
});

test('the data source rows of a template are not an object the page may change', function () : void {
	foreach ([['action' => 'ds_enable', 'id' => 0], ['action' => 'ds_disable', 'id' => 0], ['action' => 'actions', 'drp_action' => '1', 'selected_items' => '[0]']] as $request) {
		foreach ([MANAGEMENT_ADMIN, MANAGEMENT_RESTRICTED] as $user) {
			expect(management_access('data_sources.php', $user, $request))->toBe(management_refused('data_sources.php'));
		}
	}
});

test('Change Device refuses a device the user may not use', function () : void {
	foreach (['graphs.php' => '5', 'data_sources.php' => '4'] as $page => $action) {
		$request = ['action' => 'actions', 'selected_items' => '[1]', 'drp_action' => $action];

		expect(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => 20] + $request))->toBe(management_refused($page))
			->and(management_access($page, MANAGEMENT_ADMIN, ['host_id' => 20] + $request)['reached'])->toHaveCount(1)
			->and(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => 0] + $request)['reached'])->toHaveCount(1);
	}
});

test('a bulk confirmation lists only the objects the action will change', function () : void {
	foreach (['graphs.php' => ['6', 'Graph'], 'data_sources.php' => ['5', 'Data Source']] as $page => [$action, $title]) {
		$request = ['action' => 'actions', 'drp_action' => $action, 'chk_1' => 'on', 'chk_2' => 'on', 'chk_3' => 'on'];
		$mixed   = management_access($page, MANAGEMENT_RESTRICTED, $request);
		$admin   = management_access($page, MANAGEMENT_ADMIN, $request);

		expect($mixed['reached'])->toBe([['confirm', ['1', '3'], "<li>$title 1</li><li>$title 3</li>"]])
			->and($mixed['messages'])->toBe(['permission_denied'])
			->and($admin['reached'][0][1])->toBe(['1', '2', '3'])
			->and($admin['messages'])->toBe([]);
	}
});

test('every graph permission method lets an administrator manage every object', function (int $method) : void {
	foreach ([1, 2, 3, 4, 5, 6, 7] as $id) {
		expect(management_access('graphs.php', MANAGEMENT_ADMIN, ['action' => 'graph_edit', 'id' => $id], ['method' => $method])['reached'])->toBe([['graph_edit']])
			->and(management_access('data_sources.php', MANAGEMENT_ADMIN, ['action' => 'ds_edit', 'id' => $id], ['method' => $method])['reached'])->toBe([['ds_edit']]);
	}
})->with([1, 2, 3, 4]);

/* rows that put a data source item of a device the user may not use on graph 1, 3 or 7 */
function management_link(int $local_graph_id, int $task_item_id) : string {
	return "INSERT INTO graph_templates_item (id, local_graph_id, task_item_id, local_graph_template_item_id) VALUES (900 + $local_graph_id, $local_graph_id, $task_item_id, 502)";
}

test('a graph item may use only a data source the user may manage or the one it already holds', function (string $hide_disabled) : void {
	$options = ['write' => true, 'hide_disabled' => $hide_disabled, 'sql' => [management_link(1, 22)]];
	$request = ['action' => 'save', 'save_component_item' => 1, 'local_graph_id' => 1, 'graph_type_id' => 4, 'sequence' => 1, 'alpha' => 'FF', 'alpha2' => 'FF'];

	/* item 0 is a new item, and item 901 holds data source item 22 */
	foreach ([[0, 0], [0, 21], [0, 23], [0, 24], [0, 29], [101, 21], [101, 23], [901, 22], [901, 21], [901, 0]] as [$item, $source]) {
		$result = management_access('graphs.php', MANAGEMENT_RESTRICTED, ['graph_template_item_id' => $item, 'task_item_id' => $source] + $request, $options);

		expect($result['reached'])->toBe([['item', $item, $source]], "item $item data source item $source")
			->and($result['messages'])->toBe([1]);
	}

	foreach ([[0, 22], [101, 22], [901, 28]] as [$item, $source]) {
		$save = ['graph_template_item_id' => $item, 'task_item_id' => $source] + $request;

		expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, $save, $options))->toBe(management_refused('graphs.php'), "item $item data source item $source")
			->and(management_access('graphs.php', MANAGEMENT_ADMIN, $save, $options)['reached'])->toBe([['item', $item, $source]])
			->and(management_access('graphs.php', MANAGEMENT_GROUP, $save, $options)['reached'])->toBe([['item', $item, $source]]);
	}
})->with(['on', '']);

test('a graph template input may use only a data source the user may manage or the one its items hold', function (string $hide_disabled) : void {
	$options = ['write' => true, 'hide_disabled' => $hide_disabled, 'sql' => ['UPDATE graph_local SET graph_template_id = 5 WHERE id = 1', 'UPDATE graph_templates_item SET local_graph_template_item_id = 501 WHERE id = 101']];
	$held    = ['sql' => [...$options['sql'], 'UPDATE graph_templates_item SET task_item_id = 22 WHERE id = 101']] + $options;
	$mixed   = ['sql' => [...$held['sql'], 'INSERT INTO graph_templates_item (id, local_graph_id, task_item_id, local_graph_template_item_id) VALUES (103, 1, 21, 501)']] + $options;
	$request = ['action' => 'save', 'save_component_input' => 1, 'local_graph_id' => 1, 'host_id' => 10, 'host_id_prev' => 10];

	foreach ([[0, $options], [21, $options], [23, $options], [24, $options], [29, $options], [22, $held], [21, $held]] as [$source, $rows]) {
		$result = management_access('graphs.php', MANAGEMENT_RESTRICTED, ['task_item_id_51' => $source] + $request, $rows);

		expect($result['reached'])->toBe([['UPDATE', [$source, 101]]], "data source item $source")
			->and($result['messages'])->toBe([]);
	}

	foreach ([[22, $options, 1], [28, $held, 1], [22, $mixed, 2]] as [$source, $rows, $writes]) {
		$save = ['task_item_id_51' => $source] + $request;

		expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, $save, $rows))->toBe(management_refused('graphs.php'), "data source item $source")
			->and(management_access('graphs.php', MANAGEMENT_ADMIN, $save, $rows)['reached'])->toHaveCount($writes)
			->and(management_access('graphs.php', MANAGEMENT_GROUP, $save, $rows)['reached'])->toHaveCount($writes);
	}
})->with(['on', '']);

test('deleting graphs with their data sources skips a graph whose data source the user may not manage', function () : void {
	$request = ['action' => 'actions', 'drp_action' => '1', 'selected_items' => '[1,3,7]'];
	$delete  = fn (int $user, array $sql, array $extra = []) : array => management_access('graphs.php', $user, $extra + $request, ['sql' => $sql]);

	/* data source 8 would be deleted with graph 1, also when delete_type is not sent */
	foreach ([['delete_type' => 2], []] as $type) {
		$result = $delete(MANAGEMENT_RESTRICTED, [management_link(1, 28)], $type);

		expect($result['reached'])->toBe([['api_delete_graphs', [3, 7], 2]])
			->and($result['messages'])->toBe(['permission_denied']);
	}

	/* two selected graphs that share it are both skipped */
	expect($delete(MANAGEMENT_RESTRICTED, [management_link(1, 28), management_link(3, 28)], ['delete_type' => 2])['reached'])->toBe([['api_delete_graphs', [7], 2]]);

	/* it stays when the data sources are left, another graph uses it, or only an aggregate graph is deleted */
	foreach ([
		[[management_link(1, 28)], 1],
		[[management_link(1, 22)], 2],
		[[management_link(7, 28)], 2],
		[[management_link(1, 23), management_link(3, 24)], 2],
	] as [$sql, $type]) {
		$result = $delete(MANAGEMENT_RESTRICTED, $sql, ['delete_type' => $type]);

		expect($result['reached'])->toBe([['api_delete_graphs', [1, 3, 7], $type]])
			->and($result['messages'])->toBe([]);
	}

	foreach ([MANAGEMENT_ADMIN, MANAGEMENT_GROUP] as $user) {
		$result = $delete($user, [management_link(1, 28)], ['delete_type' => 2]);

		expect($result['reached'])->toBe([['api_delete_graphs', [1, 3, 7], 2]])
			->and($result['messages'])->toBe([]);
	}
});

test('changing the device of a graph needs permission for the data sources that move with it', function () : void {
	$options = ['write' => true, 'sql' => [management_link(1, 22)]];
	$bulk    = ['action' => 'actions', 'drp_action' => '5', 'selected_items' => '[1,3]', 'host_id' => 11];
	$save    = ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => 1, 'graph_template_graph_id' => 1, 'graph_template_id' => 0, 'graph_template_id_prev' => 0];
	$moved   = management_access('graphs.php', MANAGEMENT_RESTRICTED, $bulk, $options);

	expect($moved['reached'])->toBe([['api_graph_change_device', 3, 11]])
		->and($moved['messages'])->toBe(['permission_denied', 'moved_3']);

	foreach ([MANAGEMENT_ADMIN, MANAGEMENT_GROUP] as $user) {
		expect(management_access('graphs.php', $user, $bulk, $options)['reached'])->toBe([['api_graph_change_device', 1, 11], ['api_graph_change_device', 3, 11]])
			->and(management_access('graphs.php', $user, ['host_id' => 11, 'host_id_prev' => 10] + $save, $options)['reached'])->toBe([['api_graph_change_device', 1, 11]]);
	}

	/* form_save() moves the data sources whenever the two device fields differ */
	foreach ([[11, 10], [10, 11], [0, 10]] as [$host_id, $previous]) {
		$request = ['host_id' => $host_id, 'host_id_prev' => $previous] + $save;

		expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, $request, $options))->toBe(management_refused('graphs.php'), "device $host_id")
			->and(management_access('graphs.php', MANAGEMENT_RESTRICTED, $request, ['write' => true])['reached'])->toEqual([['api_graph_change_device', 1, $host_id]]);
	}

	/* a graph that keeps its device can be saved with the data source it holds */
	$kept = management_access('graphs.php', MANAGEMENT_RESTRICTED, ['host_id' => 10, 'host_id_prev' => 10] + $save, $options);

	expect($kept['reached'])->toBe([])
		->and($kept['messages'])->toBe([1]);
});

test('deleting data sources with their graphs or graph items skips one used by a graph the user may not manage', function (int $type, array $all, array $permitted) : void {
	$request = ['action' => 'actions', 'drp_action' => '1', 'delete_type' => $type, 'selected_items' => '[1,3,4]'];
	$rows    = ['sql' => [management_link(3, 23), 'INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES (950, 2, 21), (951, 7, 23)']];
	$own     = ['sql' => [management_link(3, 23)]];

	/* graph 2 uses data source 1 and may not be managed; graph 7 uses data source 3 and may */
	foreach (['on', ''] as $hide_disabled) {
		$result = management_access('data_sources.php', MANAGEMENT_RESTRICTED, $request, ['hide_disabled' => $hide_disabled] + $rows);

		expect($result['reached'])->toBe([$permitted, ['api_data_source_remove_multi', [3, 4]]])
			->and($result['messages'])->toBe(['permission_denied']);

		foreach ([MANAGEMENT_ADMIN, MANAGEMENT_GROUP] as $user) {
			$result = management_access('data_sources.php', $user, $request, ['hide_disabled' => $hide_disabled] + $rows);

			expect(end($result['reached']))->toBe(['api_data_source_remove_multi', [1, 3, 4]])
				->and($result['messages'])->toBe([]);
		}

		$result = management_access('data_sources.php', MANAGEMENT_RESTRICTED, $request, ['hide_disabled' => $hide_disabled] + $own);

		expect($result['reached'])->toBe([$all, ['api_data_source_remove_multi', [1, 3, 4]]])
			->and($result['messages'])->toBe([]);
	}

	/* nothing is left to delete */
	expect(management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['selected_items' => '[1]'] + $request, $rows))->toBe(management_refused('data_sources.php'))
		->and(management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['delete_type' => 1] + $request, $rows)['reached'])->toBe([['api_data_source_remove_multi', [1, 3, 4]]]);
})->with([
	'graph items' => [2, ['DELETE', [21, 23, 24]], ['DELETE', [23, 24]]],
	'graphs'      => [3, ['api_graph_remove_multi', ['1' => 1, '3' => 3]], ['api_graph_remove_multi', ['3' => 3, '7' => 7]]],
]);
