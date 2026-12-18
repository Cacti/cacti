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
 * When an administrator changes the permissions of their own account, the
 * permissions their session remembers are read again, the tree and graph
 * answers as well as the realms. Another user's change leaves the session
 * alone; that user's sessions notice the new reset_perms key.
 */

namespace ResetUserPermsCacheTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['reset_user_perms', 'auth_clear_session_caches'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	return true;
}

function kill_session_var(string $name) : void {
	unset($_SESSION[$name]);
}

const CACHES = [
	'sess_user_realms'           => [8 => true],
	'sess_tree_perms'            => [9 => true],
	'sess_simple_perms'          => [7 => true],
	'sess_simple_template_perms' => [7 => true],
	'sess_auth_names'            => ['plugin.php' => 101],
];

test('a change to the signed-in user forgets every permission the session remembers', function () : void {
	$_SESSION = ['sess_user_id' => 7] + CACHES;

	reset_user_perms(7);

	expect(array_intersect_key($_SESSION, CACHES))->toBe([])
		->and($_SESSION['sess_user_id'])->toBe(7);
});

test('a change to another user leaves the session alone', function () : void {
	$_SESSION = ['sess_user_id' => 8] + CACHES;

	reset_user_perms(7);

	expect($_SESSION)->toBe(['sess_user_id' => 8] + CACHES);
});

test('the permission key is checked for the signed-in user only', function () : void {
	// is_user_perms_valid() keeps one key per request and stores it in the session,
	// so it must only be asked about the session user
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');

	preg_match_all('/is_user_perms_valid\(([^)]*)\)/', $source, $calls);

	expect($calls[1])->toBe(['$_SESSION[\'sess_user_id\']', '$user_id']);
});
