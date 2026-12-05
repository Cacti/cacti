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
 * The report branch lookup (reports_admin.php and reports_user.php,
 * action=ajax_get_branches) passes no SQL condition for tree_id=0. For a user
 * without simple device permissions, get_allowed_branches() then has to build
 * its device query without a dangling AND and keep every list an array.
 */

namespace ReportBranchTreeZeroTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function array_rekey($rows, $key, $value) {
	$out = array();

	foreach ($rows as $row) {
		$out[$row[$key]] = $row[$value];
	}

	return $out;
}

function auth_valid_user($user_id) {
	return true;
}

function read_config_option($name) {
	return 1;
}

function get_allowed_trees($a, $b, $c, $d, $e, &$rows, $user_id) {
	return $GLOBALS['trees'];
}

function get_simple_device_perms($user_id) {
	return false;
}

function get_policies($user_id) {
	return array();
}

function get_allowed_devices($where, $order, $limit, &$rows, $user_id) {
	return $GLOBALS['devices'];
}

function db_fetch_assoc($sql, $log = true) {
	$GLOBALS['sql'][] = $sql;

	if (str_contains($sql, 'SELECT DISTINCT h.id')) {
		// An empty condition left a dangling AND, which is invalid SQL and returns false.
		return preg_match('/AND\s*$/', trim($sql)) ? false : $GLOBALS['tree_hosts'];
	}

	return array(array('id' => 10, 'name' => 'Branch: One'));
}

function get_total_row_data($user_id, $sql, $params, $type) {
	return 1;
}

function __($text) {
	return $text;
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/auth.php', 'get_allowed_branches', __NAMESPACE__);

beforeEach(function () {
	$_SESSION['sess_user_id'] = 7;
	$GLOBALS['sql']        = array();
	$GLOBALS['trees']      = array(1 => 'Tree');
	$GLOBALS['devices']    = array(array('id' => 5, 'description' => 'Router'));
	$GLOBALS['tree_hosts'] = array(array('id' => 5, 'description' => 'Router'));
});

test('an empty condition builds a valid device query and lists the branches', function () {
	$branches = get_allowed_branches('');

	expect($GLOBALS['sql'][0])->toContain('WHERE gti.host_id > 0')
		->and(trim($GLOBALS['sql'][0]))->not->toMatch('/AND\s*$/')
		->and($branches)->toBe(array(array('id' => 10, 'name' => 'Branch: One')));
});

test('a user with no permitted device on any tree gets only the branch rows', function () {
	$GLOBALS['devices'] = array();

	$branches = get_allowed_branches('');

	expect($GLOBALS['sql'][1])->toContain('AND 1 = 0')
		->and($branches)->toBeArray();
});

test('a user with no allowed trees gets an empty list', function () {
	$GLOBALS['trees'] = array();

	expect(get_allowed_branches(''))->toBe(array());
});
