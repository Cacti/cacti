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
const MANAGEMENT_EXCEPTIONS = 6;

function management_access(string $page, int $user, array $request, array $options = []) : array {
	$scenario = ['page' => $page, 'user' => $user, 'request' => $request] + $options;

	$probe    = dirname(__DIR__, 3) . '/fixtures/Core/ManagementAccessProbe.php';

	/* Windows has neither extension, so there every request starts its own process */
	if (!function_exists('pcntl_fork') || !function_exists('posix_kill') || getenv('CACTI_PROBE_ISOLATED') === '1') {
		return cacti_test_isolated_probe($probe, [json_encode($scenario, JSON_THROW_ON_ERROR)]);
	}

	static $pipes = [];

	/* the probe loads other functions for each of these keys */
	$kind = json_encode(['page' => $page] + array_intersect_key($options, array_flip(['write', 'template', 'draw_item', 'list', 'draw_edit'])), JSON_THROW_ON_ERROR);

	if (!isset($pipes[$kind])) {
		$process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $probe, $kind, 'serve'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $opened);

		if (!is_resource($process)) {
			throw new RuntimeException('Cannot start ' . basename($probe));
		}

		$pipes[$kind] = $opened;

		register_shutdown_function(static function () use ($process, $opened) : void {
			fclose($opened[0]);
			stream_get_contents($opened[1]);
			proc_close($process);
		});
	}

	fwrite($pipes[$kind][0], json_encode($scenario, JSON_THROW_ON_ERROR) . "\n");

	$answer = json_decode((string) fgets($pipes[$kind][1]), true);

	if (!is_array($answer) || !isset($answer['verdict'])) {
		throw new RuntimeException(basename($probe) . ' failed: ' . ($answer['error'] ?? 'no verdict'));
	}

	return $answer['verdict'];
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
	'graph save'  => [['action' => 'save', 'save_component_graph' => 1, 'host_id' => 10], 'local_graph_id', 'save'],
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

test('a new data source needs a permitted device or none, and a new graph a device that lets the user manage it', function () : void {
	foreach ([
		['graphs.php', ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => 0]],
		['graphs.php', ['action' => 'save', 'save_component_graph_new' => 1, 'graph_template_id' => 1]],
		['data_sources.php', ['action' => 'save', 'save_component_data_source_new' => 1, 'local_data_id' => 0, 'data_template_id' => 1]],
	] as [$page, $request]) {
		foreach ($page === 'graphs.php' ? [10, 11] : [0, -1, 10, 11] as $host_id) {
			expect(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => $host_id] + $request)['reached'])->toBe([['save']], "$page device $host_id");
		}

		foreach ($page === 'graphs.php' ? [20, 0, -1] : [20] as $host_id) {
			expect(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => $host_id] + $request))->toBe(management_refused($page))
				->and(management_access($page, MANAGEMENT_ADMIN, ['host_id' => $host_id] + $request)['reached'])->toBe([['save']]);
		}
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

	/* without a device number a graph keeps its own device, and a new one takes the previous device of the form */
	foreach ([[1, 10, true], [1, 20, true], [0, 10, true], [0, 20, false]] as [$id, $previous, $saved]) {
		expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => $id, 'host_id' => 'own', 'host_id_prev' => $previous])['reached'])->toBe($saved ? [['save']] : []);
	}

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
			->and(management_access($page, MANAGEMENT_RESTRICTED, ['host_id' => 11] + $request)['reached'])->toHaveCount(1);
	}

	/* a data source without a device is open to the user, and a graph without one is not unless it has its own permission */
	$none = fn (string $page, string $action, string $items, int $user = MANAGEMENT_RESTRICTED) : array => management_access($page, $user, ['action' => 'actions', 'selected_items' => $items, 'drp_action' => $action, 'host_id' => 0]);

	expect($none('data_sources.php', '4', '[1]')['reached'])->toEqual([['api_data_source_change_host', [1], 0]])
		->and($none('graphs.php', '5', '[1]'))->toBe(management_refused('graphs.php'))
		->and($none('graphs.php', '5', '[1,7]')['reached'])->toBe([['api_graph_change_device', 7, 0]])
		->and($none('graphs.php', '5', '[1,7]', MANAGEMENT_ADMIN)['reached'])->toHaveCount(2);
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

	$request = ['host_id' => 11, 'host_id_prev' => 10] + $save;

	expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, $request, $options))->toBe(management_refused('graphs.php'))
		->and(management_access('graphs.php', MANAGEMENT_RESTRICTED, $request, ['write' => true])['reached'])->toEqual([['api_graph_change_device', 1, 11]]);

	/* the user could not open the graph again without a device */
	expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['host_id' => 0, 'host_id_prev' => 10] + $save, ['write' => true]))->toBe(management_refused('graphs.php'))
		->and(management_access('graphs.php', MANAGEMENT_ADMIN, ['host_id' => 0, 'host_id_prev' => 10] + $save, ['write' => true])['reached'])->toEqual([['api_graph_change_device', 1, 0]]);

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

/* template 5 is on graph 3 of device 11; the permissions of a user are added with sql */
const MANAGEMENT_TEMPLATE = 'INSERT INTO user_auth_perms VALUES (3, 5, 4)';

/* the device/template pairs that user 3 may create a graph with, without and with permission for template 5 */
dataset('new graph permissions', [
	'permissive'     => [1, ['10/0', '10/5', '12/0', '12/5'], ['10/0', '10/5', '12/0', '12/5', '0/5']],
	'restrictive'    => [2, [], ['10/5', '12/5']],
	'device'         => [3, ['10/0', '10/5', '12/0', '12/5'], ['10/0', '10/5', '12/0', '12/5']],
	'graph template' => [4, [], ['12/5', '0/5']],
]);

test('a user can open every graph that a save let them create', function (int $method, array $device_only, array $with_template) : void {
	$create = static function (int $user, int $host_id, int $template_id, array $sql) use ($method) : bool {
		$options = ['method' => $method, 'write' => true, 'sql' => $sql];
		$request = ['action' => 'save', 'local_graph_id' => 0, 'host_id' => $host_id, 'host_id_prev' => 0, 'graph_template_id' => $template_id, 'graph_template_id_prev' => 0, 'graph_template_graph_id' => 0]
			+ ($template_id > 0 ? ['save_component_graph_new' => 1] : ['save_component_graph' => 1]);
		$saved   = management_access('graphs.php', $user, $request, $options);

		if ($saved === management_refused('graphs.php')) {
			return false;
		}

		expect($saved['reached'][0])->toBe(['graph', $host_id, $template_id])
			->and($saved['location'])->toStartWith('Location: graphs.php?action=graph_edit&id=50');

		/* follow the redirect with the graph in the database */
		$options['sql'][] = "INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (50, $host_id, $template_id)";
		$options['sql'][] = 'INSERT INTO graph_templates_graph (local_graph_id) VALUES (50)';

		$opened = management_access('graphs.php', $user, ['action' => 'graph_edit', 'id' => 50], $options);

		expect($opened['reached'])->toBe([['graph_edit']], "user $user device $host_id template $template_id")
			->and($opened['messages'])->toBe([]);

		return true;
	};

	foreach ([0, 10, 12, 20] as $host_id) {
		foreach ([0, 5] as $template_id) {
			$key = "$host_id/$template_id";

			expect($create(MANAGEMENT_RESTRICTED, $host_id, $template_id, []))->toBe(in_array($key, $device_only, true), "device permission: $key")
				->and($create(MANAGEMENT_RESTRICTED, $host_id, $template_id, [MANAGEMENT_TEMPLATE]))->toBe(in_array($key, $with_template, true), "device and template permission: $key")
				->and($create(MANAGEMENT_ADMIN, $host_id, $template_id, []))->toBeTrue()
				->and($create(MANAGEMENT_GROUP, $host_id, $template_id, []))->toBeTrue();
		}
	}
})->with('new graph permissions');

test('every permission method opens the data sources of a permitted device that has no graphs', function (int $method) : void {
	$options = ['method' => $method, 'sql' => [MANAGEMENT_TEMPLATE]];

	expect(management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'ds_edit', 'id' => 9], $options)['reached'])->toBe([['ds_edit']])
		->and(management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'ds_edit', 'id' => 2], $options))->toBe(management_refused('data_sources.php'))
		->and(management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_data_source_new' => 1, 'local_data_id' => 0, 'data_template_id' => 1, 'host_id' => 12], $options)['reached'])->toBe([['save']])
		->and(management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'ds_edit', 'id' => 9], ['sql' => ["UPDATE host SET deleted = 'on' WHERE id = 12"]] + $options))->toBe(management_refused('data_sources.php'));
})->with([1, 2, 3, 4]);

test('graph template permissions decide about the data sources of a device with graphs', function () : void {
	/* device 10 has graph 1, which has no template; Graph Template Based permissions have no device permissions to set */
	$open = fn (int $method, array $sql) : array => management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'ds_edit', 'id' => 1], ['method' => $method, 'sql' => [MANAGEMENT_TEMPLATE, ...$sql]]);

	expect($open(4, []))->toBe(management_refused('data_sources.php'))
		->and($open(4, ['UPDATE graph_local SET graph_template_id = 5 WHERE id = 1'])['reached'])->toBe([['ds_edit']])
		->and($open(2, [])['reached'])->toBe([['ds_edit']]);
});

test('a failed permission query refuses the request and is not remembered', function () : void {
	$run = fn (string $page, int $user, array $request, string $fail) : array => management_access($page, $user, $request, ['fail' => $fail]);

	$sources = ['action' => 'actions', 'drp_action' => '2', 'selected_items' => '[1,2]'];
	$graphs  = ['action' => 'actions', 'drp_action' => '6', 'selected_items' => '[1,2]'];

	foreach (['FROM data_local', 'FROM host', 'user_auth_perms', 'FROM user_auth WHERE id'] as $fail) {
		expect($run('data_sources.php', MANAGEMENT_RESTRICTED, $sources, $fail)['reached'])->toBe([], $fail)
			->and($run('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'ds_edit', 'id' => 2], $fail)['reached'])->toBe([], $fail);
	}

	foreach (['graph_local', 'user_auth_perms', 'FROM user_auth WHERE id'] as $fail) {
		expect($run('graphs.php', MANAGEMENT_RESTRICTED, $graphs, $fail)['reached'])->toBe([], $fail);
	}

	/* user 6 is allowed everything but device 20 and graph 2, which the count of the exceptions shows */
	foreach (['', 'user_auth_perms', "COUNT(*)\n\t\tFROM user_auth_perms"] as $fail) {
		$options = $fail === '' ? [] : ['fail' => $fail];
		$source  = management_access('data_sources.php', MANAGEMENT_EXCEPTIONS, ['action' => 'ds_edit', 'id' => 2], ['method' => 3, 'sql' => ['INSERT INTO user_auth_perms VALUES (6, 2, 1), (6, 8, 1)']] + $options);
		$graph   = management_access('graphs.php', MANAGEMENT_EXCEPTIONS, ['action' => 'graph_edit', 'id' => 2], ['method' => 3] + $options);

		expect($source['reached'])->toBe([], $fail)
			->and($graph['reached'])->toBe([], $fail);

		if ($fail !== '') {
			expect($graph['cached'])->toBe([]);
		}
	}

	/* the queries that find the linked objects */
	expect($run('graphs.php', MANAGEMENT_RESTRICTED, ['drp_action' => '1', 'delete_type' => 2] + $graphs, 'SELECT DISTINCT gti.local_graph_id')['reached'])->toBe([])
		->and($run('data_sources.php', MANAGEMENT_RESTRICTED, ['drp_action' => '1', 'delete_type' => 3] + $sources, 'SELECT DISTINCT dtr.local_data_id')['reached'])->toBe([])
		->and($run('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_item' => 1, 'local_graph_id' => 1, 'graph_template_item_id' => 0, 'task_item_id' => 22], 'FROM data_template_rrd')['reached'])->toBe([]);
});

test('removing a data source item needs permission for the graphs that use it', function () : void {
	$remove = fn (int $user, int $id, array $sql = []) : array => management_access('data_sources.php', $user, ['action' => 'rrd_remove', 'id' => $id, 'local_data_id' => 1], ['sql' => $sql]);
	$linked = ['INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES (950, 2, 21)', 'INSERT INTO data_template_rrd (id, local_data_id) VALUES (25, 1)'];

	expect($remove(MANAGEMENT_RESTRICTED, 21, $linked))->toBe(management_refused('data_sources.php'))
		->and($remove(MANAGEMENT_ADMIN, 21, $linked)['reached'])->toBe([['DELETE', [21]], ['UPDATE', [21]]])
		->and($remove(MANAGEMENT_GROUP, 21, $linked)['reached'])->toHaveCount(2)
		->and($remove(MANAGEMENT_RESTRICTED, 21)['reached'])->toHaveCount(2)
		/* no graph uses the other item of the data source */
		->and($remove(MANAGEMENT_RESTRICTED, 25, $linked)['reached'])->toBe([['DELETE', [25]], ['UPDATE', [25]]]);
});

test('a plugin action sees only the objects the user may manage', function (string $page, string $hook, string $bottom) : void {
	$request = ['action' => 'actions', 'drp_action' => 'plugin_example'];
	$bulk    = fn (int $user, string $items) : array => management_access($page, $user, ['selected_items' => $items] + $request);

	expect($bulk(MANAGEMENT_RESTRICTED, '[1,2,3]')['reached'])->toBe([[$hook, serialize(['1', '3'])], [$bottom, serialize(['1', '3'])]])
		->and($bulk(MANAGEMENT_ADMIN, '[1,2,3]')['reached'][0])->toBe([$hook, serialize(['1', '2', '3'])])
		->and($bulk(MANAGEMENT_RESTRICTED, '[2]'))->toBe(management_refused($page));
})->with([
	['graphs.php', 'graphs_action_execute', 'graphs_action_bottom'],
	['data_sources.php', 'data_source_action_execute', 'data_source_action_bottom'],
]);

test('a confirmation leaves out what a linked object would stop', function () : void {
	$confirm = fn (string $page, int $user, string $action, array $sql) : array => management_access($page, $user, ['action' => 'actions', 'drp_action' => $action, 'chk_1' => 'on', 'chk_3' => 'on'], ['sql' => $sql]);

	$move = $confirm('graphs.php', MANAGEMENT_RESTRICTED, '5', [management_link(1, 22)]);

	expect($move['reached'])->toBe([['confirm', ['3'], '<li>Graph 3</li>']])
		->and($move['messages'])->toBe(['permission_denied'])
		->and($confirm('graphs.php', MANAGEMENT_ADMIN, '5', [management_link(1, 22)])['reached'][0][1])->toBe(['1', '3']);

	/* only a graph template with an output type changes the data source */
	$template = fn (int $user, string $offered) : array => management_access('graphs.php', $user, ['action' => 'actions', 'drp_action' => '2', 'chk_1' => 'on', 'chk_3' => 'on'], ['sql' => [management_link(1, 22)], 'output_type' => $offered])['reached'][0][1];

	expect($template(MANAGEMENT_RESTRICTED, '5_77'))->toBe(['3'])
		->and($template(MANAGEMENT_RESTRICTED, '5'))->toBe(['1', '3'])
		->and($template(MANAGEMENT_ADMIN, '5_77'))->toBe(['1', '3']);

	/* Delete can leave the linked objects, so it stays possible and offers only that */
	foreach ([
		['graphs.php', management_link(1, 28), [1], [2, 1]],
		['data_sources.php', 'INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES (950, 2, 21)', [1], [1, 2, 3]],
	] as [$page, $sql, $limited, $all]) {
		$result = $confirm($page, MANAGEMENT_RESTRICTED, '1', [$sql]);

		expect($result['reached'][0][1])->toBe(['1', '3'])
			->and($result['reached'][1])->toBe(['delete types', $limited])
			->and($confirm($page, MANAGEMENT_RESTRICTED, '1', [])['reached'][1])->toBe(['delete types', $all])
			->and($confirm($page, MANAGEMENT_ADMIN, '1', [$sql])['reached'][1])->toBe(['delete types', $all]);
	}
});

test('changing the graph template of a data query graph checks the data source it writes to', function () : void {
	$rows = [
		'UPDATE graph_local SET graph_template_id = 5, snmp_query_id = 1 WHERE id = 1',
		'UPDATE graph_templates_graph SET graph_template_id = 5 WHERE local_graph_id = 1',
		'INSERT INTO graph_templates_graph (local_graph_id, id, graph_template_id) VALUES (0, 90, 5), (0, 91, 6)',
		'INSERT INTO data_template_data (id, local_data_id, data_input_id) VALUES (201, 1, 900), (202, 2, 900)',
		"INSERT INTO data_input_fields VALUES (9001, 900, 'in', 'output_type', 1)",
		"INSERT INTO data_input_data VALUES (201, 9001, '11'), (202, 9001, '11')",
	];
	$held   = [...$rows, 'UPDATE graph_templates_item SET task_item_id = 22 WHERE id = 101'];
	$bulk   = fn (int $user, string $template, array $sql) : array => management_access('graphs.php', $user, ['action' => 'actions', 'drp_action' => '2', 'selected_items' => '[1]', 'graph_template_id' => $template, 'graph_template_id_prev' => '5'], ['write' => true, 'template' => true, 'sql' => $sql]);
	$save   = fn (int $user, string $template, array $sql) : array => management_access('graphs.php', $user, ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => 1, 'graph_template_graph_id' => 1, 'graph_template_id' => $template, 'graph_template_id_prev' => $template, 'host_id' => 10, 'host_id_prev' => 10], ['write' => true, 'template' => true, 'sql' => $sql]);
	$writes = fn (array $result) : array => array_values(array_filter($result['reached'], static fn (array $call) : bool => $call[0] === 'UPDATE' && count($call[1]) === 3));

	foreach (['bulk' => $bulk, 'form' => $save] as $name => $change) {
		expect($writes($change(MANAGEMENT_RESTRICTED, '5_77', $rows)))->toBe([['UPDATE', [77, 201, 9001]], ['UPDATE', [77, 5, 1]]], $name)
			->and($change(MANAGEMENT_RESTRICTED, '5_77', $held))->toBe(array_replace(management_refused('graphs.php'), ['location' => 'Location: graphs.php' . ($name === 'bulk' ? '?template_id=-1' : '')]), $name)
			->and($writes($change(MANAGEMENT_ADMIN, '5_77', $held)))->toHaveCount(2)
			->and($writes($change(MANAGEMENT_GROUP, '5_77', $held)))->toHaveCount(2)
			/* a template without an output type does not write to the data source */
			->and($change(MANAGEMENT_RESTRICTED, '5', $held)['messages'])->not->toContain('permission_denied');
	}

	/* the form of a data query graph sends the output type it has, and that is still allowed */
	expect($save(MANAGEMENT_RESTRICTED, '5_11', $held)['messages'])->toBe([1]);

	/* the user could not open the graph again with the other template */
	$template = ['method' => 2, 'write' => true, 'template' => true, 'sql' => [...$rows, MANAGEMENT_TEMPLATE]];
	$request  = ['action' => 'actions', 'drp_action' => '2', 'selected_items' => '[1]', 'graph_template_id_prev' => '5'];

	expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['graph_template_id' => '6'] + $request, $template))->toBe(array_replace(management_refused('graphs.php'), ['location' => 'Location: graphs.php?template_id=-1']))
		->and(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['graph_template_id' => '5_77'] + $request, $template)['messages'])->toBe([]);
});

test('deleting the graph items of a data source also deletes them on its remote data collector', function () : void {
	$delete = fn (array $sql) : array => management_access('data_sources.php', MANAGEMENT_ADMIN, ['action' => 'actions', 'drp_action' => '1', 'delete_type' => 2, 'selected_items' => '[1,3]'], ['sql' => $sql])['reached'];
	$remote = static fn (array $reached) : array => array_values(array_filter($reached, static fn (array $call) : bool => str_starts_with($call[0], 'DELETE on ')));

	expect($remote($delete([])))->toBe([])
		->and($remote($delete(['UPDATE host SET poller_id = 4 WHERE id = 10'])))->toBe([['DELETE on poller 4', [21, 23]]]);
});

test('a graph save checks and uses the same device', function () : void {
	$save = fn (int $user, int $id, int $host_id, int $previous, array $sql = []) : array => management_access('graphs.php', $user, ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => $id, 'graph_template_graph_id' => 1, 'graph_template_id' => 0, 'graph_template_id_prev' => 0, 'host_id' => $host_id, 'host_id_prev' => $previous], ['write' => true, 'sql' => $sql]);
	$held = fn (int $id) : array => [management_link($id, 22)];

	/* a negative device means none, which is the device that graph 7 has, so nothing moves */
	expect($save(MANAGEMENT_RESTRICTED, 7, -5, 0, $held(7)))->toBe(['reached' => [], 'messages' => [1], 'location' => 'Location: graphs.php?action=graph_edit&id=7'])
		->and($save(MANAGEMENT_ADMIN, 1, -5, 10)['reached'])->toEqual([['api_graph_change_device', 1, 0]]);

	/* the stored device decides whether the data sources move, whatever the form says it was */
	expect($save(MANAGEMENT_RESTRICTED, 1, 11, 11, $held(1)))->toBe(management_refused('graphs.php'))
		->and($save(MANAGEMENT_RESTRICTED, 1, 11, 11)['reached'])->toEqual([['api_graph_change_device', 1, 11]])
		->and($save(MANAGEMENT_RESTRICTED, 1, 10, 0, $held(1)))->toBe(['reached' => [], 'messages' => [1], 'location' => 'Location: graphs.php?action=graph_edit&id=1']);

	/* the bulk actions also treat a negative device as none */
	foreach (['graphs.php' => ['5', ['api_graph_change_device', 1, 0]], 'data_sources.php' => ['4', ['api_data_source_change_host', [1], 0]]] as $page => [$action, $change]) {
		expect(management_access($page, MANAGEMENT_ADMIN, ['action' => 'actions', 'selected_items' => '[1]', 'drp_action' => $action, 'host_id' => -5])['reached'])->toEqual([$change]);
	}
});

test('a graph from a template needs permission for the new graph and not for a posted one', function (int $method) : void {
	/* graph 2 is on device 20, and the user has permission for the graph only */
	$request = ['action' => 'save', 'save_component_graph_new' => 1, 'graph_template_id' => 5, 'graph_template_id_prev' => 0, 'host_id' => 20, 'host_id_prev' => 20];
	$options = ['method' => $method, 'write' => true, 'sql' => ['INSERT INTO user_auth_perms VALUES (3, 2, 1)']];

	foreach ([0, 2] as $posted) {
		foreach ([[], ['save_component_graph' => 1, 'save_component_input' => 1, 'graph_template_graph_id' => 1]] as $more) {
			expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['local_graph_id' => $posted] + $more + $request, $options))->toBe(management_refused('graphs.php'))
				->and(management_access('graphs.php', MANAGEMENT_ADMIN, ['local_graph_id' => $posted] + $more + $request, $options)['reached'][0])->toBe(['graph', 20, 5]);
		}
	}
})->with([1, 2, 3, 4]);

test('creating a graph does not open the data sources of its device', function (int $method) : void {
	/* data sources 1, 2, 3 and 9 are on devices 10, 20, 11 and 12, and device 12 has no graphs */
	$created = [];

	foreach (['denied' => 'UPDATE user_auth SET policy_hosts = 2 WHERE id = 3', 'allowed' => 'UPDATE user_auth SET policy_hosts = 1 WHERE id = 3'] as $name => $policy) {
		$sql = [MANAGEMENT_TEMPLATE, $policy, ...($name === 'allowed' ? ['DELETE FROM user_auth_perms WHERE type = 3'] : [])];

		foreach ([10 => 1, 20 => 2, 11 => 3, 12 => 9] as $host_id => $data_id) {
			$options = ['method' => $method, 'write' => true, 'sql' => $sql];
			$open    = static fn (array $graphs) : bool => management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'ds_edit', 'id' => $data_id], ['sql' => [...$sql, ...$graphs]] + $options)['reached'] === [['ds_edit']];
			$graph   = management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_graph_new' => 1, 'local_graph_id' => 0, 'graph_template_id' => 5, 'graph_template_id_prev' => 0, 'host_id' => $host_id, 'host_id_prev' => 0], $options);

			if ($graph === management_refused('graphs.php')) {
				continue;
			}

			$created[] = "$name $host_id";
			$before    = $open([]);

			expect($open(["INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (50, $host_id, 5)"]))->toBe($before, "$name device $host_id");
		}
	}

	/* the first graph of a permitted device stays possible */
	expect($created)->toContain('denied 12', 'allowed 12');
})->with([1, 2, 3, 4]);

test('the New Graphs page needs the same permissions as a graph save', function (int $method, array $device_only, array $with_template) : void {
	$first  = fn (int $user, int $host_id, array $graphs, array $options) : array => management_access('graphs_new.php', $user, ['action' => 'save', 'save_component_graph' => 1, 'host_id' => $host_id] + $graphs, $options);
	$second = fn (int $user, int $host_id, array $selected, array $options) : array => management_access('graphs_new.php', $user, ['action' => 'save', 'save_component_new_graphs' => 1, 'host_id' => $host_id, 'selected_graphs_array' => serialize($selected)], $options);
	$index  = str_repeat('a', 32);

	/* graph template 5 itself, and data query 1 with the output type 77 of that template */
	$kinds = [
		'template'   => [['cg_5' => 'on'], ['cg' => [5 => [5 => true]]], ['cg', 5]],
		'data query' => [["sg_1_$index" => 'on', 'sgg_1' => 77], ['sg' => [1 => [77 => [$index => true]]]], ['sg', 1]],
	];

	foreach ($kinds as $kind => [$graphs, $selected, $created]) {
		foreach ([0, 10, 12, 20] as $host_id) {
			foreach ([[MANAGEMENT_RESTRICTED, [], in_array("$host_id/5", $device_only, true)], [MANAGEMENT_RESTRICTED, [MANAGEMENT_TEMPLATE], in_array("$host_id/5", $with_template, true)], [MANAGEMENT_ADMIN, [], true], [MANAGEMENT_GROUP, [], true]] as [$user, $sql, $allowed]) {
				$options = ['method' => $method, 'sql' => $sql];
				$name    = "$kind, user $user, device $host_id, " . count($sql);

				if ($allowed) {
					expect($first($user, $host_id, $graphs, $options)['reached'])->toEqual([['form', $host_id, $selected]], $name)
						->and($second($user, $host_id, $selected, $options))->toBe(['reached' => [['graph', $host_id, ...$created]], 'messages' => [], 'location' => 'Location: graphs_new.php?host_id=' . $host_id], $name);
				} else {
					expect($first($user, $host_id, $graphs, $options))->toBe(management_refused('graphs_new.php'), $name)
						->and($second($user, $host_id, $selected, $options))->toBe(management_refused('graphs_new.php'), $name);
				}
			}
		}
	}

	/* a negative device means none in both steps */
	expect($first(MANAGEMENT_ADMIN, -5, ['cg_5' => 'on'], [])['reached'][0][1])->toBe(0)
		->and($second(MANAGEMENT_ADMIN, -5, ['cg' => [5 => [5 => true]]], [])['reached'])->toBe([['graph', 0, 'cg', 5]]);
})->with('new graph permissions');

test('the New Graphs page creates nothing when one of the graphs is refused', function () : void {
	$save = fn (array $selected, array $options = []) : array => management_access('graphs_new.php', MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_new_graphs' => 1, 'host_id' => 10, 'selected_graphs_array' => serialize($selected)], ['method' => 2, 'sql' => [MANAGEMENT_TEMPLATE]] + $options);

	expect($save(['cg' => [5 => [5 => true]]])['reached'])->toHaveCount(1)
		->and($save(['cg' => [5 => [5 => true], 6 => [6 => true]]]))->toBe(management_refused('graphs_new.php'))
		->and($save(['cg' => [5 => [5 => true]], 'sg' => [1 => [78 => ['a' => true]]]]))->toBe(management_refused('graphs_new.php'))
		->and($save(['sg' => [1 => [77 => ['a' => true]]]], ['fail' => 'FROM snmp_query_graph'])['reached'])->toBe([]);
});

test('duplicating a graph needs permission for the copy', function () : void {
	/* user 3 may manage graph 1 by its device, and graphs 2 and 7 only by the graph */
	$options = ['sql' => ['INSERT INTO user_auth_perms VALUES (3, 2, 1)']];
	$bulk    = fn (int $user, string $items) : array => management_access('graphs.php', $user, ['action' => 'actions', 'drp_action' => '3', 'title_format' => 'copy', 'selected_items' => $items], $options);

	expect($bulk(MANAGEMENT_RESTRICTED, '[1,2,7]')['reached'])->toBe([['api_duplicate_graph', 1, 0, 'copy']])
		->and($bulk(MANAGEMENT_RESTRICTED, '[2]'))->toBe(management_refused('graphs.php'))
		->and($bulk(MANAGEMENT_ADMIN, '[1,2,7]')['reached'])->toHaveCount(3)
		->and($bulk(MANAGEMENT_GROUP, '[1,2,7]')['reached'])->toHaveCount(3);

	$confirm = management_access('graphs.php', MANAGEMENT_RESTRICTED, ['action' => 'actions', 'drp_action' => '3', 'chk_1' => 'on', 'chk_2' => 'on'], $options);

	expect($confirm['reached'][0][1])->toBe(['1'])
		->and($confirm['messages'])->toBe(['permission_denied']);
});

test('a graph whose device has no row can change its graph template', function () : void {
	/* graph 6 is on device 99 */
	$options = ['write' => true, 'sql' => ['INSERT INTO user_auth_perms VALUES (3, 6, 1)']];
	$bulk    = ['action' => 'actions', 'drp_action' => '2', 'selected_items' => '[6]', 'graph_template_id' => '5', 'graph_template_id_prev' => '0'];
	$save    = ['action' => 'save', 'save_component_graph' => 1, 'local_graph_id' => 6, 'graph_template_graph_id' => 1, 'graph_template_id' => 5, 'graph_template_id_prev' => 0, 'host_id_prev' => 99];

	expect(management_access('graphs.php', MANAGEMENT_RESTRICTED, $bulk, $options)['messages'])->toBe([])
		->and(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['host_id' => 99] + $save, $options)['messages'])->toBe([1])
		->and(management_access('graphs.php', MANAGEMENT_RESTRICTED, ['host_id' => 98] + $save, $options))->toBe(management_refused('graphs.php'));
});

test('a data source save stores no device for a negative one', function () : void {
	$save = fn (int $host_id) : array => management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_data_source_new' => 1, 'local_data_id' => 0, 'data_template_id' => 1, 'host_id' => $host_id], ['saved_host' => true])['reached'];

	expect($save(-5))->toBe([['save', 0]])
		->and($save(10))->toBe([['save', 10]]);
});

test('a graph policy of Allow does not open the data sources of a refused device', function (int $method) : void {
	/* the graph exception keeps the permissions from being simple, and device 12 has no graphs */
	$open = fn (array $sql) : array => management_access('data_sources.php', MANAGEMENT_RESTRICTED, ['action' => 'ds_edit', 'id' => 9], ['method' => $method, 'sql' => ['UPDATE user_auth SET policy_graphs = 1 WHERE id = 3', ...$sql]]);

	expect($open(['DELETE FROM user_auth_perms WHERE item_id = 12']))->toBe(management_refused('data_sources.php'))
		->and($open([])['reached'])->toBe([['ds_edit']]);
})->with([2, 4]);

/*
 * Aggregate graphs 7 and 17 both have graphs 1 and 2 as members. User 3 may manage aggregate
 * graph 7 and member graph 1, and not aggregate graph 17 and member graph 2.
 */
const MANAGEMENT_AGGREGATES = [
	'INSERT INTO graph_local (id, host_id) VALUES (17, 0)',
	"INSERT INTO graph_templates_graph (local_graph_id, title_cache, width, height) VALUES (17, 'Graph 17', 1, 1)",
	'INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (71, 17)',
	'UPDATE aggregate_graphs SET graph_template_id = 5',
	'INSERT INTO user_auth_perms VALUES (3, 1, 1)',
	'INSERT INTO aggregate_graphs_items VALUES (70, 1), (70, 2), (71, 1), (71, 2)',
	'INSERT INTO graph_templates_item (id, local_graph_id, graph_template_id, sequence, task_item_id) VALUES (107, 7, 0, 1, 21), (108, 7, 0, 2, 22), (117, 17, 0, 1, 22), (500, 0, 5, 1, 0)',
];

function management_aggregate(int $user, array $request, array $options = []) : array {
	return management_access('aggregate_graphs.php', $user, $request, ['sql' => [...MANAGEMENT_AGGREGATES, ...$options['sql'] ?? []]] + $options);
}

dataset('aggregate graph requests', [
	'edit page'     => [['action' => 'edit'], ['id' => 7], ['id' => 17], 'graph_edit'],
	'graph save'    => [['action' => 'save', 'save_component_graph' => 1, 'graph_template_id' => 5, 'title_format' => 'x', 'template_propogation' => 'on'], ['local_graph_id' => 7], ['local_graph_id' => 17], 'aggregate_graph_templates_graph_save'],
	'override form' => [['action' => 'item_edit', 'id' => 500], ['aggregate_graph_id' => 70], ['aggregate_graph_id' => 71], 'item_edit'],
	'override save' => [['action' => 'save', 'save_component_item' => 1, 'aggregate_template_id' => 0, 'local_graph_id' => 7, 'graph_template_item_id' => 500], ['aggregate_graph_id' => 70], ['aggregate_graph_id' => 71], 'INSERT'],
	'item save'     => [['action' => 'save', 'save_component_item' => 1, 'aggregate_template_id' => 0, 'aggregate_graph_id' => 0, 'graph_type_id' => 4, 'sequence' => 1, 'alpha' => 'FF', 'task_item_id' => 21], ['local_graph_id' => 7, 'graph_template_item_id' => 107], ['local_graph_id' => 17, 'graph_template_item_id' => 117], 'save'],
	'item remove'   => [['action' => 'item_remove'], ['local_graph_id' => 7, 'id' => 107], ['local_graph_id' => 17, 'id' => 117], 'DELETE'],
	'item up'       => [['action' => 'item_moveup'], ['local_graph_id' => 7, 'id' => 107], ['local_graph_id' => 17, 'id' => 117], 'move_graph_group'],
	'item down'     => [['action' => 'item_movedown'], ['local_graph_id' => 7, 'id' => 107], ['local_graph_id' => 17, 'id' => 117], 'move_graph_group'],
	'delete'        => [['action' => 'actions', 'drp_action' => '1'], ['selected_items' => '[7]'], ['selected_items' => '[17]'], 'api_aggregate_remove_multi'],
	'migrate'       => [['action' => 'actions', 'drp_action' => '2'], ['selected_items' => '[7]'], ['selected_items' => '[17]'], 'api_aggregate_convert_template'],
	'report'        => [['action' => 'actions', 'drp_action' => '4', 'report_id' => 1, 'timespan' => 1, 'align' => 1], ['selected_items' => '[7]'], ['selected_items' => '[17]'], 'reports_add_graphs'],
	'convert'       => [['action' => 'actions', 'drp_action' => '5'], ['selected_items' => '[7]'], ['selected_items' => '[17]'], 'api_aggregate_convert_to_graph'],
	'tree'          => [['action' => 'actions', 'drp_action' => 'tr_1', 'tree_id' => 1, 'tree_item_id' => 0], ['selected_items' => '[7]'], ['selected_items' => '[17]'], 'api_tree_item_save'],
	'associate'     => [['action' => 'actions', 'drp_action' => '10', 'selected_items' => '[1]'], ['local_graph_id' => 7], ['local_graph_id' => 17], 'api_aggregate_associate'],
	'disassociate'  => [['action' => 'actions', 'drp_action' => '11', 'selected_items' => '[1]'], ['local_graph_id' => 7], ['local_graph_id' => 17], 'api_aggregate_disassociate'],
]);

/* aggregate graph 7 has a member the user may not manage, so the permission of the aggregate graph decides */
test('an aggregate graph request reaches the aggregate graphs the user may manage and no others', function (array $request, array $own, array $other, string $reached) : void {
	foreach ([1, 2, 3, 4] as $method) {
		foreach ([
			[MANAGEMENT_ADMIN, [$own, $other]],
			[MANAGEMENT_GROUP, [$own, $other]],
			[MANAGEMENT_RESTRICTED, [$own]],
		] as [$user, $allowed]) {
			foreach ($allowed as $target) {
				$result = management_aggregate($user, $target + $request, ['method' => $method]);

				expect($result['reached'][0][0] ?? null)->toBe($reached, "method $method user $user")
					->and($result['messages'])->not->toContain('permission_denied');
			}
		}

		expect(management_aggregate(MANAGEMENT_RESTRICTED, $other + $request, ['method' => $method]))->toBe(management_refused('aggregate_graphs.php'), "method $method");
	}
})->with('aggregate graph requests');

test('a bulk action on aggregate graphs skips the ones the user may not manage and says so', function (string $action, array $reached) : void {
	$request = ['action' => 'actions', 'drp_action' => $action, 'tree_id' => 1, 'tree_item_id' => 0, 'report_id' => 1, 'timespan' => 1, 'align' => 1];
	$result  = management_aggregate(MANAGEMENT_RESTRICTED, ['selected_items' => '[7,17]'] + $request);
	$admin   = management_aggregate(MANAGEMENT_ADMIN, ['selected_items' => '[7,17]'] + $request);

	expect($result['reached'])->toHaveCount(1)
		->and(array_slice($result['reached'][0], 0, count($reached)))->toEqual($reached)
		->and($result['messages'][0])->toBe('permission_denied')
		->and(json_encode($admin['reached']))->toContain('17')
		->and($admin['messages'])->not->toContain('permission_denied');
})->with([
	'delete'  => ['1', ['api_aggregate_remove_multi', [7]]],
	'migrate' => ['2', ['api_aggregate_convert_template', [7]]],
	'report'  => ['4', ['reports_add_graphs', 1, 7]],
	'convert' => ['5', ['api_aggregate_convert_to_graph', [7]]],
	'tree'    => ['tr_1', ['api_tree_item_save', 0, 1, 2, 0, '', 7]],
]);

test('an aggregate graph gains or loses only member graphs the user may manage', function (string $action, string $reached, string $hide_disabled) : void {
	/* graph 3 is on a disabled device */
	$request = ['action' => 'actions', 'drp_action' => $action, 'local_graph_id' => 7, 'selected_items' => '[1,2,3]'];
	$options = ['hide_disabled' => $hide_disabled];

	expect(management_aggregate(MANAGEMENT_RESTRICTED, $request, $options))->toBe(['reached' => [[$reached, 7, [1, 3]]], 'messages' => ['permission_denied'], 'location' => 'Location: aggregate_graphs.php?action=edit&tab=items&id=7'])
		->and(management_aggregate(MANAGEMENT_ADMIN, $request, $options)['reached'])->toBe([[$reached, 7, [1, 2, 3]]])
		->and(management_aggregate(MANAGEMENT_ADMIN, ['local_graph_id' => 0] + $request, $options))->toBe(management_refused('aggregate_graphs.php'));
})->with([
	'associate'    => ['10', 'api_aggregate_associate'],
	'disassociate' => ['11', 'api_aggregate_disassociate'],
])->with(['on', '']);

test('combining aggregate graphs needs permission for each one and for the new one', function () : void {
	$request = ['action' => 'actions', 'drp_action' => '3', 'aggregate_name' => 'New', 'selected_items' => '[7,17]'];

	/* user 3 has permission for graph 7 only, and with template 0 also for a new graph without a device */
	expect(management_aggregate(MANAGEMENT_RESTRICTED, $request))->toBe(management_refused('aggregate_graphs.php'))
		->and(management_aggregate(MANAGEMENT_RESTRICTED, ['selected_items' => '[7]'] + $request))->toBe(management_refused('aggregate_graphs.php'))
		->and(management_aggregate(MANAGEMENT_EXCEPTIONS, $request, ['sql' => ['INSERT INTO user_auth_perms VALUES (6, 17, 1), (6, 0, 4)']]))->toMatchArray(['reached' => [['api_aggregate_create', 'New', [7]]], 'messages' => ['permission_denied']])
		->and(management_aggregate(MANAGEMENT_ADMIN, $request)['reached'])->toBe([['api_aggregate_create', 'New', [7, 17]]]);
});

test('the confirmation lists only the aggregate graphs the action will change', function () : void {
	$request = ['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on', 'chk_17' => 'on'];
	$result  = management_aggregate(MANAGEMENT_RESTRICTED, $request);

	expect($result['reached'])->toBe([['confirm', ['7'], '<li>Graph 7</li>']])
		->and($result['messages'])->toBe(['permission_denied'])
		->and(management_aggregate(MANAGEMENT_ADMIN, $request)['reached'][0][1])->toBe(['7', '17']);
});

test('an item request changes only an item of the aggregate graph it names', function () : void {
	$save = ['action' => 'save', 'save_component_item' => 1, 'aggregate_template_id' => 0, 'aggregate_graph_id' => 0, 'local_graph_id' => 7, 'graph_type_id' => 4, 'sequence' => 1, 'alpha' => 'FF'];

	foreach ([MANAGEMENT_RESTRICTED, MANAGEMENT_ADMIN] as $user) {
		/* item 117 is on graph 17, and item 500 on the graph template */
		foreach ([117, 500] as $id) {
			foreach (['item_remove', 'item_moveup', 'item_movedown'] as $action) {
				$result = management_aggregate($user, ['action' => $action, 'local_graph_id' => 7, 'id' => $id]);

				expect($result['reached'])->toBe([])
					->and($result['messages'])->toBe(['graph_item_mismatch']);
			}

			expect(management_aggregate($user, ['graph_template_item_id' => $id, 'task_item_id' => 0] + $save))->toBe(management_refused('aggregate_graphs.php'));
		}

		expect(management_aggregate($user, ['local_graph_id' => 0, 'graph_template_item_id' => 500, 'task_item_id' => 0] + $save))->toBe(management_refused('aggregate_graphs.php'));
	}

	/* item 108 already holds data source item 22, which user 3 may not manage */
	foreach ([[0, 0, true], [107, 21, true], [107, 23, true], [108, 22, true], [107, 29, true], [107, 22, false], [0, 22, false], [108, 28, false]] as [$item, $source, $saved]) {
		$request = ['graph_template_item_id' => $item, 'task_item_id' => $source] + $save;

		expect(management_aggregate(MANAGEMENT_RESTRICTED, $request)['reached'])->toBe($saved ? [['save']] : [], "item $item data source item $source")
			->and(management_aggregate(MANAGEMENT_ADMIN, $request)['reached'])->toBe([['save']]);
	}
});

test('an aggregate request is refused when the permission or its aggregate graph cannot be read', function () : void {
	$edit = fn (int $user, array $request, string $fail) : array => management_aggregate($user, $request, ['fail' => $fail]);

	expect($edit(MANAGEMENT_RESTRICTED, ['action' => 'edit', 'id' => 7], 'FROM graph_templates_graph'))->toMatchArray(['reached' => [], 'messages' => ['permission_denied']])
		->and($edit(MANAGEMENT_ADMIN, ['action' => 'item_edit', 'aggregate_graph_id' => 71, 'id' => 500], 'SELECT local_graph_id FROM aggregate_graphs'))->toMatchArray(['reached' => [], 'messages' => ['permission_denied']]);
});

test('a save that names no form changes nothing and returns to the edit page', function () : void {
	/* the edit page then checks the permission for graph 17 */
	expect(management_aggregate(MANAGEMENT_RESTRICTED, ['action' => 'save', 'id' => 17]))
		->toBe(['reached' => [], 'messages' => [], 'location' => 'Location: aggregate_graphs.php?action=edit&id=17']);
});

test('the overrides of an aggregate template need no graph permission', function () : void {
	/* the form keeps the graph that was edited last, which the user may not manage */
	$request = ['aggregate_template_id' => 40, 'aggregate_graph_id' => 0, 'local_graph_id' => 17];

	expect(management_aggregate(MANAGEMENT_RESTRICTED, ['action' => 'item_edit', 'id' => 500] + $request)['reached'])->toBe([['item_edit']])
		->and(management_aggregate(MANAGEMENT_RESTRICTED, ['action' => 'item_edit', 'id' => 500, 'aggregate_template_id' => 40])['reached'])->toBe([['item_edit']])
		->and(management_aggregate(MANAGEMENT_RESTRICTED, ['action' => 'save', 'save_component_item' => 1, 'graph_template_item_id' => 500] + $request, ['sql' => ['ALTER TABLE aggregate_graph_templates ADD COLUMN graph_template_id INTEGER', "INSERT INTO aggregate_graph_templates VALUES (40, 'AT', 5)"]])['reached'][0][0])->toBe('INSERT');
});

test('the aggregate lists show the graphs the user may manage', function () : void {
	$list = fn (int $user, array $request, array $options = []) : array => management_aggregate($user, $request + ['rows' => 30, 'page' => 1, 'template_id' => -1], ['list' => true] + $options)['reached'];
	$all  = ['action' => 'edit', 'tab' => 'items'];

	expect($list(MANAGEMENT_RESTRICTED, []))->toBe([['rows', 1], ['row', 7]])
		->and($list(MANAGEMENT_ADMIN, []))->toBe([['rows', 2], ['row', 7], ['row', 17]])
		->and($list(MANAGEMENT_GROUP, []))->toBe([['rows', 2], ['row', 7], ['row', 17]]);

	/* the items tab, for the members and for every graph; graph 3 is on a disabled device */
	foreach (['on', ''] as $hide_disabled) {
		$items = fn (int $user, string $matching) : array => array_column(array_slice($list($user, ['action' => 'list_items', 'id' => 7, 'matching' => $matching], ['hide_disabled' => $hide_disabled, 'sql' => ['UPDATE aggregate_graphs SET graph_template_id = 0']]), 1), 1);

		expect($items(MANAGEMENT_RESTRICTED, 'on'))->toBe([1])
			->and($items(MANAGEMENT_ADMIN, 'on'))->toBe([1, 2])
			->and($items(MANAGEMENT_RESTRICTED, 'false'))->toBe([1, 3, 7])
			->and($items(MANAGEMENT_ADMIN, 'false'))->toBe([1, 2, 3, 4, 5, 6, 7, 17]);
	}
});

test('the edit page reports a missing aggregate graph when the request names none', function (array $request) : void {
	foreach ([MANAGEMENT_ADMIN, MANAGEMENT_RESTRICTED] as $user) {
		expect(management_aggregate($user, ['action' => 'edit'] + $request, ['draw_edit' => true]))
			->toBe(['reached' => [], 'messages' => ['missing_aggregate'], 'location' => 'Location: aggregate_graphs.php']);
	}
})->with(['no id' => [[]], 'id 0' => [['id' => 0]]]);

/* the browser sends the same referer again after a redirect, so a redirect to it would not end */
test('the edit page of a missing aggregate graph returns to the list and not to the referer', function (string $query) : void {
	parse_str($query, $request);

	expect(management_aggregate(MANAGEMENT_ADMIN, $request, ['draw_edit' => true, 'referer' => 'http://cacti.example/aggregate_graphs.php?' . $query]))
		->toBe(['reached' => [], 'messages' => ['missing_aggregate'], 'location' => 'Location: aggregate_graphs.php']);
})->with([
	'no id'             => ['action=edit'],
	'deleted meanwhile' => ['action=edit&tab=items&id=99'],
]);

test('the New Graphs page opens the first allowed device, or without one the first device it would open by its id', function (int $method, array $sql, string $title) : void {
	/* device 20 is the first by name, and is not permitted */
	$options = ['method' => $method, 'sql' => ["UPDATE host SET description = 'a first' WHERE id = 20", 'DELETE FROM user_auth_perms WHERE user_id = 3 AND type = 1', ...$sql]];
	$by_id   = static fn (int $host_id) : bool => management_access('graphs_new.php', MANAGEMENT_RESTRICTED, ['host_id' => $host_id], $options)['reached'] === [['graphs']];
	$opened  = array_values(array_filter([20, 10, 11, 12], $by_id));

	expect(management_access('graphs_new.php', MANAGEMENT_RESTRICTED, [], ['list' => true] + $options)['reached'][0][1])->toStartWith($title)
		->and($opened[0] ?? 0)->toBe(['New Graphs [ own -' => 10, 'New Graphs [ own without graphs -' => 12, 'New Graphs [ Search' => 0][$title]);
})->with([
	'permissive'                        => [1, [], 'New Graphs [ own -'],
	'restrictive, device only'          => [2, [], 'New Graphs [ own -'],
	'device based'                      => [3, [], 'New Graphs [ own -'],
	'template based, device only'       => [4, [], 'New Graphs [ own without graphs -'],
	'restrictive, nothing permitted'    => [2, ['DELETE FROM user_auth_perms WHERE user_id = 3'], 'New Graphs [ Search'],
	'template based, nothing permitted' => [4, ['DELETE FROM user_auth_perms WHERE user_id = 3'], 'New Graphs [ Search'],
]);

test('the New Graphs page shows and reloads only a device the user may use', function () : void {
	foreach (['on', ''] as $hide_disabled) {
		$page = fn (int $user, array $request, array $options = []) : array => management_access('graphs_new.php', $user, $request, ['hide_disabled' => $hide_disabled] + $options);

		/* devices 10, 11 (disabled) and 12 (without graphs) are permitted, and device 20 is not */
		foreach ([10, 11, 12] as $host_id) {
			expect($page(MANAGEMENT_RESTRICTED, ['host_id' => $host_id])['reached'])->toBe([['graphs']])
				->and($page(MANAGEMENT_RESTRICTED, ['action' => 'query_reload', 'id' => 1, 'host_id' => $host_id])['reached'])->toEqual([['run_data_query', $host_id, 1]]);
		}

		expect($page(MANAGEMENT_RESTRICTED, ['host_id' => 20]))->toBe(management_refused('graphs_new.php'))
			->and($page(MANAGEMENT_RESTRICTED, ['action' => 'query_reload', 'id' => 1, 'host_id' => 20]))->toBe(management_refused('graphs_new.php'));

		foreach ([MANAGEMENT_ADMIN, MANAGEMENT_GROUP] as $user) {
			expect($page($user, ['host_id' => 20])['reached'])->toBe([['graphs']])
				->and($page($user, ['action' => 'query_reload', 'id' => 1, 'host_id' => 20])['reached'])->toEqual([['run_data_query', 20, 1]]);
		}

		/* without a device the page opens the first one, and device 20 is now the first by name */
		$title = fn (int $user, array $sql = []) : string => $page($user, [], ['list' => true, 'sql' => ["UPDATE host SET description = 'a first' WHERE id = 20", ...$sql]])['reached'][0][1];

		expect($title(MANAGEMENT_ADMIN))->toContain('a first')
			->and($title(MANAGEMENT_RESTRICTED))->toContain('[ own -')
			->and($title(MANAGEMENT_RESTRICTED, ['DELETE FROM user_auth_perms WHERE user_id = 3']))->toBe('New Graphs [ Search for a Device First ]');
	}
});
