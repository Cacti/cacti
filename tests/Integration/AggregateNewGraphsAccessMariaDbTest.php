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
 * The Aggregate Graphs page changes only the graphs the user may manage, and
 * the New Graphs page creates graphs and reloads data queries only on a device
 * the user may use, against a real database. "Hide Disabled Devices" only
 * changes what lists show, so a disabled device stays in use. A new Aggregate
 * Graph is created only for a user who could open it afterwards. The fixture
 * describes the users, devices and graphs.
 */

function aggregate_new_graphs_request(int $user_id, string $page, string $function, array $request) : array {
	$status = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/Core/AggregateNewGraphsAccessMariaDb.php') . ' ' . $user_id . ' ' . $page . ' ' . $function . ' ' . escapeshellarg(json_encode($request)) . ' 2>&1', $output, $status);

	$result = json_decode(implode("\n", $output), true);

	expect($status)->toBe(0, implode("\n", $output))
		->and($result)->toBeArray(implode("\n", $output));

	return $result;
}

function aggregate_bulk_action(int $user_id, string $action, array $selected, array $request = []) : array {
	return aggregate_new_graphs_request($user_id, 'aggregate_graphs', 'form_actions', ['drp_action' => $action, 'selected_items' => serialize($selected)] + $request);
}

function aggregate_new_graphs_denied(string $page) : array {
	return ['applied' => [], 'messages' => ['permission_denied'], 'headers' => ['Location: ' . $page . '.php']];
}

$skip = !getenv('PROCESS_DB_HOST') && !getenv('BOOST_DB_HOST');
$why  = 'Set PROCESS_DB_HOST to a disposable MariaDB server';

test('the bulk actions of the Aggregate Graphs page skip an Aggregate Graph the user may not manage', function (string $action, string $change) {
	foreach ([5, 7] as $user_id) {
		$refused = aggregate_bulk_action($user_id, $action, [22], ['tree_id' => 1, 'tree_item_id' => 0]);
		$mixed   = aggregate_bulk_action($user_id, $action, [21, 22], ['tree_id' => 1, 'tree_item_id' => 0]);

		expect($refused['applied'])->toBe([], "user $user_id")
			->and($refused['messages'])->toBe(['permission_denied'])
			->and($mixed['applied'])->toBe([in_array($change, ['report', 'tree'], true) ? [$change, 21] : [$change, [21]]], "user $user_id")
			->and($mixed['messages'][0])->toBe('permission_denied');
	}

	$admin = aggregate_bulk_action(1, $action, [21, 22], ['tree_id' => 1, 'tree_item_id' => 0]);

	expect(array_column($admin['applied'], 0))->each->toBe($change)
		->and(json_encode($admin['applied']))->toContain('21')->toContain('22')
		->and($admin['messages'])->not->toContain('permission_denied');
})->with([
	'Delete'                               => ['1', 'delete'],
	'Migrate Aggregate to use a Template'  => ['2', 'migrate'],
	'Place Graphs on Report'               => ['4', 'report'],
	'Convert to Normal Graph'              => ['5', 'convert'],
	'Place on a Tree'                      => ['tr_1', 'tree'],
])->skip($skip, $why);

test('graphs are associated only with an Aggregate Graph the user may manage, and only the graphs they may manage', function (string $action, string $change) {
	expect(aggregate_bulk_action(5, $action, [11], ['local_graph_id' => 22]))->toBe(aggregate_new_graphs_denied('aggregate_graphs'))
		->and(aggregate_bulk_action(7, $action, [11], ['local_graph_id' => 22]))->toBe(aggregate_new_graphs_denied('aggregate_graphs'))
		->and(aggregate_bulk_action(5, $action, [12], ['local_graph_id' => 21])['applied'])->toBe([]);

	// graph 16 is on a disabled device, which the user hides and may still use
	$own = aggregate_bulk_action(5, $action, [11, 12, 16], ['local_graph_id' => 21]);

	expect($own['applied'])->toBe([[$change, 21, [11, 16]]])
		->and($own['messages'])->toBe(['permission_denied'])
		->and(aggregate_bulk_action(5, $action, [11, 16], ['local_graph_id' => 21])['messages'])->toBe([])
		->and(aggregate_bulk_action(1, $action, [11, 12, 16], ['local_graph_id' => 22]))->toBe([
			'applied'  => [[$change, 22, [11, 12, 16]]],
			'messages' => [],
			'headers'  => ['Location: aggregate_graphs.php?header=false&action=edit&tab=items&id=22'],
		]);
})->with([
	'Associate with Aggregate'    => ['10', 'associate'],
	'Disassociate with Aggregate' => ['11', 'disassociate'],
])->skip($skip, $why);

test('the confirmation of a bulk action offers only the graphs the action will change', function () {
	$mixed  = aggregate_new_graphs_request(5, 'aggregate_graphs', 'form_actions', ['drp_action' => '1', 'chk_21' => 'on', 'chk_22' => 'on']);
	$own    = aggregate_new_graphs_request(5, 'aggregate_graphs', 'form_actions', ['drp_action' => '1', 'chk_21' => 'on']);
	$admin  = aggregate_new_graphs_request(1, 'aggregate_graphs', 'form_actions', ['drp_action' => '1', 'chk_21' => 'on', 'chk_22' => 'on']);
	$member = aggregate_new_graphs_request(5, 'aggregate_graphs', 'form_actions', ['drp_action' => '10', 'local_graph_id' => 21, 'chk_11' => 'on', 'chk_12' => 'on', 'chk_16' => 'on']);

	expect($mixed['offered'])->toBe([[21], ['OWN-AGGREGATE']])
		->and($mixed['messages'])->toBe(['permission_denied'])
		->and($own['offered'])->toBe([[21], ['OWN-AGGREGATE']])
		->and($own['messages'])->toBe([])
		->and($admin['offered'])->toBe([[21, 22], ['OWN-AGGREGATE', 'OTHER-AGGREGATE']])
		->and($admin['messages'])->toBe([])
		->and($member['offered'])->toBe([[11, 16], ['OWN-GRAPH', 'OWN-DISABLED-GRAPH']])
		->and($member['messages'])->toBe(['permission_denied'])
		->and(aggregate_new_graphs_request(5, 'aggregate_graphs', 'form_actions', ['drp_action' => '10', 'local_graph_id' => 22, 'chk_11' => 'on']))->toBe(aggregate_new_graphs_denied('aggregate_graphs'));
})->skip($skip, $why);

test('the confirmation of a migration looks only at the Aggregate Graphs it will change', function () {
	$migrate = static fn (int $user_id) : array => aggregate_new_graphs_request($user_id, 'aggregate_graphs', 'form_actions', ['drp_action' => '2', 'chk_21' => 'on', 'chk_22' => 'on']);

	// Aggregate Graph 22 is built from a Graph Template that has an Aggregate Template
	expect($migrate(5)['offered'])->toBe([[21], ['OWN-AGGREGATE']])
		->and($migrate(5))->not->toHaveKey('templates')
		->and($migrate(5)['messages'])->toBe(['permission_denied'])
		->and($migrate(1)['offered'])->toBe([[21, 22], ['OWN-AGGREGATE', 'OTHER-AGGREGATE']])
		->and($migrate(1)['templates'])->toBe(['OTHER-AGGREGATE-TEMPLATE'])
		->and($migrate(1)['messages'])->toBe([]);
})->skip($skip, $why);

test('a new Aggregate Graph is created only for a user who could open it', function (string $page, string $action, array $selected, array $created) {
	$create = static fn (int $user_id) : array => aggregate_new_graphs_request($user_id, $page, 'form_actions', [
		'drp_action' => $action, 'selected_items' => serialize($selected), 'title_format' => 'NEW-AGGREGATE', 'aggregate_name' => 'NEW-AGGREGATE', 'aggregate_template_id' => 1,
	]);

	// denied by default: the new Aggregate Graph would have no permission that lets the user open it
	foreach ([5, 7] as $user_id) {
		expect($create($user_id))->toBe(['applied' => [], 'messages' => ['permission_denied'], 'headers' => ['Location: ' . $page . '.php' . ($page == 'graphs' ? '' : '?header=false')]], "user $user_id");
	}

	// allowed by default, with and without exceptions, and allowed by the Graph Template rule
	foreach ([1, 8, 9, 10] as $user_id) {
		$allowed = $create($user_id);

		expect($allowed['applied'])->toBe([$created], "user $user_id")
			->and($allowed['messages'])->not->toContain('permission_denied');
	}
})->with([
	'Create New Aggregate from Aggregates' => ['aggregate_graphs', '3', [21], ['create', [21]]],
	'Create Aggregate Graph'               => ['graphs', '9', [11], ['create', 'NEW-AGGREGATE']],
	'Create Aggregate from Template'       => ['graphs', '10', [11], ['create', 'NEW-AGGREGATE']],
])->skip($skip, $why);

test('a new Aggregate Graph leaves out a source Aggregate Graph the user may not manage', function () {
	$create = static fn (array $selected) : array => aggregate_new_graphs_request(11, 'aggregate_graphs', 'form_actions', [
		'drp_action' => '3', 'selected_items' => serialize($selected), 'title_format' => 'NEW-AGGREGATE', 'aggregate_name' => 'NEW-AGGREGATE', 'aggregate_template_id' => 1,
	]);

	// user 11 could open the new Aggregate Graph, and may not manage Aggregate Graph 22
	$mixed = $create([21, 22]);

	expect($mixed['applied'])->toBe([['create', [21]]])
		->and($mixed['messages'])->toContain('permission_denied')
		->and($create([22]))->toBe(['applied' => [], 'messages' => ['permission_denied'], 'headers' => ['Location: aggregate_graphs.php?header=false']]);
})->skip($skip, $why);

test('the confirmation of a new Aggregate Graph offers nothing to a user who could not open it', function () {
	$confirm = static fn (int $user_id) : array => aggregate_new_graphs_request($user_id, 'aggregate_graphs', 'form_actions', ['drp_action' => '3', 'chk_21' => 'on']);

	// with nothing left to offer the page returns to the list, as for an empty selection
	expect($confirm(5))->toBe(['applied' => [], 'messages' => ['permission_denied', 40], 'headers' => ['Location: aggregate_graphs.php?header=false']])
		->and($confirm(1)['offered'])->toBe([[21], ['OWN-AGGREGATE']])
		->and($confirm(1)['messages'])->toBe([]);
})->skip($skip, $why);

test('a user could open a new Aggregate Graph when they may view a stored one without a permission of its own', function (int $method) {
	foreach ([1, 5, 7, 8, 9, 10] as $user_id) {
		$answer = aggregate_new_graphs_request($user_id, 'auth', 'new_aggregate_graph', ['graph_auth_method' => $method])['applied'];

		expect($answer['new'])->toBe($answer['stored'], "user $user_id");

		if ($method == 1) {
			expect($answer['new'])->toBe(!in_array($user_id, [5, 7], true), "user $user_id");
		}
	}
})->with([
	'Permissive'           => [1],
	'Restrictive'          => [2],
	'Device Based'         => [3],
	'Graph Template Based' => [4],
])->skip($skip, $why);

test('an Aggregate Graph is saved only by a user who may manage it', function () {
	$save = ['save_component_graph' => '1', 'title_format' => 'Changed'];

	expect(aggregate_new_graphs_request(5, 'aggregate_graphs', 'form_save', $save + ['local_graph_id' => 22]))->toBe(aggregate_new_graphs_denied('aggregate_graphs'))
		->and(aggregate_new_graphs_request(7, 'aggregate_graphs', 'form_save', $save + ['local_graph_id' => 22]))->toBe(aggregate_new_graphs_denied('aggregate_graphs'))
		->and(aggregate_new_graphs_request(5, 'aggregate_graphs', 'form_save', $save))->toBe(aggregate_new_graphs_denied('aggregate_graphs'))
		->and(aggregate_new_graphs_request(5, 'aggregate_graphs', 'form_save', $save + ['local_graph_id' => 21])['applied'])->toBe([['save', 21]])
		->and(aggregate_new_graphs_request(7, 'aggregate_graphs', 'form_save', $save + ['local_graph_id' => 21])['applied'])->toBe([['save', 21]])
		->and(aggregate_new_graphs_request(1, 'aggregate_graphs', 'form_save', $save + ['local_graph_id' => 22])['applied'])->toBe([['save', 22]]);
})->skip($skip, $why);

test('the New Graphs page creates graphs only on a device the user may use', function () {
	$form = ['save_component_graph' => '1', 'cg_7' => 'on'];
	$save = ['save_component_new_graphs' => '1', 'selected_graphs_array' => serialize(['cg' => [7 => [7 => true]]])];

	foreach ([5, 7] as $user_id) {
		expect(aggregate_new_graphs_request($user_id, 'graphs_new', 'form_save', $save + ['host_id' => 2]))->toBe(aggregate_new_graphs_denied('graphs_new'), "user $user_id")
			->and(aggregate_new_graphs_request($user_id, 'graphs_new', 'form_save', $form + ['host_id' => 2]))->toBe(aggregate_new_graphs_denied('graphs_new'), "user $user_id")
			->and(aggregate_new_graphs_request($user_id, 'graphs_new', 'form_save', $save + ['host_id' => 3])['applied'])->toBe([['create', 3, 'cg', 7]])
			->and(aggregate_new_graphs_request($user_id, 'graphs_new', 'form_save', $form + ['host_id' => 3])['applied'])->toBe([['form', 3]])
			// a disabled device, which the user hides and may still use
			->and(aggregate_new_graphs_request($user_id, 'graphs_new', 'form_save', $save + ['host_id' => 6])['applied'])->toBe([['create', 6, 'cg', 7]])
			->and(aggregate_new_graphs_request($user_id, 'graphs_new', 'form_save', $form + ['host_id' => 6])['applied'])->toBe([['form', 6]]);
	}

	// a graph without a device has no device to check
	expect(aggregate_new_graphs_request(5, 'graphs_new', 'form_save', $save + ['host_id' => 0]))->toBe([
		'applied'  => [['create', 0, 'cg', 7]],
		'messages' => [],
		'headers'  => ['Location: graphs_new.php?host_id=0&header=false'],
	])
		->and(aggregate_new_graphs_request(1, 'graphs_new', 'form_save', $save + ['host_id' => 2])['applied'])->toBe([['create', 2, 'cg', 7]])
		->and(aggregate_new_graphs_request(1, 'graphs_new', 'form_save', $save + ['host_id' => 6])['applied'])->toBe([['create', 6, 'cg', 7]]);
})->skip($skip, $why);

test('the New Graphs page reloads a data query only on a device the user may use', function () {
	expect(aggregate_new_graphs_request(5, 'graphs_new', 'host_reload_query', ['host_id' => 2, 'id' => 4]))->toBe(aggregate_new_graphs_denied('graphs_new'))
		->and(aggregate_new_graphs_request(7, 'graphs_new', 'host_reload_query', ['host_id' => 2, 'id' => 4]))->toBe(aggregate_new_graphs_denied('graphs_new'))
		->and(aggregate_new_graphs_request(5, 'graphs_new', 'host_reload_query', ['host_id' => 3, 'id' => 4])['applied'])->toBe([['reindex', 3, 4]])
		->and(aggregate_new_graphs_request(5, 'graphs_new', 'host_reload_query', ['host_id' => 6, 'id' => 4])['applied'])->toBe([['reindex', 6, 4]])
		->and(aggregate_new_graphs_request(1, 'graphs_new', 'host_reload_query', ['host_id' => 2, 'id' => 4])['applied'])->toBe([['reindex', 2, 4]]);
})->skip($skip, $why);

test('the New Graphs page shows only a device the user may use', function (int $method) {
	$page = static fn (int $user_id, array $request) : array => aggregate_new_graphs_request($user_id, 'graphs_new', 'new_graphs_page', $request + ['graph_type' => -1, 'graph_auth_method' => $method]);
	$view = static fn (int $device, string $title) : array => ['applied' => [], 'messages' => [], 'headers' => [], 'device' => $device, 'title' => 'New Graphs for ' . $title];

	$none     = $view(0, 'None Host Type');
	$own      = $view(3, '[ OWN-DEVICE ] (192.0.2.3 )');
	$disabled = $view(6, '[ OWN-DISABLED-DEVICE ] (192.0.2.6 )');
	$other    = $view(2, '[ OTHER-DEVICE ] (192.0.2.2 )');

	foreach ([5, 7] as $user_id) {
		expect($page($user_id, ['host_id' => 2]))->toBe(aggregate_new_graphs_denied('graphs_new'), "user $user_id")
			->and($page($user_id, ['host_id' => 3]))->toBe($own)
			->and($page($user_id, ['host_id' => 6]))->toBe($disabled)
			->and($page($user_id, ['host_id' => 0]))->toBe($none)
			// the page a refused request returns to
			->and($page($user_id, []))->toBe($own)
			->and($page($user_id, ['host_id' => '']))->toBe($own)
			// a device the session remembers, before and after its permission was removed
			->and($page($user_id, ['session_host_id' => 6]))->toBe($disabled)
			->and($page($user_id, ['session_host_id' => 2]))->toBe($own);
	}

	// a user without restrictions
	expect($page(1, []))->toBe($other)
		->and($page(1, ['host_id' => 2]))->toBe($other)
		->and($page(1, ['host_id' => 6]))->toBe($disabled)
		->and($page(1, ['host_id' => 0]))->toBe($none);
})->with(['Permissive' => [1], 'Device Based' => [3]])->skip($skip, $why);

test('the New Graphs page opens without a device for a user who may use none', function (int $method) {
	$request = ['graph_type' => -1, 'graph_auth_method' => $method];

	expect(aggregate_new_graphs_request(5, 'graphs_new', 'new_graphs_page', $request + ['host_id' => 3]))->toBe(aggregate_new_graphs_denied('graphs_new'));

	foreach ([[], ['session_host_id' => 2], ['host_id' => 0]] as $device) {
		$result = aggregate_new_graphs_request(5, 'graphs_new', 'new_graphs_page', $request + $device);

		expect($result['device'])->toBe(0)->and($result['title'])->toBe('New Graphs for None Host Type')->and($result['headers'])->toBe([]);
	}

	expect(aggregate_new_graphs_request(1, 'graphs_new', 'new_graphs_page', $request)['device'])->toBe(2);
})->with(['Restrictive' => [2], 'Graph Template Based' => [4]])->skip($skip, $why);

test('the lists of the Aggregate Graphs page show only the graphs the user may manage', function () {
	$list  = static fn (int $user_id, array $request = []) : array => aggregate_new_graphs_request($user_id, 'aggregate_graphs', 'aggregate_graph', $request)['listed'];
	$items = static fn (int $user_id, array $request = []) : array => aggregate_new_graphs_request($user_id, 'aggregate_graphs', 'aggregate_items', $request + ['id' => 21, 'matching' => 'false'])['listed'];
	$own   = ['OWN-AGGREGATE', 'OWN-DISABLED-GRAPH', 'OWN-GRAPH'];
	$all   = ['OTHER-AGGREGATE', 'OTHER-GRAPH', 'OWN-AGGREGATE', 'OWN-DISABLED-GRAPH', 'OWN-GRAPH'];

	expect($list(5))->toBe(['OWN-AGGREGATE'])
		->and($list(7))->toBe(['OWN-AGGREGATE'])
		->and($list(5, ['filter' => 'OTHER']))->toBe([])
		->and($list(1))->toBe(['OTHER-AGGREGATE', 'OWN-AGGREGATE'])
		->and($list(1, ['filter' => 'OTHER']))->toBe(['OTHER-AGGREGATE'])
		// the graphs offered to the Aggregate Graph, with the one on a disabled device
		->and($items(5))->toBe($own)
		->and($items(7))->toBe($own)
		->and($items(5, ['rfilter' => 'OTHER']))->toBe([])
		->and($items(5, ['matching' => 'on']))->toBe(['OWN-GRAPH'])
		->and($items(1))->toBe($all)
		->and($items(1, ['rfilter' => 'OTHER']))->toBe(['OTHER-AGGREGATE', 'OTHER-GRAPH']);
})->skip($skip, $why);

test('the lists of the Aggregate Graphs page leave out the graphs of a removed device, as the permission check does', function () {
	$listed = static fn (int $user_id, string $page, string $function) : array => aggregate_new_graphs_request($user_id, $page, $function, ['id' => 21, 'matching' => 'false'])['listed'];

	foreach ([1, 5, 7, 8, 9, 10] as $user_id) {
		$manageable = $listed($user_id, 'auth', 'manageable_graphs');

		expect($manageable)->not->toContain('REMOVED-DEVICE-GRAPH')
			->and($listed($user_id, 'aggregate_graphs', 'aggregate_items'))->toBe($manageable, "user $user_id")
			->and($listed($user_id, 'aggregate_graphs', 'aggregate_graph'))->toBe(array_values(array_filter($manageable, static fn (string $title) : bool => str_ends_with($title, '-AGGREGATE'))), "user $user_id");
	}

	// the actions already leave such a graph out
	$associate = aggregate_bulk_action(1, '10', [11, 14], ['local_graph_id' => 21]);

	expect($associate['applied'])->toBe([['associate', 21, [11]]])
		->and($associate['messages'])->toBe(['permission_denied']);
})->skip($skip, $why);
