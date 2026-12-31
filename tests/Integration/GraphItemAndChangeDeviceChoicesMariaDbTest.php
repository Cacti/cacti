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
 * The Data Source choices of a Graph Item and of a Graph Item Input, and the
 * Device choices of Change Device and of the edit forms on the Graphs and Data
 * Sources pages, offer a user with Device restrictions only what their saves
 * accept: the Devices they may view and the Data Sources of those Devices.
 * "Hide Disabled Devices" only changes what the Device filters and the Data
 * Source lookup show. A Data Source without a Device is offered to a user who
 * may view a Device, as the lookup does. A user without Device restrictions is
 * offered everything, as before. Against a real database; the fixture describes
 * the users, devices, graphs and data sources.
 */

function graph_item_choices(int $user_id, string $page, string $function, array $request, array $options = []) : array {
	$status = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/Core/GraphItemDataSourceAccessMariaDb.php') . ' ' . $user_id . ' ' . $page . ' ' . $function . ' ' . escapeshellarg(json_encode($request)) . ' ' . escapeshellarg(json_encode((object) $options)) . ' 2>&1', $output, $status);

	$result = json_decode(implode("\n", $output), true);

	expect($status)->toBe(0, implode("\n", $output))
		->and($result)->toBeArray(implode("\n", $output))
		->and($result['messages'])->toBe([], implode("\n", $output));

	return $result;
}

/* the Data Source choices of the Graph Item form of graph 11 */
function graph_item_form(int $user_id, array $request = [], array $options = []) : array {
	return graph_item_choices($user_id, 'graphs_items', 'item_edit', $request + ['local_graph_id' => '11', 'host_id' => '-1', 'data_template_id' => '-1'], $options);
}

$skip = !getenv('PROCESS_DB_HOST') && !getenv('BOOST_DB_HOST');
$why  = 'Set PROCESS_DB_HOST to a disposable MariaDB server';

test('the Graph Item form offers a user with Device restrictions the Data Sources they may use', function (int $user_id, array $options) {
	$own = ['None', 'NO-DEVICE-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)'];

	expect(graph_item_form($user_id, [], $options)['lists']['task_item_id'])->toBe($own)
		->and(graph_item_form($user_id, ['id' => '201'], $options)['lists']['task_item_id'])->toBe($own)
		// item 202 holds the Data Source of a Device the user may not view, which stays its choice
		->and(graph_item_form($user_id, ['id' => '202'], $options)['lists']['task_item_id'])->toBe(['None', 'NO-DEVICE-DS (ds)', 'OTHER-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)'])
		->and(graph_item_form($user_id, ['host_id' => '3'], $options)['lists']['task_item_id'])->toBe(['None', 'OWN-DS (ds)'])
		->and(graph_item_form($user_id, ['host_id' => '0'], $options)['lists']['task_item_id'])->toBe(['None', 'NO-DEVICE-DS (ds)']);
})->with([
	'own device exceptions'            => [5, []],
	'device exceptions of a group'     => [7, []],
	'the Classic theme'                => [5, ['theme' => 'classic', 'autocomplete' => 1]],
	'device based permissions'         => [5, ['graph_auth_method' => 3]],
])->skip($skip, $why);

test('the Graph Item form filtered by a Device the user may not view offers and names nothing of it', function () {
	$form = graph_item_form(5, ['host_id' => '2']);

	expect($form['lists']['task_item_id'])->toBe(['None'])
		->and($form['title'])->toBe('Data Sources [Restricted]')
		->and(graph_item_form(5, ['host_id' => '2', 'id' => '202'])['lists']['task_item_id'])->toBe(['None', 'OTHER-DS (ds)'])
		->and(graph_item_form(5, ['host_id' => '3'])['title'])->toBe('Data Sources [192.0.2.3]')
		->and(graph_item_form(5)['title'])->toBe('Data Sources [No Device]');
})->skip($skip, $why);

test('the Graph Item form names a disabled Device whose Data Sources it offers', function () {
	// user 5 hides disabled Devices, which is a display choice
	$form = graph_item_form(5, ['host_id' => '6']);

	expect($form['lists']['task_item_id'])->toBe(['None', 'OWN-DISABLED-DS (ds)'])
		->and($form['title'])->toBe('Data Sources [192.0.2.6]');
})->skip($skip, $why);

test('the Graph Item form opened without a Graph offers a user with Device restrictions the same Data Sources', function () {
	$none = ['local_graph_id' => '0'];
	$own  = ['None', 'NO-DEVICE-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)'];

	expect(graph_item_form(5, $none)['lists']['task_item_id'])->toBe($own)
		->and(graph_item_form(7, $none)['lists']['task_item_id'])->toBe($own)
		->and(graph_item_form(5, $none, ['theme' => 'classic', 'autocomplete' => 1])['lists']['task_item_id'])->toBe($own)
		// with the lookup the form draws no list
		->and(graph_item_form(5, $none, ['autocomplete' => 1])['lists'])->not->toHaveKey('task_item_id')
		// the item of a Graph Template, which this page does not edit
		->and(graph_item_form(5, $none + ['id' => '300'])['lists']['task_item_id'])->toBe($own)
		// a user without Device restrictions keeps the list of the field
		->and(graph_item_form(1, $none)['lists']['task_item_id'])->toBe(['None', 'No Device - NO-DEVICE-DS (ds)', 'OTHER-DEVICE - OTHER-DS (ds)',
			'OWN-DEVICE - OWN-DS (ds)', 'OWN-DISABLED-DEVICE - OWN-DISABLED-DS (ds)', 'REMOVED-DEVICE - REMOVED-DS (ds)']);
})->skip($skip, $why);

test('the Data Source lookup, the lists and the Device choices agree for a user without a permitted Device', function () {
	$classic = ['theme' => 'classic'];

	// user 12 may manage graph 15, which has no Device, and may view no Device
	expect(graph_item_choices(12, 'lib', 'graph_item_lookup', [])['lookup'])->toBe(['None'])
		->and(graph_item_form(12, ['local_graph_id' => '15'])['lists']['task_item_id'])->toBe(['None'])
		// the Data Source an item or input holds stays its choice
		->and(graph_item_form(12, ['local_graph_id' => '15', 'id' => '215'])['lists']['task_item_id'])->toBe(['None', 'NO-DEVICE-DS (ds)'])
		->and(graph_item_choices(12, 'lib', 'graph_item_inputs', ['id' => '15'], $classic)['lists'])
		->toBe(['task_item_id_400' => ['None', 'No Device - NO-DEVICE-DS (ds)'], 'task_item_id_401' => ['None', 'OTHER-DS (ds)']])
		->and(graph_item_choices(12, 'graphs', 'form_actions', ['drp_action' => '5', 'chk_15' => 'on'])['lists']['host_id'])->toBe([])
		// a user who may view a Device is offered the Data Sources without a Device by the lookup and by the list
		->and(graph_item_choices(7, 'lib', 'graph_item_lookup', [])['lookup'])->toBe(['None', 'NO-DEVICE-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)'])
		->and(graph_item_form(7)['lists']['task_item_id'])->toBe(['None', 'NO-DEVICE-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)']);
})->skip($skip, $why);

test('the Graph Item form offers a user without Device restrictions every Data Source', function (int $user_id, array $options) {
	$all = ['None', 'NO-DEVICE-DS (ds)', 'OTHER-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)', 'REMOVED-DS (ds)'];

	$form = graph_item_form($user_id, ['host_id' => '2'], $options);

	expect(graph_item_form($user_id, [], $options)['lists']['task_item_id'])->toBe($all)
		->and($form['lists']['task_item_id'])->toBe(['None', 'OTHER-DS (ds)'])
		->and($form['title'])->toBe('Data Sources [192.0.2.2]');
})->with([
	'the administrator'      => [1, []],
	'without authentication' => [5, ['auth_method' => 0]],
])->skip($skip, $why);

test('the Graph Item Inputs of a Graph without a Device offer the Data Sources the user may use', function () {
	$classic = ['theme' => 'classic'];
	$own     = ['None', 'No Device - NO-DEVICE-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)'];
	$all     = ['None', 'No Device - NO-DEVICE-DS (ds)', 'OTHER-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)', 'REMOVED-DS (ds)'];

	// input 401 of graph 15 holds the Data Source of a Device the user may not view, which stays its choice
	expect(graph_item_choices(5, 'lib', 'graph_item_inputs', ['id' => '15'], $classic)['lists'])
		->toBe(['task_item_id_400' => $own, 'task_item_id_401' => ['None', 'No Device - NO-DEVICE-DS (ds)', 'OTHER-DS (ds)', 'OWN-DISABLED-DS (ds)', 'OWN-DS (ds)']])
		// the inputs of a Graph of a Device offer the Data Sources of that Device, as before
		->and(graph_item_choices(5, 'lib', 'graph_item_inputs', ['id' => '13'], $classic)['lists'])
		->toBe(['task_item_id_400' => ['None', 'OWN-DS (ds)'], 'task_item_id_401' => ['None', 'OWN-DS (ds)']])
		->and(graph_item_choices(1, 'lib', 'graph_item_inputs', ['id' => '15'], $classic)['lists'])
		->toBe(['task_item_id_400' => $all, 'task_item_id_401' => $all]);
})->skip($skip, $why);

test('Change Device offers a user with Device restrictions the Devices they may use', function (string $page, array $request) {
	$own = ['OWN-DEVICE (192.0.2.3)', 'OWN-DISABLED-DEVICE (192.0.2.6)'];

	expect(graph_item_choices(5, $page, 'form_actions', $request)['lists']['host_id'])->toBe($own)
		->and(graph_item_choices(7, $page, 'form_actions', $request)['lists']['host_id'])->toBe($own)
		->and(graph_item_choices(5, $page, 'form_actions', $request, ['graph_auth_method' => 3])['lists']['host_id'])->toBe($own)
		->and(graph_item_choices(10, $page, 'form_actions', $request)['lists']['host_id'])->toBe($own)
		// a user without Device restrictions is offered every Device, as before
		->and(graph_item_choices(1, $page, 'form_actions', $request)['lists']['host_id'])
		->toBe(['OTHER-DEVICE (192.0.2.2)', 'OWN-DEVICE (192.0.2.3)', 'OWN-DISABLED-DEVICE (192.0.2.6)', 'REMOVED-DEVICE (192.0.2.4)'])
		->and(graph_item_choices(5, $page, 'form_actions', $request, ['auth_method' => 0])['lists']['host_id'])
		->toBe(['OTHER-DEVICE (192.0.2.2)', 'OWN-DEVICE (192.0.2.3)', 'OWN-DISABLED-DEVICE (192.0.2.6)', 'REMOVED-DEVICE (192.0.2.4)']);
})->with([
	'the Graphs page'       => ['graphs', ['drp_action' => '5', 'chk_11' => 'on']],
	'the Data Sources page' => ['data_sources', ['drp_action' => '3', 'chk_31' => 'on']],
])->skip($skip, $why);

test('the Device field of the edit forms offers a user with Device restrictions the Devices they may use', function () {
	// the field is a list on the Classic theme, and looks its choices up elsewhere
	$classic = ['theme' => 'classic'];
	$own     = ['None', 'OWN-DEVICE', 'OWN-DISABLED-DEVICE'];
	$all     = ['None', 'OTHER-DEVICE', 'OWN-DEVICE', 'OWN-DISABLED-DEVICE', 'REMOVED-DEVICE'];

	expect(graph_item_choices(5, 'graphs', 'graph_edit', [], $classic)['lists']['host_id'])->toBe($own)
		->and(graph_item_choices(7, 'graphs', 'graph_edit', [], $classic)['lists']['host_id'])->toBe($own)
		// the page opens the form of a Graph the user may manage; whatever Device it uses stays a choice, without its name, so that a save does not change it
		->and(graph_item_choices(5, 'graphs', 'graph_edit', ['id' => '12'], $classic)['lists']['host_id'])->toBe(['None', 'OWN-DEVICE', 'OWN-DISABLED-DEVICE', 'Restricted'])
		->and(graph_item_choices(5, 'data_sources', 'ds_edit', [], $classic)['lists']['host_id'])->toBe($own)
		->and(graph_item_choices(7, 'data_sources', 'ds_edit', ['id' => '31'], $classic)['lists']['host_id'])->toBe($own)
		->and(graph_item_choices(1, 'graphs', 'graph_edit', ['id' => '12'], $classic)['lists']['host_id'])->toBe($all)
		->and(graph_item_choices(1, 'data_sources', 'ds_edit', ['id' => '32'], $classic)['lists']['host_id'])->toBe($all)
		->and(graph_item_choices(5, 'graphs', 'graph_edit', [], $classic + ['auth_method' => 0])['lists']['host_id'])->toBe($all);
})->skip($skip, $why);
