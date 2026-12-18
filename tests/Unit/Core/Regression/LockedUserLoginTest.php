<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression #9265: a locked local user must get the sign-in form with the
 * locked message, not a redirect to the include-only auth_login.php.
 */

namespace LockedUserLoginTest;

const POLLER_VERBOSITY_DEBUG = 5;

function cacti_auth_transition($user_id, $reason = 'login') {
	return $GLOBALS['locked_login_transition'];
}

function cacti_session_destroy() {
	$GLOBALS['locked_login_calls'][]  = 'destroy';
	$GLOBALS['locked_session_active'] = false;
	unset($_SESSION['sess_user_id']);
}

/* as in lib/functions.php: with no active session there is no id to replace */
function cacti_session_regenerate() {
	if (empty($GLOBALS['locked_session_active'])) {
		return array();
	}

	$GLOBALS['locked_login_calls'][] = 'regenerate';

	return $_SESSION ?? array();
}

function cacti_session_start($regenerate = false) {
	if ($regenerate) {
		cacti_session_regenerate();
	}

	$GLOBALS['locked_session_active'] = true;
	$GLOBALS['locked_login_calls'][]  = 'start';
}

function __($text) {
	return $text;
}

function isset_request_var($name) {
	return false;
}

function read_config_option($name) {
	return '';
}

function get_guest_account() {
	return 0;
}

/**
 * The account in these tests has no pending forced password change.
 *
 * @param int $user_id The user signing in.
 *
 * @return bool Always false.
 */
function auth_password_change_pending($user_id) {
	return false;
}

function set_auth_cookie($user) {
	$GLOBALS['locked_login_calls'][] = 'cookie';
}

function db_execute_prepared($sql, $params = array()) {
	return true;
}

function db_table_exists($table) {
	return false;
}

function auth_apply_group_login_opts($user) {
	return $user;
}

function user_setting_exists($name, $user_id) {
	return false;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
}

function auth_login_redirect($opts) {
	$GLOBALS['locked_login_calls'][] = 'redirect';
}

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function locked_login_run($transition) {
	$GLOBALS['locked_login_transition'] = $transition;
	$GLOBALS['locked_login_calls']      = array();
	$GLOBALS['locked_session_active']   = true;

	$_SESSION['sess_user_id'] = 7;

	return \cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/auth_login.php',
		__NAMESPACE__,
		'~\t{4}(/\* enforce post-auth session/cookie transition hardening \*/.*?auth_login_redirect\([^\n]*\n\t{4}\})~s',
		array(
			'error'       => false,
			'error_msg'   => '',
			'auth_method' => 1,
			'user'        => array('id' => 7, 'must_change_password' => '', 'password_change' => '', 'login_opts' => 1),
			'username'    => 'locktest',
			'client_addr' => '192.0.2.10',
		)
	);
}

test('a locked user stays on the sign-in form with the locked message', function () {
	$result = locked_login_run(false);

	expect($result['error'])->toBeTrue();
	expect($result['error_msg'])->toBe('Access Denied! User account locked.');
	/* the sign-in form gets a new session id, not the one the locked user had */
	expect($GLOBALS['locked_login_calls'])->toBe(array('destroy', 'start', 'regenerate'));
	expect($_SESSION)->not->toHaveKey('sess_user_id');
});

test('an unlocked user is redirected after the transition', function () {
	$result = locked_login_run(true);

	expect($result['error'])->toBeFalse();
	expect($GLOBALS['locked_login_calls'])->toBe(array('redirect'));
});
