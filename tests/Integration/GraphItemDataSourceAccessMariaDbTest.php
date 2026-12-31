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
 * A Graph Item, and a Graph Item Input of a templated Graph, takes only a Data
 * Source the user may use: one of a Device they may view, or one without a
 * Device. An item keeps the Data Source it already holds. A user without
 * Device restrictions chooses any Data Source, as before. Against a real
 * database; the fixture describes the users, devices, graphs and data sources.
 */

function graph_item_access(int $user_id, string $page, string $function, array $request, array $options = []) : array {
	$status = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/Core/GraphItemDataSourceAccessMariaDb.php') . ' ' . $user_id . ' ' . $page . ' ' . $function . ' ' . escapeshellarg(json_encode($request)) . ' ' . escapeshellarg(json_encode((object) $options)) . ' 2>&1', $output, $status);

	$result = json_decode(implode("\n", $output), true);

	expect($status)->toBe(0, implode("\n", $output))
		->and($result)->toBeArray(implode("\n", $output));

	return $result;
}

/* saves item $item_id of graph 11, or a new item for 0, with a Data Source */
function graph_item_save(int $user_id, int $item_id, int $task_item_id, array $options = [], array $request = []) : array {
	return graph_item_access($user_id, 'graphs_items', 'form_save', $request + [
		'save_component_item' => '1', 'local_graph_id' => '11', 'graph_template_item_id' => (string) $item_id, 'task_item_id' => (string) $task_item_id,
		'graph_type_id' => '4', 'color_id' => '0', 'alpha' => 'FF', 'consolidation_function_id' => '1', 'cdef_id' => '0', 'vdef_id' => '0',
		'gprint_id' => '2', 'value' => '', 'text_format' => 'changed', 'sequence' => '',
	], $options);
}

/* saves the Graph Item Inputs of graph 13 */
function graph_input_save(int $user_id, array $inputs) : array {
	return graph_item_access($user_id, 'graphs', 'form_save', $inputs + [
		'save_component_input' => '1', 'local_graph_id' => '13', 'host_id' => '3', 'host_id_prev' => '3', 'graph_template_id' => '7', 'graph_template_id_prev' => '7',
	]);
}

/* the Data Source of every Graph Item of the fixture, with the changes of a request */
function graph_item_sources(array $changes = []) : array {
	$items = $changes + [201 => 131, 202 => 132, 203 => 199, 213 => 131, 214 => 132, 215 => 133, 216 => 132];

	ksort($items);

	return $items;
}

$skip = !getenv('PROCESS_DB_HOST') && !getenv('BOOST_DB_HOST');
$why  = 'Set PROCESS_DB_HOST to a disposable MariaDB server';

test('a Graph Item does not take the Data Source of a Device the user may not view', function (int $user_id, int $graph_auth_method) {
	$denied  = ['messages' => ['permission_denied'], 'headers' => ['Location: graphs.php'], 'items' => graph_item_sources()];
	$options = ['graph_auth_method' => $graph_auth_method];

	expect(graph_item_save($user_id, 0, 132, $options))->toBe($denied)
		->and(graph_item_save($user_id, 201, 132, $options))->toBe($denied)
		// the legend types add several items with the same Data Source
		->and(graph_item_save($user_id, 0, 132, $options, ['graph_type_id' => (string) GRAPH_ITEM_TYPE_LEGEND]))->toBe($denied)
		// a reference that names no Data Source: one that does not exist, and the item of a Data Template
		->and(graph_item_save($user_id, 0, 999, $options))->toBe($denied)
		->and(graph_item_save($user_id, 201, 150, $options))->toBe($denied);
})->with([
	'own device exceptions'        => [5, 1],
	'device exceptions of a group' => [7, 1],
	'one device excepted'          => [10, 1],
	'device based permissions'     => [5, 3],
])->skip($skip, $why);

test('a Graph Item keeps the Data Source it holds and takes one the user may use', function (int $user_id, int $graph_auth_method) {
	$saved   = static fn (array $changes) : array => ['messages' => [1], 'headers' => ['Location: graphs.php?header=false&action=graph_edit&id=11'], 'items' => graph_item_sources($changes)];
	$options = ['graph_auth_method' => $graph_auth_method];

	// item 202 holds the Data Source of a Device the user may not view
	expect(graph_item_save($user_id, 202, 132, $options))->toBe($saved([]))
		->and(graph_item_save($user_id, 0, 131, $options))->toBe($saved([302 => 131]))
		->and(graph_item_save($user_id, 202, 131, $options))->toBe($saved([202 => 131]))
		// a Data Source without a Device, and none at all
		->and(graph_item_save($user_id, 201, 133, $options))->toBe($saved([201 => 133]))
		->and(graph_item_save($user_id, 201, 0, $options))->toBe($saved([201 => 0]))
		// "Hide Disabled Devices" is a display choice
		->and(graph_item_save($user_id, 201, 136, $options))->toBe($saved([201 => 136]))
		// item 203 still refers to a Data Source that was removed
		->and(graph_item_save($user_id, 203, 199, $options))->toBe($saved([]))
		->and(graph_item_save($user_id, 203, 0, $options))->toBe($saved([203 => 0]));
})->with([
	'own device exceptions'        => [5, 1],
	'device exceptions of a group' => [7, 1],
	'one device excepted'          => [10, 1],
	'device based permissions'     => [5, 3],
])->skip($skip, $why);

test('a user without Device restrictions chooses any Data Source for a Graph Item', function () {
	$saved = static fn (array $changes) : array => ['messages' => [1], 'headers' => ['Location: graphs.php?header=false&action=graph_edit&id=11'], 'items' => graph_item_sources($changes)];

	expect(graph_item_save(1, 201, 132))->toBe($saved([201 => 132]))
		->and(graph_item_save(1, 0, 132))->toBe($saved([302 => 132]))
		// also the Data Source of a Device marked as removed, and a reference that names no Data Source
		->and(graph_item_save(1, 201, 134))->toBe($saved([201 => 134]))
		->and(graph_item_save(1, 201, 999))->toBe($saved([201 => 999]))
		// without authentication there are no permissions to apply
		->and(graph_item_save(5, 201, 132, ['auth_method' => 0]))->toBe($saved([201 => 132]));
})->skip($skip, $why);

test('a Graph Item Input takes only a Data Source the user may use', function (int $user_id) {
	$after = static fn (array $messages, array $changes) : array => ['messages' => $messages, 'headers' => ['Location: graphs.php?header=false'], 'items' => graph_item_sources($changes)];

	expect(graph_input_save($user_id, ['task_item_id_400' => '132', 'task_item_id_401' => '132']))->toBe($after(['permission_denied'], []))
		// nothing of a refused request is saved
		->and(graph_input_save($user_id, ['task_item_id_400' => '132', 'task_item_id_401' => '131']))->toBe($after(['permission_denied'], []))
		// a reference that names no Data Source
		->and(graph_input_save($user_id, ['task_item_id_400' => '999', 'task_item_id_401' => '132']))->toBe($after(['permission_denied'], []))
		// input 401 keeps the Data Source its item holds
		->and(graph_input_save($user_id, ['task_item_id_400' => '133', 'task_item_id_401' => '132']))->toBe($after([], [213 => 133]))
		->and(graph_input_save($user_id, ['task_item_id_400' => '136', 'task_item_id_401' => '131']))->toBe($after([], [213 => 136, 214 => 131]));
})->with([
	'own device exceptions'       => [5],
	'device exceptions of a group' => [7],
])->skip($skip, $why);

test('a user without a permitted Device does not take a Data Source without a Device, as the Data Source lookup offers none', function () {
	$graph  = ['local_graph_id' => '15'];
	$inputs = static fn (array $request) : array => graph_item_access(12, 'graphs', 'form_save', $request + [
		'save_component_input' => '1', 'local_graph_id' => '15', 'host_id' => '0', 'host_id_prev' => '0', 'graph_template_id' => '7', 'graph_template_id_prev' => '7',
	]);

	// user 12 may manage graph 15, which has no Device, and may view no Device
	expect(graph_item_save(12, 0, 133, [], $graph))->toBe(['messages' => ['permission_denied'], 'headers' => ['Location: graphs.php'], 'items' => graph_item_sources()])
		->and($inputs(['task_item_id_400' => '133', 'task_item_id_401' => '133']))
		->toBe(['messages' => ['permission_denied'], 'headers' => ['Location: graphs.php?header=false'], 'items' => graph_item_sources()])
		// item 215 and input 400 hold that Data Source, and none is always a choice
		->and(graph_item_save(12, 215, 133, [], $graph))
		->toBe(['messages' => [1], 'headers' => ['Location: graphs.php?header=false&action=graph_edit&id=15'], 'items' => graph_item_sources()])
		->and($inputs(['task_item_id_400' => '133', 'task_item_id_401' => '0']))
		->toBe(['messages' => [], 'headers' => ['Location: graphs.php?header=false'], 'items' => graph_item_sources([216 => 0])]);
})->skip($skip, $why);

test('the save of a Data Source without a Device follows the Devices the form lists, and not a cached count of them', function () {
	$graph = ['local_graph_id' => '15'];
	$form  = static fn (int $user_id, array $options) : array => graph_item_access($user_id, 'graphs_items', 'item_edit',
		['local_graph_id' => '15', 'host_id' => '-1', 'data_template_id' => '-1'], $options)['lists']['task_item_id'];

	// the cache says user 5 may view no Device, and user 5 may view two
	$stale = ['device_count_cache' => 0];

	expect($form(5, $stale))->toBe(['None', 'NO-DEVICE-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)'])
		->and(graph_item_save(5, 0, 133, $stale, $graph)['messages'])->toBe([1])
		->and(graph_item_save(5, 216, 133, $stale, $graph))
		->toBe(['messages' => [1], 'headers' => ['Location: graphs.php?header=false&action=graph_edit&id=15'], 'items' => graph_item_sources([216 => 133])]);

	// the cache says user 12 may view two Devices, and user 12 may view none
	$stale = ['device_count_cache' => 2];

	expect($form(12, $stale))->toBe(['None'])
		->and(graph_item_save(12, 0, 133, $stale, $graph))->toBe(['messages' => ['permission_denied'], 'headers' => ['Location: graphs.php'], 'items' => graph_item_sources()])
		->and(graph_item_save(12, 216, 133, $stale, $graph))->toBe(['messages' => ['permission_denied'], 'headers' => ['Location: graphs.php'], 'items' => graph_item_sources()]);
})->skip($skip, $why);

test('a user without Device restrictions chooses any Data Source for a Graph Item Input', function () {
	expect(graph_input_save(1, ['task_item_id_400' => '132', 'task_item_id_401' => '134']))
		->toBe(['messages' => [], 'headers' => ['Location: graphs.php?header=false'], 'items' => graph_item_sources([213 => 132, 214 => 134])]);
})->skip($skip, $why);
