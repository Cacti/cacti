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
 * The Devices page checks the permission for the device on every action that takes one: the edit
 * page, save, re-index, ping, debug, poller cache, data query and graph template actions, the
 * bulk actions and the export. The "Hide Disabled Devices" setting does not apply. The devices
 * and users are described in DevicePagePermissionsProbe.php.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

const DEVICE_PAGE_ADMIN      = 1;
const DEVICE_PAGE_RESTRICTED = 3;
const DEVICE_PAGE_GROUP      = 4;
const DEVICE_PAGE_GROUP_ALL  = 5;
const DEVICE_PAGE_EXCEPTIONS = 6;

function device_page(int $user, array $request, array $options = []) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DevicePagePermissionsProbe.php', [json_encode(['user' => $user, 'request' => $request] + $options, JSON_THROW_ON_ERROR)]);
}

function device_page_refused() : array {
	return ['reached' => [], 'messages' => ['permission_denied'], 'location' => 'host.php', 'status' => '', 'output' => ''];
}

/** Returns the first word of each line of the export after its header, which is the device id. */
function device_page_export(int $user) : array {
	return array_map(intval(...), array_slice(explode("\n", trim(device_page($user, ['action' => 'export'])['output'])), 1));
}

dataset('device requests', [
	'edit'          => [['action' => 'edit'], 'id', 'host_edit'],
	'save'          => [['action' => 'save', 'save_component_host' => 1], 'id', 'api_device_save'],
	'ping'          => [['action' => 'ping_host'], 'id', 'api_device_ping_device'],
	'reindex'       => [['action' => 'reindex'], 'host_id', 'reindex'],
	'add template'  => [['action' => 'gt_add', 'graph_template_id' => 5], 'host_id', 'REPLACE'],
	'drop template' => [['action' => 'gt_remove', 'id' => 5], 'host_id', 'api_device_gt_remove'],
	'add query'     => [['action' => 'query_add', 'snmp_query_id' => 7, 'reindex_method' => 1], 'host_id', 'api_device_dq_add'],
	'drop query'    => [['action' => 'query_remove', 'id' => 7], 'host_id', 'api_device_dq_remove'],
	'change query'  => [['action' => 'query_change', 'data_query_id' => 7, 'reindex_method' => 1], 'host_id', 'api_device_dq_change'],
	'reload query'  => [['action' => 'query_reload', 'id' => 7], 'host_id', 'run_data_query'],
	'verbose query' => [['action' => 'query_verbose', 'id' => 7], 'host_id', 'run_data_query'],
	'debug on'      => [['action' => 'enable_debug'], 'host_id', 'enable_device_debug'],
	'debug off'     => [['action' => 'disable_debug'], 'host_id', 'disable_device_debug'],
	'poller cache'  => [['action' => 'repopulate'], 'host_id', 'push_out_host'],
]);

dataset('bulk actions', [
	'enable'     => ['2', 'api_device_enable_devices'],
	'disable'    => ['3', 'api_device_disable_devices'],
	'change'     => ['4', 'api_device_change_options'],
	'statistics' => ['5', 'api_device_clear_statistics'],
	'sync'       => ['7', 'api_device_sync_device_templates'],
	'report'     => ['8', 'reports_add_devices'],
	'delete'     => ['1', 'api_device_remove_multi'],
]);

test('a request reaches the devices the user may manage and no others', function (array $request, string $key, string $reached) : void {
	foreach ([
		[DEVICE_PAGE_ADMIN, [10, 11, 12, 20, 30, 99], []],
		[DEVICE_PAGE_GROUP_ALL, [10, 20, 30, 99], []],
		[DEVICE_PAGE_RESTRICTED, [10, 11, 12, 13], [20, 30, 99, -1]],
		[DEVICE_PAGE_GROUP, [10, 11, 12, 13], [20, 30, 99, -1]],
	] as [$user, $allowed, $refused]) {
		foreach ($allowed as $id) {
			$result = device_page($user, [$key => $id] + $request);

			expect($result['reached'][0][0] ?? null)->toBe($reached, "user $user device $id")
				->and($result['messages'])->not->toContain('permission_denied');
		}

		foreach ($refused as $id) {
			expect(device_page($user, [$key => $id] + $request))->toBe(device_page_refused(), "user $user device $id");
		}
	}
})->with('device requests');

test('an action of the edit page without a device is refused only to a user with device restrictions', function (array $request, string $key, string $reached) : void {
	if ($key === 'host_id') {
		expect(device_page(DEVICE_PAGE_RESTRICTED, [$key => 0] + $request))->toBe(device_page_refused())
			->and(device_page(DEVICE_PAGE_RESTRICTED, $request))->toBe(device_page_refused())
			->and(device_page(DEVICE_PAGE_ADMIN, [$key => 0] + $request)['messages'])->not->toContain('permission_denied');
	} else {
		expect(device_page(DEVICE_PAGE_ADMIN, [$key => 0] + $request, ['new_id' => 21])['reached'][0][0])->toBe($reached);
	}
})->with('device requests');

test('a user with device restrictions can open the form for a new device and create it', function (mixed $id) : void {
	expect(device_page(DEVICE_PAGE_RESTRICTED, ['action' => 'edit'] + $id)['reached'])->toHaveCount(1);

	$save    = ['action' => 'save', 'save_component_host' => 1] + $id;
	$created = [['api_device_save', 0]];

	// the edit page of the new device opens only for a user who may manage it
	$result = device_page(DEVICE_PAGE_RESTRICTED, $save, ['new_id' => 21]);
	expect($result['reached'])->toBe($created)->and($result['messages'])->toBe([])->and($result['location'])->toBe('host.php');

	$result = device_page(DEVICE_PAGE_RESTRICTED, $save, ['new_id' => 12]);
	expect($result['reached'])->toBe($created)->and($result['location'])->toBe('host.php?header=false&action=edit&id=12');

	$result = device_page(DEVICE_PAGE_ADMIN, $save, ['new_id' => 21]);
	expect($result['reached'])->toBe($created)->and($result['location'])->toBe('host.php?header=false&action=edit&id=21');
})->with([[[]], [['id' => 0]], [['id' => '']]]);

test('the ping request of the edit page gets the refusal as its answer', function () : void {
	$result = device_page(DEVICE_PAGE_RESTRICTED, ['action' => 'ping_host', 'id' => 20], ['ajax' => true]);

	expect($result['reached'])->toBe([])
		->and($result['status'])->toBe('HTTP/1.1 401 Permission Denied')
		->and($result['output'])->toContain('You are not permitted')
		->and($result['location'])->toBe('');
});

test('the ping request of the form for a new device is answered for a user with device restrictions', function (array $id) : void {
	foreach ([DEVICE_PAGE_RESTRICTED, DEVICE_PAGE_GROUP, DEVICE_PAGE_ADMIN] as $user) {
		$result = device_page($user, ['action' => 'ping_host'] + $id, ['ajax' => true]);

		expect($result['reached'])->toHaveCount(1, "user $user")
			->and($result['reached'][0][0])->toBe('api_device_ping_device')
			->and($result['reached'][0][1])->toBeEmpty()
			->and($result['messages'])->toBe([])
			->and($result['status'])->toBe('')
			->and($result['location'])->toBe('');
	}

	// an id that names no device is still refused
	foreach ([-1, 99, 30] as $device) {
		expect(device_page(DEVICE_PAGE_RESTRICTED, ['action' => 'ping_host', 'id' => $device], ['ajax' => true])['status'])->toBe('HTTP/1.1 401 Permission Denied', "device $device");
	}
})->with([[[]], [['id' => 0]], [['id' => '']]]);

test('each graph permission method decides about a device with and without graphs', function (int $method, int $user, array $allowed, array $refused) : void {
	$request = ['action' => 'query_add', 'snmp_query_id' => 7, 'reindex_method' => 1];

	foreach ($allowed as $id) {
		expect(device_page($user, ['host_id' => $id] + $request, ['method' => $method])['reached'])->toBe([['api_device_dq_add', $id, 7, 1]], "device $id");
	}

	foreach ($refused as $id) {
		expect(device_page($user, ['host_id' => $id] + $request, ['method' => $method]))->toBe(device_page_refused(), "device $id");
	}
})->with([
	'permissive, user'      => [1, DEVICE_PAGE_RESTRICTED, [10, 11, 12, 13], [20, 21, 30, 99]],
	'permissive, group'     => [1, DEVICE_PAGE_GROUP, [10, 11, 12, 13], [20, 21, 30, 99]],
	'permissive, admin'     => [1, DEVICE_PAGE_ADMIN, [10, 20, 30], []],
	'restrictive, user'     => [2, DEVICE_PAGE_RESTRICTED, [10, 11, 12, 13], [20, 21, 30, 99]],
	'restrictive, group'    => [2, DEVICE_PAGE_GROUP, [10, 11, 12, 13], [20, 21, 30, 99]],
	'restrictive, all but'  => [2, DEVICE_PAGE_EXCEPTIONS, [10, 11, 12, 13, 21], [20, 30, 99]],
	'restrictive, admin'    => [2, DEVICE_PAGE_ADMIN, [10, 20, 30], []],
	'device based, user'    => [3, DEVICE_PAGE_RESTRICTED, [10, 11, 12, 13], [20, 21, 30, 99]],
	'device based, group'   => [3, DEVICE_PAGE_GROUP, [10, 11, 12, 13], [20, 21, 30, 99]],
	'device based, all but' => [3, DEVICE_PAGE_EXCEPTIONS, [10, 11, 12, 13, 21], [20, 30, 99]],
	'device based, admin'   => [3, DEVICE_PAGE_ADMIN, [10, 20, 30], []],
	'template, user'        => [4, DEVICE_PAGE_RESTRICTED, [10, 11, 12], [13, 20, 21, 30, 99]],
	'template, group'       => [4, DEVICE_PAGE_GROUP, [10, 11, 12], [13, 20, 21, 30, 99]],
	'template, group all'   => [4, DEVICE_PAGE_GROUP_ALL, [10, 13, 20, 30], []],
]);

test('a bulk action skips the devices the user may not manage', function (string $action, string $reached) : void {
	$request = ['action' => 'actions', 'drp_action' => $action, 'selected_items' => [10, 20, 12, 99], 'report_id' => 1, 'timespan' => 1, 'align' => 1];

	foreach ([DEVICE_PAGE_RESTRICTED, DEVICE_PAGE_GROUP] as $user) {
		$result = device_page($user, $request);

		expect($result['reached'])->toHaveCount(1)
			->and($result['reached'][0][0])->toBe($reached)
			->and(array_map(intval(...), $result['reached'][0][1]))->toBe([10, 12])
			->and($result['messages'])->not->toBe([])
			->and($result['location'])->toStartWith('host.php');
	}

	$result = device_page(DEVICE_PAGE_ADMIN, ['selected_items' => [10, 20, 12]] + $request);

	expect(array_map(intval(...), $result['reached'][0][1]))->toBe([10, 20, 12])
		->and($result['messages'])->not->toContain('permission_denied');
})->with('bulk actions');

test('a bulk action without a device the user may manage changes nothing', function () : void {
	foreach (['1', '2', '3', '4', '5', '6', '7', 'tr_1', 'plugin_action'] as $action) {
		$result = device_page(DEVICE_PAGE_RESTRICTED, ['action' => 'actions', 'drp_action' => $action, 'selected_items' => [20, 99], 'tree_id' => 1, 'tree_item_id' => 0]);

		expect($result['reached'])->toBe([], $action)
			->and($result['messages'])->toBe(['permission_denied'])
			->and($result['location'])->toStartWith('host.php');
	}
});

test('a bulk action takes no device id of zero or below from a user with device restrictions', function (mixed $id) : void {
	$request = ['action' => 'actions', 'selected_items' => [$id], 'tree_id' => 1, 'tree_item_id' => 0, 'report_id' => 1, 'timespan' => 1, 'align' => 1];

	foreach ([DEVICE_PAGE_RESTRICTED, DEVICE_PAGE_GROUP] as $user) {
		foreach (['1', '2', '3', '4', '5', '6', '7', 'tr_1', 'plugin_action'] as $action) {
			$result = device_page($user, ['drp_action' => $action] + $request);

			expect($result['reached'])->toBe([], "user $user action $action")
				->and($result['messages'])->toBe(['permission_denied'])
				->and($result['location'])->toStartWith('host.php');
		}

		// a report is given no device, and has its own message
		$result = device_page($user, ['drp_action' => '8'] + $request);

		expect($result['reached'])->toBe([['reports_add_devices', []]], "user $user")
			->and($result['messages'])->toContain('reports_device_not_found');

		// the devices of the selection that the user may manage are still acted on
		$result = device_page($user, ['drp_action' => '2', 'selected_items' => [$id, 10, $id, 12]] + $request);

		expect($result['reached'])->toHaveCount(1, "user $user")
			->and(array_map(intval(...), $result['reached'][0][1]))->toBe([10, 12])
			->and($result['messages'])->toBe(['permission_denied']);

		// a plugin reads the same from the request
		$result = device_page($user, ['drp_action' => 'plugin_action', 'selected_items' => [$id, 10]] + $request);

		expect(unserialize($result['reached'][0][1]))->toEqual([10], "user $user");
	}

	// a user without device restrictions is refused nothing, as before
	foreach ([DEVICE_PAGE_ADMIN, DEVICE_PAGE_GROUP_ALL] as $user) {
		$result = device_page($user, ['drp_action' => '2'] + $request);

		expect($result['reached'][0][0] ?? null)->toBe('api_device_enable_devices', "user $user")
			->and($result['messages'])->toBe([]);
	}
})->with([0, -1, '']);

test('a plugin bulk action reads only the devices the user may manage from the request', function () : void {
	$request = ['action' => 'actions', 'drp_action' => 'plugin_action', 'selected_items' => [20, 10]];

	expect(unserialize(device_page(DEVICE_PAGE_RESTRICTED, $request)['reached'][0][1]))->toEqual([10])
		->and(unserialize(device_page(DEVICE_PAGE_ADMIN, $request)['reached'][0][1]))->toBe(['20', '10']);
});

test('the bulk action confirmation lists only the devices the user may manage', function () : void {
	$request = ['action' => 'actions', 'drp_action' => '2', 'chk_10' => 'on', 'chk_20' => 'on', 'chk_11' => 'on'];

	$result = device_page(DEVICE_PAGE_RESTRICTED, $request);
	$page   = json_encode($result['reached']) . $result['output'];

	expect($page)->toContain('<li>own<', '<li>own disabled<')->not->toContain('<li>other<')
		->and($result['messages'])->toBe(['permission_denied']);

	$result = device_page(DEVICE_PAGE_ADMIN, $request);

	expect(json_encode($result['reached']) . $result['output'])->toContain('<li>own<', '<li>own disabled<', '<li>other<')
		->and($result['messages'])->toBe([]);
});

test('the export holds the devices the user may manage, with the disabled ones', function () : void {
	expect(device_page_export(DEVICE_PAGE_ADMIN))->toBe([10, 11, 12, 13, 20, 21])
		->and(device_page_export(DEVICE_PAGE_GROUP_ALL))->toBe([10, 11, 12, 13, 20, 21])
		->and(device_page_export(DEVICE_PAGE_RESTRICTED))->toBe([10, 11, 12, 13])
		->and(device_page_export(DEVICE_PAGE_GROUP))->toBe([10, 11, 12, 13]);
});

test('a permission query that fails refuses the request', function (int $user, string $query) : void {
	foreach ([1, 2, 3, 4] as $method) {
		expect(device_page($user, ['action' => 'enable_debug', 'host_id' => 20], ['method' => $method, 'fail' => $query]))->toBe(device_page_refused(), "method $method");
	}
})->with([
	'device exceptions' => [DEVICE_PAGE_EXCEPTIONS, 'COUNT(*)'],
	'devices'           => [DEVICE_PAGE_EXCEPTIONS, 'FROM host AS h'],
	'user'              => [DEVICE_PAGE_EXCEPTIONS, 'FROM user_auth'],
	'groups'            => [DEVICE_PAGE_GROUP_ALL, 'FROM user_auth_group'],
]);
