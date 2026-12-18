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
 * Runs auth_changepassword.php, unchanged from the account lookup to the end
 * of the 'changepassword' block, for a signed-in local account whose password
 * is 'Current-Passw0rd', and prints the messages raised, the page it goes to
 * and whether a new password was stored. The history checks of lib/auth.php
 * run unchanged.
 *
 *   php ChangePasswordDisabledProbe.php <enabled: on|''> <secpass_history>
 */

namespace CactiChangePasswordDisabledProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

foreach (['secpass_check_pass', 'secpass_check_history', 'compat_password_verify', 'compat_hash_equals'] as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

$GLOBALS['probe'] = array(
	'user'     => array(
		'id'               => 5,
		'username'         => 'probe',
		'realm'            => 0,
		'enabled'          => $argv[1],
		'password'         => password_hash('Current-Passw0rd', PASSWORD_DEFAULT),
		'password_history' => '-1',
		'password_change'  => 'on',
	),
	'history'  => $argv[2],
	'messages' => array(),
	'location' => '',
	'stored'   => false,
);

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function get_nfilter_request_var($name, $default = '') {
	return array(
		'current_password' => 'Current-Passw0rd',
		'password'         => 'Brand-New-Passw0rd',
		'password_confirm' => 'Brand-New-Passw0rd',
	)[$name] ?? $default;
}

function read_config_option($name) {
	return array('secpass_minlen' => '8', 'secpass_history' => $GLOBALS['probe']['history'])[$name] ?? '';
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_count($value) {
	return is_array($value) ? count($value) : 0;
}

function get_cacti_version() {
	return '1.2.32';
}

function get_guest_account() {
	return 0;
}

/* the account lookup reads any account, the history lookup only an enabled local one */
function db_fetch_row_prepared($sql, $params = array()) {
	$user = $GLOBALS['probe']['user'];

	if (strpos($sql, "enabled = 'on'") !== false && $user['enabled'] != 'on') {
		return array();
	}

	return $user;
}

function db_execute_prepared($sql, $params = array()) {
	if (strpos($sql, 'password = ?') !== false) {
		$GLOBALS['probe']['stored'] = true;
	}

	return true;
}

function db_check_password_length() {
}

function compat_password_hash($password, $algo) {
	return password_hash($password, $algo);
}

function get_client_addr() {
	return '127.0.0.1';
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function raise_message($id) {
	$GLOBALS['probe']['messages'][] = $id;
}

function clear_auth_cookie() {
}

function cacti_cookie_logout() {
}

function auth_revoke_user_sessions($user_id) {
}

function cacti_redirect($url) {
	$GLOBALS['probe']['location'] = $url;
}

function cacti_header($url) {
	$GLOBALS['probe']['location'] = $url;
}

function header($header) {
	$GLOBALS['probe']['location'] = $header;
}

$_SESSION = array('sess_user_id' => 5);

register_shutdown_function(static function () : void {
	print json_encode(array(
		'messages' => $GLOBALS['probe']['messages'],
		'location' => $GLOBALS['probe']['location'],
		'stored'   => $GLOBALS['probe']['stored'],
	));
});

\cacti_fixture_source_block(
	$root . '/auth_changepassword.php',
	__NAMESPACE__,
	'~^(\$user = db_fetch_row_prepared\(\'SELECT \*.*?^switch \(\$action\) \{\ncase \'changepassword\':.*?^\})~ms',
	array(
		'action' => 'changepassword',
		'return' => '/cacti/graph_view.php',
	)
);
