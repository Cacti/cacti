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
 * get_allowed_tree_content() sorts the items of a branch by the order its
 * caller gives, counts the items the user may see and returns the part of
 * them the limit asks for. The trees of the root keep their sequence.
 */

namespace TreeContentOrderLimitTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'get_allowed_tree_content', __NAMESPACE__);

function auth_valid_user(int $user_id) : bool {
	return true;
}

function read_config_option(string $name) : mixed {
	return $name == 'auth_method' ? 1 : '';
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function get_allowed_trees(bool $edit = false, bool $return_sql = false, string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0) : array {
	$total_rows = 1;

	return [['id' => 1, 'name' => 'Core']];
}

function is_device_allowed(int $device_id, int $user_id = 0) : bool {
	return !in_array($device_id, $GLOBALS['tree_content_denied'], true);
}

function is_tree_allowed(int $tree_id, int $user_id = 0) : bool {
	return true;
}

function is_tree_branch_empty(int $tree_id, int $parent = 0, array &$visited = [], int $user_id = 0) : bool {
	return false;
}

function db_fetch_assoc(string $sql, bool $log = true) : array {
	$GLOBALS['tree_content_sql'][] = (string) preg_replace('/\s+/', ' ', $sql);

	return $GLOBALS['tree_content_rows'];
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true) : array {
	return db_fetch_assoc($sql, $log);
}

function array_rekey(array $rows, string $key, string $value_key) : array {
	return array_column($rows, $value_key, $key);
}

beforeEach(function () : void {
	$GLOBALS['tree_content_sql']    = [];
	$GLOBALS['tree_content_denied'] = [5];
	$GLOBALS['tree_content_rows']   = [
		['tree_id' => 1, 'id' => 11, 'host_id' => 4, 'site_id' => 0],
		['tree_id' => 1, 'id' => 12, 'host_id' => 5, 'site_id' => 0],
		['tree_id' => 1, 'id' => 13, 'host_id' => 0, 'site_id' => 0],
		['tree_id' => 1, 'id' => 14, 'host_id' => 4, 'site_id' => 0],
	];
});

test('branch items are ordered, limited and counted by the items the user may see', function () : void {
	$total = 0;
	$items = get_allowed_tree_content(1, 0, '', 'gti.title', '1,2', $total, 9);

	expect($GLOBALS['tree_content_sql'][0])->toContain('ORDER BY gti.title')
		->not->toContain('ORDER BY gti.position')
		->and(array_column($items, 'id'))->toBe([13, 14])
		->and($total)->toBe(3);

	$items = get_allowed_tree_content(1, 0, '', '', '2', $total, 9);

	expect($GLOBALS['tree_content_sql'][1])->toContain('ORDER BY gti.position')
		->and(array_column($items, 'id'))->toBe([11, 13])
		->and($total)->toBe(3);
});

test('without a limit every visible item is returned', function () : void {
	$total = 0;
	$items = get_allowed_tree_content(1, 0, '', '', '', $total, 9);

	expect(array_column($items, 'id'))->toBe([11, 13, 14])
		->and($total)->toBe(3);

	$items = get_allowed_tree_content(1, 0, '', '', -1, $total, 9);

	expect(array_column($items, 'id'))->toBe([11, 13, 14]);
});

test('the trees of the root keep their sequence', function () : void {
	$total                        = 0;
	$GLOBALS['tree_content_rows'] = [['tree_id' => 1, 'id' => 0, 'host_id' => 0, 'site_id' => 0]];

	get_allowed_tree_content(0, 0, '', 'gti.title', '', $total, 9);

	expect($GLOBALS['tree_content_sql'][0])->toContain('ORDER BY gt.sequence')
		->not->toContain('gti.title');
});

test('known branch columns with a direction are accepted as the order', function (string $order, string $clause) : void {
	$total = 0;

	get_allowed_tree_content(1, 0, '', $order, '', $total, 9);

	expect($GLOBALS['tree_content_sql'][0])->toEndWith($clause);
})->with([
	'one column'           => ['gti.title', 'ORDER BY gti.title'],
	'lower case direction' => ['hostname desc', 'ORDER BY hostname DESC'],
	'two columns'          => ['sitename ASC, gti.position', 'ORDER BY sitename ASC, gti.position'],
]);

test('any other order falls back to the branch position', function (string $order) : void {
	$total = 0;
	$items = get_allowed_tree_content(1, 0, '', $order, '', $total, 9);

	expect($GLOBALS['tree_content_sql'][0])->toEndWith('ORDER BY gti.position')
		->and(array_column($items, 'id'))->toBe([11, 13, 14]);
})->with([
	'unknown column'    => ['gti.parent'],
	'unknown direction' => ['gti.title UP'],
	'expression'        => ['RAND()'],
	'subquery'          => ['(SELECT 1)'],
	'second statement'  => ['gti.title; DELETE FROM user_auth'],
	'comment'           => ['gti.title -- x'],
	'one bad column'    => ['gti.title, gti.parent'],
	'empty term'        => ['gti.title,'],
	'leading order by'  => ['ORDER BY gti.title'],
]);
