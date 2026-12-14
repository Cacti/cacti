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
 * Signing in replaces the user of a session that may already hold answers for
 * a guest or an earlier user. Every remembered permission has to go with it.
 */

namespace AuthTransitionPermissionCacheTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'cacti_auth_transition', __NAMESPACE__);

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['locked' => $GLOBALS['transition_locked'], 'enabled' => 'on'];
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_log(mixed ...$arguments) : void {
}

function kill_session_var(string $name) : void {
	unset($_SESSION[$name]);
}

test('a login forgets the permissions remembered for the earlier user', function () : void {
	$previous = $_SESSION ?? null;
	$caches   = ['sess_user_realms' => [8 => true], 'sess_tree_perms' => [9 => true]];

	$GLOBALS['transition_locked'] = '';
	$_SESSION                     = $caches;

	expect(cacti_auth_transition(5))->toBeTrue()
		->and(array_intersect_key($_SESSION, $caches))->toBe([]);

	// a refused switch keeps the earlier user, whose answers still apply
	$GLOBALS['transition_locked'] = 'on';
	$_SESSION                     = $caches;

	expect(cacti_auth_transition(5))->toBeFalse()
		->and($_SESSION)->toBe($caches);

	if ($previous === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $previous;
	}
});
