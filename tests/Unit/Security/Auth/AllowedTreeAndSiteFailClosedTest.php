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
 * #9017: tree content, branch and site listings must fail closed. A user with
 * no permitted tree, a request for a tree outside the permitted set, or a
 * per-device permission user with no permitted device must receive nothing
 * rather than an unfiltered listing.
 */

namespace AllowedTreeAndSiteFailClosedTest;

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

$GLOBALS['fc_trees']        = [];
$GLOBALS['fc_devices']      = [];
$GLOBALS['fc_simple_perms'] = true;
$GLOBALS['fc_auth_method']  = 1;
$GLOBALS['fc_queries']      = [];
$GLOBALS['fc_params']       = [];
$GLOBALS['fc_device_calls'] = [];

function auth_valid_user(int $user_id) : bool {
	return true;
}

function read_config_option(string $name) : mixed {
	return $name == 'auth_method' ? $GLOBALS['fc_auth_method'] : '';
}

function get_allowed_trees(bool $edit = false, bool $return_sql = false, string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, array $sql_params = []) : array {
	$total_rows = cacti_sizeof($GLOBALS['fc_trees']);

	return $GLOBALS['fc_trees'];
}

function get_allowed_devices(string $sql_where = '', string $sql_order = 'description', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $device_id = 0, array $sql_params = []) : array {
	$GLOBALS['fc_device_calls'][] = $user_id;

	return $GLOBALS['fc_devices'];
}

function get_simple_device_perms(int $user) : bool {
	return $GLOBALS['fc_simple_perms'];
}

function get_simple_graph_perms(int $user_id) : bool {
	return true;
}

function get_tree_visible_branches(array $tree_ids, int $user_id) : array {
	return [];
}

function get_policies(int $user_id) : array {
	return [];
}

function get_total_row_data(int $user_id, string $sql, array $params, string $type) : int {
	return 0;
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true) : array {
	$GLOBALS['fc_queries'][] = $sql;
	$GLOBALS['fc_params'][]  = $params;

	return [];
}

function __(string $text) : string {
	return $text;
}

function array_rekey(array $rows, string $key, string $value_key) : array {
	$result = [];

	foreach ($rows as $row) {
		$result[$row[$key]] = $row[$value_key];
	}

	return $result;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');

$database = file_get_contents(dirname(__DIR__, 4) . '/lib/database.php');

foreach (['get_allowed_tree_content' => $source, 'get_allowed_branches' => $source, 'get_allowed_sites' => $source, 'db_in_params' => $database] as $function => $file) {
	if (preg_match('/^function ' . $function . '\(.*?^}\R/ms', $file, $matches) !== 1) {
		throw new \RuntimeException('Unable to extract ' . $function . '().');
	}

	eval('namespace AllowedTreeAndSiteFailClosedTest;' . $matches[0]);
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('fc_auth_method', 'fc_device_calls', 'fc_devices', 'fc_queries', 'fc_simple_perms', 'fc_trees');
});

beforeEach(function () : void {
	$GLOBALS['fc_trees']        = [];
	$GLOBALS['fc_devices']      = [];
	$GLOBALS['fc_simple_perms'] = true;
	$GLOBALS['fc_auth_method']  = 1;
	$GLOBALS['fc_queries']      = [];
	$GLOBALS['fc_params']       = [];
	$GLOBALS['fc_device_calls'] = [];
	$_SESSION[SESS_USER_ID]     = 5;
});

test('tree content is empty when the user has no permitted tree', function () : void {
	expect(get_allowed_tree_content(3))->toBe([])
		->and(get_allowed_tree_content(0))->toBe([])
		->and($GLOBALS['fc_queries'])->toBe([]);
});

test('tree content is empty for a tree outside the permitted set', function () : void {
	$GLOBALS['fc_trees'] = [['id' => 1, 'name' => 'Allowed']];

	expect(get_allowed_tree_content(3))->toBe([])
		->and($GLOBALS['fc_queries'])->toBe([]);
});

test('tree content for a permitted tree is limited to enabled permitted trees', function () : void {
	$GLOBALS['fc_trees'] = [['id' => 1, 'name' => 'Allowed']];

	get_allowed_tree_content(1);

	expect($GLOBALS['fc_queries'])->toHaveCount(1)
		->and($GLOBALS['fc_queries'][0])->toContain("gt.enabled = 'on'")
		->and($GLOBALS['fc_queries'][0])->toContain('gt.id IN (?)')
		->and($GLOBALS['fc_params'][0])->toBe([0, 1, 1]);
});

test('branches are empty and counted as zero without a permitted tree', function () : void {
	$total = 99;

	expect(get_allowed_branches('', 'name', '', $total, 5))->toBe([])
		->and($total)->toBe(0)
		->and($GLOBALS['fc_queries'])->toBe([]);
});

test('branches exclude every device when no permitted device is on a tree', function () : void {
	$GLOBALS['fc_trees']        = [['id' => 1, 'name' => 'Allowed']];
	$GLOBALS['fc_simple_perms'] = false;

	$total = 0;

	get_allowed_branches('', 'name', '', $total, 5);

	expect($GLOBALS['fc_device_calls'])->toBe([5])
		->and(end($GLOBALS['fc_queries']))->toContain('AND 1 = 0');
});

test('sites are empty without a session user when authentication is on', function () : void {
	unset($_SESSION[SESS_USER_ID]);

	expect(get_allowed_sites())->toBe([])
		->and($GLOBALS['fc_queries'])->toBe([]);
});

test('sites are limited to permitted devices under per-device permissions', function () : void {
	$GLOBALS['fc_simple_perms'] = false;

	expect(get_allowed_sites())->toBe([])
		->and($GLOBALS['fc_queries'])->toBe([]);

	$GLOBALS['fc_devices'] = [['id' => '4'], ['id' => 9]];

	$total = 0;

	get_allowed_sites('', 'name', '', $total, 0, 2);

	expect($GLOBALS['fc_device_calls'])->toBe([5, 5])
		->and($GLOBALS['fc_queries'][0])->toContain('s.id = ?')
		->and($GLOBALS['fc_queries'][0])->toContain('h.id IN (?, ?)')
		->and($GLOBALS['fc_params'][0])->toBe([2, 4, 9]);
});

test('sites honour an explicit user id instead of returning nothing', function () : void {
	$GLOBALS['fc_simple_perms'] = false;
	$GLOBALS['fc_devices']      = [['id' => 3]];

	$total = 0;

	get_allowed_sites('', 'name', '', $total, 12);

	expect($GLOBALS['fc_device_calls'])->toBe([12])
		->and($GLOBALS['fc_queries'])->toHaveCount(1);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
