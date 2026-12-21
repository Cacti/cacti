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

namespace CactiAllowedBranchesFixture;

/*
 * The list of tree branches offered to a user with restricted permissions holds
 * the branches the tree view shows, and no others. Its permissions are those of
 * the given user, and they are read together, not for each branch.
 */

require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

define(__NAMESPACE__ . '\SESS_USER_ID', 'sess_user_id');

foreach (['is_tree_branch_empty', 'get_tree_visible_branches', 'tree_visible_branches_cache', 'reset_tree_visible_branches', 'get_allowed_branches'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

// User 6 may view these, and the signed-in user 5 nothing.
const ALLOWED = [6 => ['graphs' => [1], 'devices' => [2]]];

// Device 2 is in site 7, device 3 in site 8.
const SITES = [2 => 7, 3 => 8];

function allowed_branches_items() : array {
	$items = [];

	// id => [parent, graph, device, site, tree]
	foreach ([
		20 => [0, 0, 0, 0, 1], 30 => [20, 1, 0, 0, 1],                          // holds a permitted graph
		21 => [0, 0, 0, 0, 1], 31 => [21, 9, 0, 0, 1], 32 => [21, 0, 0, 8, 1],  // holds nothing permitted
		22 => [0, 0, 0, 0, 1], 33 => [22, 0, 0, 8, 1], 34 => [22, 0, 2, 0, 1],  // a site, and a permitted device next to it
		23 => [0, 0, 0, 0, 1], 24 => [23, 0, 0, 0, 1], 35 => [24, 0, 2, 0, 1],  // a permitted device one level down
		25 => [0, 0, 0, 0, 1], 36 => [25, 0, 0, 7, 1],                          // a site with a permitted device
		26 => [0, 0, 0, 0, 1],                                                  // empty
		27 => [28, 0, 0, 0, 1], 28 => [27, 0, 0, 0, 1], 37 => [28, 1, 0, 0, 1], // a parent cycle
		38 => [0, 0, 0, 8, 1],                                              // a site at the root of the tree
		40 => [0, 0, 0, 0, 2], 41 => [40, 1, 0, 0, 2],                          // another tree
	] as $id => [$parent, $graph, $host, $site, $tree]) {
		$items[] = ['id' => $id, 'parent' => $parent, 'local_graph_id' => $graph, 'host_id' => $host, 'site_id' => $site, 'graph_tree_id' => $tree];
	}

	return $items;
}

function auth_valid_user(mixed &$user_id) : bool {
	return true;
}

function read_config_option(string $name) : int {
	return 1;
}

function get_allowed_trees() : array {
	return [['id' => 1, 'name' => 'Tree'], ['id' => 2, 'name' => 'Other']];
}

function get_simple_device_perms(int $user_id) : bool {
	return $GLOBALS['branch_perms']['devices'];
}

function get_simple_graph_perms(int $user_id) : bool {
	return $GLOBALS['branch_perms']['graphs'];
}

function get_policies(int $user_id) : array {
	return [];
}

function allowed_branches_ids(string $sql_where, string $column) : ?array {
	return preg_match('/^' . $column . ' IN\(([0-9,]+)\)$/', $sql_where, $ids) ? array_map('intval', explode(',', $ids[1])) : null;
}

function get_allowed_graphs(string $sql_where = '', mixed $sql_order = '', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0) : array {
	$GLOBALS['branch_checks']++;
	$allowed = ALLOWED[$user_id ?: $_SESSION['sess_user_id']]['graphs'] ?? [];

	return array_map(static fn (int $id) : array => ['local_graph_id' => $id], array_values(array_intersect(allowed_branches_ids($sql_where, 'gl\.id'), $allowed)));
}

function get_allowed_devices(string $sql_where = '', mixed $sql_order = '', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0) : array {
	$GLOBALS['branch_checks']++;
	$allowed = $GLOBALS['branch_perms']['devices'] ? [2, 3] : (ALLOWED[$user_id ?: $_SESSION['sess_user_id']]['devices'] ?? []);
	$ids     = allowed_branches_ids($sql_where, 'h\.id');
	$sites   = allowed_branches_ids($sql_where, 'h\.site_id');
	$rows    = [];

	foreach ($allowed as $id) {
		if (($ids === null || in_array($id, $ids, true)) && ($sites === null || in_array(SITES[$id], $sites, true))) {
			$rows[] = ['id' => $id, 'description' => 'device', 'site_id' => SITES[$id]];
		}
	}

	return $rows;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function array_rekey(array $rows, string $key, string $value) : array {
	return array_column($rows, $value, $key);
}

function db_qstr(string $value) : string {
	return "'" . $value . "'";
}

function __(string $text) : string {
	return $text;
}

function get_total_row_data() : int {
	return count($GLOBALS['branch_rows']);
}

// Answers the queries that is_tree_branch_empty() and get_tree_visible_branches() make.
function db_fetch_assoc_prepared(string $sql, array $params) : array|false {
	if (strpos($sql, 'SELECT DISTINCT gt.id') !== false) {
		$GLOBALS['branch_tree_lookups'][] = [substr_count($sql, '?'), $params];
		$GLOBALS['branch_tree_sql'][]     = (string) preg_replace('/\s+/', ' ', $sql);

		return [['id' => '1']];
	}

	if (strpos($sql, ') UNION (') !== false) {
		return db_fetch_assoc($sql);
	}

	if (strpos($sql, 'FROM host') !== false) {
		return array_map(static fn (int $id) : array => ['id' => $id, 'site_id' => SITES[$id]], array_keys(array_intersect(SITES, $params)));
	}

	if (strpos($sql, 'graph_tree_id IN (') !== false) {
		return array_values(array_filter(allowed_branches_items(), static fn (array $item) : bool => in_array($item['graph_tree_id'], $params, true)));
	}

	return array_values(array_filter(allowed_branches_items(), static fn (array $item) : bool => $item['graph_tree_id'] == $params[0] && $item['parent'] == $params[1] &&
		(strpos($sql, 'local_graph_id > 0') === false || $item['local_graph_id'] > 0) && (strpos($sql, 'host_id > 0') === false || $item['host_id'] > 0) &&
		(strpos($sql, 'site_id > 0') === false || $item['site_id'] > 0) && (strpos($sql, 'host_id = 0') === false || ($item['host_id'] == 0 && $item['local_graph_id'] == 0))));
}

// Answers the list with its branch items, limited as the query asks.
function db_fetch_assoc(string $sql) : array|false {
	if (strpos($sql, 'SELECT DISTINCT h.id') !== false) {
		return [];
	}

	if ($GLOBALS['branch_list_failed']) {
		return false;
	}

	$filled = preg_match('/IF\(gti\.site_id > 0, gti\.parent, gti\.id\) IN \(([0-9,]+)\)/', $sql, $ids) ? array_map('intval', explode(',', $ids[1])) : null;
	$rows   = [];

	foreach (allowed_branches_items() as $item) {
		if ($item['graph_tree_id'] == 1 && $item['local_graph_id'] == 0 && $item['host_id'] == 0 && ($filled === null || in_array($item['site_id'] > 0 ? $item['parent'] : $item['id'], $filled, true))) {
			$rows[] = ['id' => (string) $item['id'], 'name' => 'Branch: ' . $item['id']];
		}
	}

	return $GLOBALS['branch_rows'] = $rows;
}

function allowed_branches_list(int $user_id) : array {
	$total = 0;
	$ids   = array_map('intval', array_column(get_allowed_branches('gt.id = 1', 'name', '', $total, $user_id), 'id'));

	expect($total)->toBe(count($ids));
	sort($ids);

	return $ids;
}

beforeEach(function () : void {
	$_SESSION = ['sess_user_id' => 5];

	// each test changes the permissions behind the per-request visibility cache
	reset_tree_visible_branches();

	$GLOBALS['branch_perms']        = ['devices' => false, 'graphs' => false];
	$GLOBALS['branch_rows']         = [];
	$GLOBALS['branch_checks']       = 0;
	$GLOBALS['branch_list_failed']  = false;
	$GLOBALS['branch_tree_lookups'] = [];
	$GLOBALS['branch_tree_sql']     = [];
});

test('a failed branch query offers no selections', function () : void {
	$GLOBALS['branch_list_failed'] = true;

	expect(allowed_branches_list(6))->toBe([]);
});

test('a restricted user is offered only the branches the tree view shows', function () : void {
	expect(allowed_branches_list(6))->toBe([20, 22, 23, 24, 25, 27, 28, 33, 36, 38]);

	// one check for the list, one for graphs and one for direct and site devices together
	expect($GLOBALS['branch_checks'])->toBe(3);
});

test('the list is that of the given user', function () : void {
	expect(allowed_branches_list(5))->toBe([38]);

	$_SESSION = ['sess_user_id' => 6];

	expect(allowed_branches_list(5))->toBe([38]);
});

test('the list and the tree view agree on every branch', function (bool $devices, bool $graphs) : void {
	$GLOBALS['branch_perms'] = ['devices' => $devices, 'graphs' => $graphs];

	$_SESSION = ['sess_user_id' => 6];
	$shown    = [];

	foreach ([20, 21, 22, 23, 24, 25, 26] as $id) {
		if (!is_tree_branch_empty(1, $id)) {
			$shown[] = $id;
		}
	}

	expect($shown)->toContain(22)
		->and(array_values(array_intersect(allowed_branches_list(6), [20, 21, 22, 23, 24, 25, 26])))->toBe($shown);
})->with([
	'graph restrictions'  => [true, false],
	'device restrictions' => [false, true],
	'both'                => [false, false],
]);

test('a user without restrictions keeps the empty branches', function () : void {
	$GLOBALS['branch_perms'] = ['devices' => true, 'graphs' => true];

	expect(allowed_branches_list(6))->toContain(21, 26)
		->and($GLOBALS['branch_checks'])->toBe(0);
});

test('the tree lookup receives the values bound to the condition', function () : void {
	$total = 0;

	get_allowed_branches('gt.id = ?', 'name', '', $total, 6, [1]);

	expect($GLOBALS['branch_tree_lookups'])->toBe([[1, [1]]]);
});

test('a condition with alternatives limits the tree lookup as a whole', function () : void {
	$total = 0;

	get_allowed_branches('gt.id = ? OR gt.id = ?', 'name', '', $total, 6, [1, 2]);

	expect($GLOBALS['branch_tree_sql'][0])->toEndWith('WHERE (gt.id = ? OR gt.id = ?)');
});
