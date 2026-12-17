<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace AuthUserAccessQueryTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$GLOBALS['auth_access_results'] = [];
$GLOBALS['auth_access_queries'] = [];
$GLOBALS['auth_access_groups']  = [];
$GLOBALS['auth_guest_user']     = 0;

/**
 * Return the next deterministic query result.
 *
 * @param string $sql    Prepared SQL text
 * @param array  $params Bound parameters
 *
 * @return mixed Queued scalar result
 */
function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['auth_access_queries'][] = [$sql, $params];

	return array_shift($GLOBALS['auth_access_results']);
}

/**
 * Return the queued group view rights.
 *
 * @param string $sql    Prepared SQL text
 * @param array  $params Bound parameters
 *
 * @return array Group view right rows
 */
function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['auth_access_queries'][] = [$sql, $params];

	return $GLOBALS['auth_access_groups'];
}

/**
 * Return the configured guest account identifier.
 *
 * @param string $name Configuration option name
 *
 * @return int Guest account identifier
 */
function read_config_option(string $name) : int {
	return $GLOBALS['auth_guest_user'];
}

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');

if ($source === false) {
	throw new \RuntimeException('Unable to read lib/auth.php for the access query test.');
}

if (preg_match('/function auth_user_has_access\(.*?^}\R/ms', $source, $matches) !== 1) {
	throw new \RuntimeException('Unable to extract auth_user_has_access() for the access query test.');
}

$function = str_replace('function auth_user_has_access(', 'function auth_user_has_access_under_test(', $matches[0]);
eval('namespace AuthUserAccessQueryTest;' . $function);

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('auth_access_groups', 'auth_access_queries', 'auth_access_results', 'auth_guest_user');
});

beforeEach(function () {
	$GLOBALS['auth_access_results'] = [];
	$GLOBALS['auth_access_queries'] = [];
	$GLOBALS['auth_access_groups']  = [];
	$GLOBALS['auth_guest_user']     = 0;
});

function access_user(array $overrides = []) : array {
	return array_merge([
		'id'           => 42,
		'show_tree'    => '',
		'show_list'    => '',
		'show_preview' => '',
	], $overrides);
}

/**
 * Build a group view right row.
 *
 * @param string $tree    Tree view right
 * @param string $list    List view right
 * @param string $preview Preview view right
 *
 * @return array Group view right row
 */
function group_views(string $tree, string $list, string $preview) : array {
	return ['show_tree' => $tree, 'show_list' => $list, 'show_preview' => $preview];
}

test('direct realm access returns after one indexed existence query', function () {
	$GLOBALS['auth_access_results'] = [1];

	expect(auth_user_has_access_under_test(access_user()))->toBeTrue()
		->and($GLOBALS['auth_access_queries'])->toHaveCount(1)
		->and($GLOBALS['auth_access_queries'][0][0])->toContain('SELECT EXISTS(')
		->and($GLOBALS['auth_access_queries'][0][1])->toBe([42]);
});

test('an enabled group realm returns before the guest views are read', function () {
	$GLOBALS['auth_access_results'] = [0, 1];
	$GLOBALS['auth_guest_user']     = 1;

	expect(auth_user_has_access_under_test(access_user()))->toBeTrue()
		->and($GLOBALS['auth_access_queries'])->toHaveCount(2)
		->and($GLOBALS['auth_access_queries'][1][0])->toContain('INNER JOIN user_auth_group_realm AS uagr')
		->toContain("uag.enabled = 'on'")
		->and($GLOBALS['auth_access_queries'][1][1])->toBe([42]);
});

test('without a guest user, view rights are not read and grant nothing', function () {
	$GLOBALS['auth_access_results'] = [0, 0];
	$GLOBALS['auth_access_groups']  = [group_views('2', '2', '2')];

	expect(auth_user_has_access_under_test(access_user(['show_tree' => 'on'])))->toBeFalse()
		->and($GLOBALS['auth_access_queries'])->toHaveCount(2);
});

test('with a guest user, the view rights of enabled groups are read', function () {
	$GLOBALS['auth_access_results'] = [0, 0];
	$GLOBALS['auth_guest_user']     = 1;

	expect(auth_user_has_access_under_test(access_user()))->toBeFalse()
		->and($GLOBALS['auth_access_queries'])->toHaveCount(3)
		->and($GLOBALS['auth_access_queries'][2][0])->toContain('uag.show_tree, uag.show_list, uag.show_preview')
		->toContain("uag.enabled = 'on'")
		->and($GLOBALS['auth_access_queries'][2][1])->toBe([42]);
});

test('sign-in access follows realms and the guest view rights of enabled groups', function () {
	$result = \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthUserAccessProbe.php', [], true);

	expect($result['cases'])->toBe([
		'direct realm'                            => [true, []],
		'enabled group realm'                     => [true, []],
		'no guest user ignores view rights'       => [false, []],
		'account checkbox'                        => [true, []],
		'account checkbox with deferring group'   => [true, []],
		'group grants tree'                       => [true, []],
		'group grants list'                       => [true, []],
		'group grants preview'                    => [true, []],
		'legacy on value'                         => [true, []],
		'group defers'                            => [false, []],
		'group restricts'                         => [false, []],
		'restrict beats another group grant'      => [false, []],
		'restrict beats account checkbox'         => [false, []],
		'restrict on one view, grant another'     => [true, []],
		'failed group read uses account checkbox' => [true, []],
	]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
