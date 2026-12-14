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
 * Runs the unchanged api_auth_logout_everywhere() from auth_profile.php, with
 * auth_revoke_user_sessions() from lib/auth.php, in its own process and
 * prints the statements it sends to the database.
 */

namespace CactiLogoutEverywhereFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
$root = dirname(__DIR__, 3);

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['queries'][] = array(preg_replace('/\s+/', ' ', $sql), $params);

	return true;
}

function session_id() {
	return 'current-session-id';
}

function microtime($as_float = false) {
	return 1700000000.5;
}

function reset_user_perms($user_id) {
	$GLOBALS['queries'][] = array('reset_user_perms', array($user_id));
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 'new-perms-key';
}

function get_guest_account() {
	return $GLOBALS['guest_account'];
}

\cacti_fixture_source_function($root . '/lib/user_setting_validation.php', 'cacti_user_is_guest_account', __NAMESPACE__);
\cacti_fixture_source_function($root . '/auth_profile.php', 'api_auth_logout_everywhere', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_revoke_user_sessions', __NAMESPACE__);

function logout_everywhere($user_id, $guest_account = 0) {
	$GLOBALS['guest_account'] = $guest_account;
	$_SESSION           = array('sess_user_id' => $user_id);
	$GLOBALS['queries'] = array();

	api_auth_logout_everywhere();

	return array('queries' => $GLOBALS['queries'], 'session' => $_SESSION);
}

print json_encode(logout_everywhere(...json_decode($argv[1], true)), JSON_THROW_ON_ERROR);
