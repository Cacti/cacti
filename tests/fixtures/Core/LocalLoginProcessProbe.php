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
 * Runs the unchanged secpass_login_process() from lib/auth.php for a local
 * account whose password is 'Passw0rd!' and prints the statements it sent,
 * the messages it raised, any redirect and the account it returned.
 *
 *   php LocalLoginProcessProbe.php '{"password":"...","user":{...},"options":{...}}'
 */

namespace CactiLocalLoginProcessProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('MESSAGE_LEVEL_INFO', 1);
define('MESSAGE_LEVEL_WARN', 2);
define('POLLER_VERBOSITY_DEBUG', 5);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array(
	'scenario' => $scenario,
	'queries'  => array(),
	'messages' => array(),
	'location' => '',
	'user'     => null,
);

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'secpass_check_pass', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'secpass_login_process', __NAMESPACE__);

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function get_nfilter_request_var($name, $default = '') {
	return $name == 'login_password' ? $GLOBALS['probe']['scenario']['password'] : $default;
}

function read_config_option($name) {
	return $GLOBALS['probe']['scenario']['options'][$name] ?? '';
}

function auth_checkclear_lockout($username, $realm) {
}

function auth_process_lockout_check($username, $realm) {
	return false;
}

function auth_process_lockout($username, $realm) {
	$GLOBALS['probe']['queries'][] = 'auth_process_lockout';
}

function db_column_exists($table, $column) {
	return true;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return $GLOBALS['probe']['scenario']['user'];
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe']['queries'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return true;
}

function compat_password_verify($password, $hash) {
	return $hash === 'hash:' . $password;
}

function cacti_password_decoy_hash() {
	return 'decoy';
}

function cacti_log($message) {
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['probe']['messages'][] = array($id, $level);
}

function header($header) {
	$GLOBALS['probe']['location'] = $header;
}

register_shutdown_function(static function () : void {
	print json_encode(array(
		'queries'  => $GLOBALS['probe']['queries'],
		'messages' => $GLOBALS['probe']['messages'],
		'location' => $GLOBALS['probe']['location'],
		'user'     => $GLOBALS['probe']['user'],
	));
});

$GLOBALS['error']     = false;
$GLOBALS['error_msg'] = '';

$GLOBALS['probe']['user'] = secpass_login_process('probe');
