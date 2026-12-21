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

declare(strict_types = 1);

/*
 * get_allowed_tree_level() and get_allowed_graph_items() decide what a user
 * sees in tree branches and graph pickers. The production functions run here
 * against recording doubles for the database and the permission checks.
 */

namespace Cacti\Tests\AllowedTreeLevelAndGraphItems;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

function auth_valid_user(int $user_id) : bool {
	return $GLOBALS['tlgi_valid'];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['tlgi_sql'][]      = $sql;
	$GLOBALS['tlgi_prepared'][] = $params;

	return $GLOBALS['tlgi_rows'];
}

function db_fetch_assoc(string $sql, bool $log = true) : array {
	$GLOBALS['tlgi_sql'][] = $sql;

	return $GLOBALS['tlgi_rows'];
}

function is_device_allowed(int $host_id, int $user_id = 0) : bool {
	$GLOBALS['tlgi_device_checks'][] = [$host_id, $user_id];

	return in_array($host_id, $GLOBALS['tlgi_devices'], true);
}

function is_graph_allowed(int $local_graph_id, int $user_id = 0) : bool {
	return in_array($local_graph_id, $GLOBALS['tlgi_graphs'], true);
}

// get_allowed_graph_items() applies the device policy in its query for a user
// who may not view every device. These tests run the user who may view every
// device, so the policy helpers need no permission tables; the per-device
// check that follows the query is the one under test.
function get_simple_device_perms(int $user_id) : bool {
	return true;
}

function read_user_setting(string $name, mixed $default = false, bool $force = false, int $user = 0) : string {
	return $name === 'hide_disabled' ? $GLOBALS['tlgi_hide_disabled'] : '';
}

foreach (['get_allowed_tree_level', 'get_allowed_graph_items'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

function tlgi_item(int $id, int $host = 0, int $graph = 0) : array {
	return ['id'      => $id, 'title' => 'item ' . $id, 'host_id' => $host, 'site_id' => 0,
		'local_graph_id' => $graph, 'host_grouping_type' => 1, 'hostname' => null, 'sitename' => null];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('tlgi_device_checks', 'tlgi_devices', 'tlgi_graphs', 'tlgi_prepared', 'tlgi_rows', 'tlgi_sql', 'tlgi_valid', 'tlgi_hide_disabled');
});

beforeEach(function () : void {
	$this->session = $_SESSION ?? [];

	$GLOBALS['tlgi_valid']         = true;
	$GLOBALS['tlgi_hide_disabled'] = '';
	$GLOBALS['tlgi_rows']          = [];
	$GLOBALS['tlgi_prepared']      = [];
	$GLOBALS['tlgi_sql']           = [];
	$GLOBALS['tlgi_device_checks'] = [];
	$GLOBALS['tlgi_devices']       = [];
	$GLOBALS['tlgi_graphs']        = [];
});

afterEach(function () : void {
	$_SESSION = $this->session;

	foreach (['valid', 'hide_disabled', 'rows', 'prepared', 'sql', 'device_checks', 'devices', 'graphs'] as $name) {
		unset($GLOBALS['tlgi_' . $name]);
	}
});

describe('get_allowed_tree_level', function () : void {
	test('a branch is read for the given tree and parent only', function () : void {
		get_allowed_tree_level(7, 12, true);

		expect($GLOBALS['tlgi_prepared'])->toBe([[7, 12]]);
	});

	test('the editor sees every item without any permission check', function () : void {
		$GLOBALS['tlgi_rows'] = [tlgi_item(1, 10), tlgi_item(2, 0, 20), tlgi_item(3)];

		expect(get_allowed_tree_level(1, 0, true, 4))->toHaveCount(3)
			->and($GLOBALS['tlgi_device_checks'])->toBe([]);
	});

	test('a viewer loses the devices and graphs they may not see', function () : void {
		$GLOBALS['tlgi_rows']    = [tlgi_item(1, 10), tlgi_item(2, 11), tlgi_item(3, 0, 20), tlgi_item(4, 0, 21)];
		$GLOBALS['tlgi_devices'] = [10];
		$GLOBALS['tlgi_graphs']  = [21];

		$ids = array_column(get_allowed_tree_level(1, 0, false, 4), 'id');

		expect($ids)->toBe([1, 4]);
	});

	test('headers and other items without a device or graph stay visible', function () : void {
		$GLOBALS['tlgi_rows'] = [tlgi_item(1), tlgi_item(2)];

		expect(array_column(get_allowed_tree_level(1, 0, false, 4), 'id'))->toBe([1, 2]);
	});

	test('the permission check runs for the requested user', function () : void {
		$GLOBALS['tlgi_rows'] = [tlgi_item(1, 10)];

		get_allowed_tree_level(1, 0, false, 9);

		expect($GLOBALS['tlgi_device_checks'])->toBe([[10, 9]]);
	});

	test('a viewer of a branch with no items gets an empty list', function () : void {
		expect(get_allowed_tree_level(1, 5))->toBe([]);
	});
});

describe('get_allowed_graph_items', function () : void {
	test('an invalid user gets nothing and no query is run', function () : void {
		$GLOBALS['tlgi_valid'] = false;
		$GLOBALS['tlgi_rows']  = [['id' => 1, 'name' => 'a', 'host_id' => 10]];

		expect(get_allowed_graph_items('1=1'))->toBe([])
			->and($GLOBALS['tlgi_sql'])->toBe([]);
	});

	test('items on devices the user may not see are dropped', function () : void {
		$GLOBALS['tlgi_rows']    = [
			['id' => 1, 'name' => 'one (x)', 'host_id' => 10],
			['id' => 2, 'name' => 'two (x)', 'host_id' => 11],
		];
		$GLOBALS['tlgi_devices'] = [11];

		expect(get_allowed_graph_items('', 'name', 20, 3))->toBe([['id' => 2, 'name' => 'two (x)']]);
	});

	test('the session user is checked when no user is given', function () : void {
		$_SESSION[SESS_USER_ID] = 42;
		$GLOBALS['tlgi_rows']   = [['id' => 1, 'name' => 'one (x)', 'host_id' => 10]];

		get_allowed_graph_items('');

		expect($GLOBALS['tlgi_device_checks'])->toBe([[10, 42]]);
	});

	// the device policy is always part of the query, so the caller's filter is the optional WHERE part
	test('the where, order and limit parts are added only when given', function (string $where, string $order, int|string $limit, array $present, array $absent) : void {
		get_allowed_graph_items($where, $order, $limit, 1);

		$sql = $GLOBALS['tlgi_sql'][0];

		foreach ($present as $fragment) {
			expect($sql)->toContain($fragment);
		}

		foreach ($absent as $fragment) {
			expect($sql)->not->toContain($fragment);
		}
	})->with([
		'all three'          => ['dl.host_id = 5', 'dtd.name_cache', 20, ['WHERE (dl.host_id = 5) AND (dl.host_id = 0 OR', 'ORDER BY dtd.name_cache', 'LIMIT 20'], []],
		'no clauses'         => ['', '', 20, ['WHERE (dl.host_id = 0 OR', 'LIMIT 20'], ['ORDER BY', 'dl.host_id = 5']],
		'limit of minus one' => ['', 'name', -1, ['ORDER BY name'], ['LIMIT']],
		'empty limit'        => ['', 'name', '', [], ['LIMIT']],
		'range limit'        => ['', 'name', '10,5', ['LIMIT 10,5'], []],
	]);

	test('a user who may view every device is still not shown deleted devices, nor disabled ones when they hide them', function (string $hide, bool $disabledFiltered) : void {
		$GLOBALS['tlgi_hide_disabled'] = $hide;

		get_allowed_graph_items('', 'name', 20, 1);

		$sql = $GLOBALS['tlgi_sql'][0];

		expect($sql)->toContain("h.deleted = ''")
			->and(str_contains($sql, 'h.disabled'))->toBe($disabledFiltered);
	})->with([
		'disabled devices shown'  => ['', false],
		'disabled devices hidden' => ['on', true],
	]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
