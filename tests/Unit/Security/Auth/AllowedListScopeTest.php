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
 * The site, branch and tree content listings accept a filter from the caller
 * and may be asked about a user other than the signed-in one. The filter must
 * not widen the listing past the permission conditions, and every permission
 * check must be made for the user the listing is for.
 */

namespace AllowedListScopeTest;

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['get_allowed_tree_content', 'get_allowed_branches', 'get_allowed_sites'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/database.php', 'db_in_params', __NAMESPACE__);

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
	return [['id' => 1, 'name' => 'Core']];
}

function get_allowed_devices(string $sql_where = '', string $sql_order = 'description', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $device_id = 0) : array {
	return [['id' => 4, 'description' => 'four']];
}

function get_simple_device_perms(int $user) : bool {
	return false;
}

function get_policies(int $user_id) : array {
	return [];
}

function get_total_row_data(int $user_id, string $sql, array $params, string $type) : int {
	return 0;
}

function is_device_allowed(int $device_id, int $user_id = 0) : bool {
	$GLOBALS['list_scope_checks'][] = ['device', $device_id, $user_id];

	return true;
}

function is_tree_allowed(int $tree_id, int $user_id = 0) : bool {
	$GLOBALS['list_scope_checks'][] = ['tree', $tree_id, $user_id];

	return true;
}

function get_tree_visible_branches(int|array $tree_id, int $user_id = 0) : array {
	$GLOBALS['list_scope_checks'][] = ['visible', $tree_id, $user_id];

	return in_array($user_id, [5, 9], true) ? [0 => true] : [];
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true) : array {
	$GLOBALS['list_scope_sql'][] = (string) preg_replace('/\s+/', ' ', bound_sql($sql, $params));

	return $GLOBALS['list_scope_rows'];
}

/**
 * Put the bound values back into a prepared statement, so an assertion can
 * read the statement the server would run.
 *
 * @param string $sql    The statement with ? placeholders.
 * @param array  $params The values bound to the placeholders, in order.
 *
 * @return string The statement with each placeholder replaced by its value.
 *
 * @throws \LogicException When the placeholders and values differ in number.
 */
function bound_sql(string $sql, array $params) : string {
	if (substr_count($sql, '?') !== count($params)) {
		throw new \LogicException(sprintf('%d placeholders but %d bound values in: %s', substr_count($sql, '?'), count($params), $sql));
	}

	return (string) preg_replace_callback('/\?/', function () use (&$params) : string {
		$value = array_shift($params);

		return is_int($value) || is_float($value) ? (string) $value : "'" . $value . "'";
	}, $sql);
}

function __(string $text) : string {
	return $text;
}

function array_rekey(array $rows, string $key, string $value_key) : array {
	return array_column($rows, $value_key, $key);
}

beforeEach(function () : void {
	$GLOBALS['list_scope_sql']    = [];
	$GLOBALS['list_scope_checks'] = [];
	$GLOBALS['list_scope_rows']   = [];
	$_SESSION[SESS_USER_ID]       = 5;
});

test('a site filter with alternatives stays inside the permission conditions', function () : void {
	$total = 0;

	get_allowed_sites('s.name = "a" OR s.name = "b"', 'name', '', $total, 0, 2);

	expect($GLOBALS['list_scope_sql'][0])->toContain('WHERE (s.name = "a" OR s.name = "b") AND s.id = 2 AND h.id IN (4)');
});

test('a branch filter with alternatives stays inside the tree device query', function () : void {
	$total = 0;

	get_allowed_branches('gt.id = 1 OR gt.id = 2', 'name', '', $total);

	expect($GLOBALS['list_scope_sql'][0])->toContain('WHERE gti.host_id > 0 AND (gt.id = 1 OR gt.id = 2)');
});

test('tree content is checked for the requested user', function () : void {
	$total                      = 0;
	$GLOBALS['list_scope_rows'] = [['tree_id' => 1, 'id' => 8, 'host_id' => 4, 'site_id' => 0]];

	get_allowed_tree_content(1, 0, '', '', '', $total, 9);

	$GLOBALS['list_scope_rows'] = [['tree_id' => 1, 'id' => 0, 'host_id' => 0, 'site_id' => 0]];

	get_allowed_tree_content(0, 0, '', '', '', $total, 9);

	expect($GLOBALS['list_scope_checks'])->toBe([['device', 4, 9], ['visible', 1, 9]]);

	$GLOBALS['list_scope_checks'] = [];
	get_allowed_tree_content(0, 0, '', '', '', $total, 5);
	expect($GLOBALS['list_scope_checks'])->toBe([['visible', 1, 5], ['tree', 1, 5]]);
});
