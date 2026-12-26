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
 * Runs the unchanged remember-me and change password block of
 * include/auth.php for one scenario, with auth_password_change_pending()
 * reading a SQLite user_auth, and prints the redirect and the session.
 *
 * The scenario is a JSON object, or the name of one of the scenarios below,
 * which the coverage runner uses.
 */

namespace CactiForcedPasswordChangeProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root  = dirname(__DIR__, 3);
$named = [
	'restored'  => ['cookie_user' => 7, 'users' => [[7, 0, 'on', 'on']]],
	'withdrawn' => ['session' => ['sess_user_id' => 7, 'sess_change_password' => true], 'users' => [[7, 0, '', 'on']]],
	'json'      => ['auth_json' => true, 'cookie_user' => 7, 'users' => [[7, 0, 'on', 'on']]],
	'text'      => ['auth_text' => true, 'cookie_user' => 7, 'users' => [[7, 0, 'on', 'on']]],
	'ajax'      => ['ajax' => 'text/html', 'cookie_user' => 7, 'users' => [[7, 0, 'on', 'on']]],
	'ajax-json' => ['ajax' => 'application/json, text/javascript, */*; q=0.01', 'cookie_user' => 7, 'users' => [[7, 0, 'on', 'on']]],
	'blocked'   => ['blocked' => true, 'cookie_user' => 7, 'users' => [[7, 0, '', 'on']]],
	'guest'     => ['session' => ['sess_user_id' => 7], 'guest' => 7, 'users' => [[7, 0, 'on', 'on']]],
];
$argument = $argv[1] ?? '{}';
$scenario = $named[$argument] ?? json_decode($argument, true, 8, JSON_THROW_ON_ERROR);

\define('AUTH_METHOD_CACTI', 1);
\define('AUTH_METHOD_BASIC', 2);
\define('SESS_USER_ID', 'sess_user_id');
\define('SESS_USER_AGENT', 'sess_user_agent');
\define('SESS_CLIENT_ADDR', 'sess_client_addr');
\define('SESS_CHANGE_PASSWORD', 'sess_change_password');
\define('CACTI_PATH_URL', '/cacti/');

$GLOBALS['probe']    = $scenario;
$GLOBALS['location'] = '';
$GLOBALS['events']   = [];
$GLOBALS['probe_db'] = new \PDO('sqlite::memory:');
$GLOBALS['probe_db']->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, realm INTEGER, must_change_password TEXT, password_change TEXT)');

foreach ($scenario['users'] ?? [] as $row) {
	$GLOBALS['probe_db']->prepare('INSERT INTO user_auth VALUES (?, ?, ?, ?)')->execute($row);
}

$_SESSION = $scenario['session'] ?? [];
$warnings = [];

if (!isset($scenario['no_agent'])) {
	$_SERVER['HTTP_USER_AGENT'] = 'probe';
}

set_error_handler(static function (int $level, string $message) : bool {
	$GLOBALS['warnings'][] = $message;

	return true;
});

if (isset($scenario['ajax'])) {
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
	$_SERVER['HTTP_ACCEPT']           = $scenario['ajax'];
}

function __(string $text) : string {
	return $text;
}

function read_config_option(string $name) : string {
	return $name === 'auth_method' ? (string) ($GLOBALS['probe']['auth_method'] ?? 1) : '';
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_strtolower(string $value) : string {
	return strtolower($value);
}

function get_guest_account() : int {
	return $GLOBALS['probe']['guest'] ?? 0;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	$statement = $GLOBALS['probe_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetch(\PDO::FETCH_ASSOC) ?: [];
}

function check_auth_cookie() : int|false {
	return $GLOBALS['probe']['cookie_user'] ?? false;
}

function cacti_auth_transition(int $user_id, string $reason) : bool {
	$GLOBALS['events'][] = 'transition';

	return !isset($GLOBALS['probe']['blocked']);
}

function set_auth_cookie(array $user) : void {
	$GLOBALS['events'][] = 'rotate ' . $user['id'] . ',' . $user['realm'];
}

function clear_auth_cookie() : void {
	$GLOBALS['events'][] = 'clear';
}

function get_client_addr() : string {
	return '192.0.2.1';
}

function validate_redirect_url(string $url, string $fallback) : string {
	return $url === '' ? $fallback : $url;
}

function header(string $header) : void {
	$GLOBALS['location'] = $header;
}

require_once $root . '/lib/Auth/PasswordChangePolicy.php';
class_alias(\Cacti\Auth\PasswordChangePolicy::class, __NAMESPACE__ . '\PasswordChangePolicy');
\cacti_fixture_source_function($root . '/lib/functions.php', 'is_page_ajax', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_password_change_pending', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_refuse_request', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_demand_password_change', __NAMESPACE__);

ob_start();

// the block exits when it redirects, so the verdict is printed at shutdown
register_shutdown_function(static function () : void {
	$body = (string) ob_get_clean();

	print json_encode([
		'location' => $GLOBALS['location'],
		'user'     => $_SESSION[SESS_USER_ID] ?? null,
		'pending'  => isset($_SESSION[SESS_CHANGE_PASSWORD]),
		'body'     => $body,
		'code'     => http_response_code() ?: 200,
		'events'   => $GLOBALS['events'],
		'agent'    => $_SESSION[SESS_USER_AGENT] ?? null,
		'warnings' => $GLOBALS['warnings'],
	]);
});

\cacti_fixture_source_block($root . '/include/auth.php', __NAMESPACE__,
	'/^(if \(\$auth_method != AUTH_METHOD_BASIC\) \{\n.*?^\}\n)/ms', [
		'auth_method' => $scenario['auth_method'] ?? 1,
		'auth_json'   => $scenario['auth_json'] ?? null,
		'auth_text'   => $scenario['auth_text'] ?? null,
	]);
