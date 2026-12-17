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
*/declare(strict_types = 1);

/*
 * auth_augment_roles() and auth_augment_roles_byname() let a plugin add its
 * realms to a role. The realm id is the plugin_realms row id plus 100, and a
 * found id is cached in the session so later calls skip the query.
 */

namespace Cacti\Tests\RoleAugmentation;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('SESS_AUTH_NAMES')) {
	define('SESS_AUTH_NAMES', 'sess_auth_names');
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['ra_queries'][] = [$sql, $params];

	return $GLOBALS['ra_realms'][$params[0]] ?? null;
}

foreach (['auth_augment_roles', 'auth_augment_roles_byname'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

beforeEach(function () : void {
	global $user_auth_roles, $user_auth_realm_filenames;

	$this->saved = [
		'roles'     => $user_auth_roles ?? null,
		'filenames' => $user_auth_realm_filenames ?? null,
		'session'   => $_SESSION ?? [],
	];

	$user_auth_roles            = ['Editor' => [3, 4]];
	$user_auth_realm_filenames  = [];
	$_SESSION                   = [];
	$GLOBALS['ra_queries']      = [];
	$GLOBALS['ra_realms']       = [];
});

afterEach(function () : void {
	global $user_auth_roles, $user_auth_realm_filenames;

	$user_auth_roles           = $this->saved['roles'];
	$user_auth_realm_filenames = $this->saved['filenames'];
	$_SESSION                  = $this->saved['session'];

	unset($GLOBALS['ra_queries'], $GLOBALS['ra_realms']);
});

describe('auth_augment_roles', function () : void {
	test('a plugin file adds its realm to the role and is remembered in the session', function () : void {
		global $user_auth_roles;

		$GLOBALS['ra_realms'] = ['plugin/page.php' => 107];

		auth_augment_roles('Editor', ['plugin/page.php']);

		expect($user_auth_roles['Editor'])->toBe([3, 4, 107])
			->and($_SESSION[SESS_AUTH_NAMES])->toBe(['plugin/page.php' => 107]);
	});

	test('the realm table is searched for the file as one entry of a comma list too', function () : void {
		$GLOBALS['ra_realms'] = ['page.php' => 105];

		auth_augment_roles('Editor', ['page.php']);

		[$sql, $params] = $GLOBALS['ra_queries'][0];

		expect($params)->toBe(['page.php', 'page.php,%', '%,page.php,%', '%,page.php']);
	});

	test('a realm remembered in the session is used without a query', function () : void {
		global $user_auth_roles;

		$_SESSION[SESS_AUTH_NAMES] = ['plugin/page.php' => 120];

		auth_augment_roles('Editor', ['plugin/page.php']);

		expect($user_auth_roles['Editor'])->toBe([3, 4, 120])
			->and($GLOBALS['ra_queries'])->toBe([]);
	});

	test('a file with no realm adds nothing and caches nothing', function () : void {
		global $user_auth_roles;

		auth_augment_roles('Editor', ['unknown.php']);

		expect($user_auth_roles['Editor'])->toBe([3, 4])
			->and($_SESSION)->toBe([]);
	});

	test('a realm already in the role is not added twice', function () : void {
		global $user_auth_roles;

		$GLOBALS['ra_realms'] = ['plugin/page.php' => 4];

		auth_augment_roles('Editor', ['plugin/page.php']);

		expect($user_auth_roles['Editor'])->toBe([3, 4]);
	});

	test('an unknown role is created with the realm', function () : void {
		global $user_auth_roles;

		$GLOBALS['ra_realms'] = ['plugin/page.php' => 130];

		auth_augment_roles('Reports', ['plugin/page.php']);

		expect($user_auth_roles['Reports'])->toBe([130]);
	});

	test('every file in the list is handled', function () : void {
		global $user_auth_roles;

		$GLOBALS['ra_realms'] = ['a.php' => 101, 'b.php' => 102];

		auth_augment_roles('Editor', ['a.php', 'missing.php', 'b.php']);

		expect($user_auth_roles['Editor'])->toBe([3, 4, 101, 102]);
	});
});

describe('auth_augment_roles_byname', function () : void {
	test('a realm found by its display name joins the role and is remembered', function () : void {
		global $user_auth_roles;

		$GLOBALS['ra_realms'] = ['View Thresholds' => 111];

		auth_augment_roles_byname('Editor', 'View Thresholds');

		expect($user_auth_roles['Editor'])->toBe([3, 4, 111])
			->and($_SESSION[SESS_AUTH_NAMES])->toBe(['View Thresholds' => 111]);
	});

	test('the session cache is used before the database', function () : void {
		global $user_auth_roles;

		$_SESSION[SESS_AUTH_NAMES] = ['View Thresholds' => 111];

		auth_augment_roles_byname('Editor', 'View Thresholds');

		expect($user_auth_roles['Editor'])->toBe([3, 4, 111])
			->and($GLOBALS['ra_queries'])->toBe([]);
	});

	test('an unknown name leaves the role alone', function () : void {
		global $user_auth_roles;

		auth_augment_roles_byname('Editor', 'No Such Realm');

		expect($user_auth_roles)->toBe(['Editor' => [3, 4]])
			->and($_SESSION)->toBe([]);
	});

	test('a role that does not exist yet is created', function () : void {
		global $user_auth_roles;

		$GLOBALS['ra_realms'] = ['View Thresholds' => 111];

		auth_augment_roles_byname('Alerts', 'View Thresholds');

		expect($user_auth_roles['Alerts'])->toBe([111]);
	});

	test('a realm already present is not repeated', function () : void {
		global $user_auth_roles;

		$GLOBALS['ra_realms'] = ['View Thresholds' => 3];

		auth_augment_roles_byname('Editor', 'View Thresholds');

		expect($user_auth_roles['Editor'])->toBe([3, 4]);
	});
});
