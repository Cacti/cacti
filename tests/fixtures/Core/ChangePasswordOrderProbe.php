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
 * Runs the unchanged 'changepassword' block of auth_changepassword.php for a
 * signed-in user whose password is 'Current-Passw0rd' and whose previous
 * password is 'Previous-Passw0rd', and prints the error it shows or the page
 * it redirects to.
 *
 *   php ChangePasswordOrderProbe.php '{"current_password":"...","password":"...","password_confirm":"..."}'
 */

namespace CactiChangePasswordOrderProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$GLOBALS['probe'] = array(
	'request'  => json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR),
	'location' => '',
	'revoked'  => array(),
);

\cacti_fixture_source_function($root . '/lib/auth.php', 'secpass_check_pass', __NAMESPACE__);

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}

function read_config_option($name) {
	return array('secpass_minlen' => '8', 'secpass_history' => '1')[$name] ?? '';
}

function compat_password_verify($password, $hash) {
	return 'hash:' . $password === $hash;
}

function compat_password_hash($password, $algo) {
	return 'hash:' . $password;
}

function secpass_check_history($id, $password) {
	return !in_array('hash:' . $password, array('hash:Current-Passw0rd', 'hash:Previous-Passw0rd'), true);
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('password' => 'hash:Current-Passw0rd', 'password_history' => 'hash:Previous-Passw0rd');
}

function db_execute_prepared($sql, $params = array()) {
	return true;
}

function db_check_password_length() {
}

function cacti_count($value) {
	return count($value);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function get_client_addr() {
	return '127.0.0.1';
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function raise_message($id) {
}

function auth_revoke_user_sessions($user_id) {
	$GLOBALS['probe']['revoked'][] = $user_id;
}

function header($header) {
	$GLOBALS['probe']['location'] = $header;
}

$_SESSION = array('sess_user_id' => 5);

register_shutdown_function(static function () : void {
	print json_encode(array(
		'error'    => strip_tags($GLOBALS['probe']['vars']['errorMessage'] ?? ''),
		'location' => $GLOBALS['probe']['location'],
		'revoked'  => $GLOBALS['probe']['revoked'],
	));
});

$GLOBALS['probe']['vars'] = \cacti_fixture_source_block(
	$root . '/auth_changepassword.php',
	__NAMESPACE__,
	'~^(switch \(\$action\) \{\ncase \'changepassword\':.*?^\})~ms',
	array(
		'action'       => 'changepassword',
		'user'         => array('id' => 5, 'username' => 'probe', 'password' => 'hash:Current-Passw0rd'),
		'bad_password' => false,
		'errorMessage' => '',
	)
);
