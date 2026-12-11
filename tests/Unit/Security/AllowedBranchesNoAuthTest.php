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
 * With authentication off (auth_method 0), get_allowed_branches() builds its
 * UNION without any permission join. The branch query has no host table, so a
 * host condition there is an unknown column, and the device query must not
 * reference an undefined join.
 */

namespace AllowedBranchesNoAuthTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function auth_valid_user($user_id) {
	return true;
}

function read_config_option($name) {
	return 0;
}

function get_allowed_trees($a, $b, $c, $d, $e, &$rows, $user_id) {
	return array(1 => 'Tree');
}

function get_simple_device_perms($user_id) {
	return true;
}

function get_policies($user_id) {
	return array();
}

function db_fetch_assoc($sql, $log = true) {
	$GLOBALS['sql'][] = $sql;

	return array(array('id' => 10, 'name' => 'Branch: One'));
}

function get_total_row_data($user_id, $sql, $params, $type) {
	return 1;
}

function __($text) {
	return $text;
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/auth.php', 'get_allowed_branches', __NAMESPACE__);

/** Split the UNION into its branch and device SELECT arms. */
function union_arms(string $sql) : array {
	$arms = preg_split('/\)\s*UNION\s*\(/', $sql);

	return array(array_shift($arms), (string) array_shift($arms));
}

beforeEach(function () {
	$_SESSION['sess_user_id'] = 7;
	$GLOBALS['sql']           = array();

	set_error_handler(function ($no, $message) {
		throw new \ErrorException($message);
	});
});

afterEach(function () {
	restore_error_handler();
});

test('the branch query never references the host table it does not join', function (string $where) {
	$branches = get_allowed_branches($where);

	[$branch, $device] = union_arms($GLOBALS['sql'][0]);

	expect($branch)->not->toMatch('/h\./')
		->and($device)->toContain('INNER JOIN host AS h')
		->and($branches)->toBe(array(array('id' => 10, 'name' => 'Branch: One')));
})->with(array('no condition' => '', 'a tree condition' => 'gt.id=1'));

test('the device query keeps live devices only and a caller condition in both arms', function () {
	get_allowed_branches('gt.id=1');

	[$branch, $device] = union_arms($GLOBALS['sql'][0]);

	expect($device)->toContain("h.disabled=''")
		->and($device)->toContain("h.deleted = ''")
		->and($branch)->toContain('(gt.id=1)')
		->and($device)->toContain('(gt.id=1)');
});
