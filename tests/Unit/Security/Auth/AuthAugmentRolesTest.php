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

namespace CactiTests\AuthAugmentRoles;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'auth_augment_roles', __NAMESPACE__);

/**
 * Returns the realm of a plugin file from the simulated plugin_realms table.
 *
 * @param string $sql    The statement.
 * @param array  $params The bound values; the first is the file name.
 *
 * @return int|false The realm, or false when the file is not registered.
 */
function db_fetch_cell_prepared(string $sql, array $params = []) : int|false {
	return $GLOBALS['augment_plugin_realms'][$params[0]] ?? false;
}

beforeEach(function () {
	global $user_auth_roles, $user_auth_realm_filenames;

	$user_auth_realm_filenames        = ['graph_view.php' => 7, 'devices.php' => 8];
	$user_auth_roles                  = ['viewer' => [1]];
	$GLOBALS['augment_plugin_realms'] = ['myplug.php' => 103];
	$_SESSION[SESS_AUTH_NAMES]        = [];
});

test('core pages add their realm to the role', function () {
	global $user_auth_roles;

	auth_augment_roles('viewer', ['graph_view.php', 'devices.php']);

	expect($user_auth_roles['viewer'])->toBe([1, 7, 8]);
});

test('a core realm already in the role is not added twice', function () {
	global $user_auth_roles;

	auth_augment_roles('viewer', ['graph_view.php', 'graph_view.php']);

	expect($user_auth_roles['viewer'])->toBe([1, 7]);
});

test('a plugin page adds its registered realm to the role', function () {
	global $user_auth_roles;

	auth_augment_roles('viewer', ['myplug.php', 'unknown.php']);

	expect($user_auth_roles['viewer'])->toBe([1, 103]);
});

test('a role that does not exist yet starts with the core realm', function () {
	global $user_auth_roles;

	auth_augment_roles('newcomer', ['devices.php']);

	expect($user_auth_roles['newcomer'])->toBe([8]);
});
