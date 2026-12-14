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
 * Runs the unchanged code that holds a user to a pending forced password
 * change, one scenario per process, and prints what it did:
 *
 *   request  the remember-me and change password block of include/auth.php,
 *            with auth_password_change_pending() reading a SQLite user_auth
 *   cookie   the remember-me cookie block of auth_login.php
 *   login    secpass_login_process() for a password below the forced rules
 *
 *   php ForcedPasswordChangeProbe.php '{"mode":"request",...}'
 */

namespace CactiForcedPasswordChangeProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('MESSAGE_LEVEL_INFO', 1);
define('MESSAGE_LEVEL_WARN', 2);
define('POLLER_VERBOSITY_DEBUG', 5);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array(
	'scenario' => $scenario,
	'location' => '',
	'cookie'   => false,
	'messages' => array(),
	'queries'  => array(),
);

/* user_auth rows the request scenarios read, in an in-memory database */
$GLOBALS['probe_db'] = new \PDO('sqlite::memory:');
$GLOBALS['probe_db']->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$GLOBALS['probe_db']->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, realm INTEGER, must_change_password TEXT, password_change TEXT)');

foreach ($scenario['users'] ?? array() as $row) {
	$GLOBALS['probe_db']->prepare('INSERT INTO user_auth (id, realm, must_change_password, password_change) VALUES (?, ?, ?, ?)')
		->execute(array($row['id'], $row['realm'], $row['must_change_password'], $row['password_change']));
}

/**
 * Translation stub returning the text with its arguments applied.
 *
 * @param string $text    The text to translate.
 * @param mixed  ...$args The arguments for the text.
 *
 * @return string The text.
 */
function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

/**
 * Returns the configured guest account of the scenario.
 *
 * @return int The guest account id, 0 when there is none.
 */
function get_guest_account() {
	return $GLOBALS['probe']['scenario']['guest'] ?? 0;
}

/**
 * Runs a single value query against the scenario's user_auth table.
 *
 * @param string $sql    The query.
 * @param array  $params The bound values.
 *
 * @return mixed The first column of the first row.
 */
function db_fetch_cell_prepared($sql, $params = array()) {
	$statement = $GLOBALS['probe_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchColumn();
}

/**
 * Returns the account the scenario's login looks up.
 *
 * @param string $sql    The query.
 * @param array  $params The bound values.
 *
 * @return array The scenario's account row.
 */
function db_fetch_row_prepared($sql, $params = array()) {
	return $GLOBALS['probe']['scenario']['user'] ?? array();
}

/**
 * Records a statement the login sent.
 *
 * @param string $sql    The statement.
 * @param array  $params The bound values.
 *
 * @return bool Always true.
 */
function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe']['queries'][] = preg_replace('/\s+/', ' ', trim($sql));

	return true;
}

/**
 * Reports whether the scenario's user_auth has the lastfail column.
 *
 * @param string $table  The table.
 * @param string $column The column.
 *
 * @return bool True unless the scenario says otherwise.
 */
function db_column_exists($table, $column) {
	return $GLOBALS['probe']['scenario']['lastfail'] ?? true;
}

/**
 * Returns the remember-me cookie's user for the scenario.
 *
 * @return int The user id, or 0 when there is no cookie.
 */
function check_auth_cookie() {
	return $GLOBALS['probe']['scenario']['cookie_user'] ?? 0;
}

/**
 * Allows the session transition.
 *
 * @param int    $user_id The user signing in.
 * @param string $source  The kind of sign in.
 *
 * @return bool Always true.
 */
function cacti_auth_transition($user_id, $source) {
	return true;
}

/**
 * Returns the referer unchanged, or the fallback when it is empty.
 *
 * @param string $url      The referer.
 * @param string $fallback The fallback page.
 *
 * @return string The page to return to.
 */
function validate_redirect_url($url, $fallback) {
	return $url == '' ? $fallback : $url;
}

/**
 * Records a redirect.
 *
 * @param string $header The header.
 *
 * @return void
 */
function header($header) {
	$GLOBALS['probe']['location'] = $header;
}

/**
 * Records that a remember-me cookie was issued.
 *
 * @param array $user The user signing in.
 *
 * @return void
 */
function set_auth_cookie($user) {
	$GLOBALS['probe']['cookie'] = true;
}

/**
 * Reports a remember me request from the sign in form.
 *
 * @param string $name The request variable.
 *
 * @return bool True for remember_me.
 */
function isset_request_var($name) {
	return $name == 'remember_me';
}

/**
 * Returns the scenario's password for the login form.
 *
 * @param string $name    The request variable.
 * @param string $default The default value.
 *
 * @return string The value.
 */
function get_nfilter_request_var($name, $default = '') {
	return $name == 'login_password' ? $GLOBALS['probe']['scenario']['password'] : $default;
}

/**
 * Returns the scenario's setting.
 *
 * @param string $name The setting.
 *
 * @return string The value, '' when unset.
 */
function read_config_option($name) {
	return $GLOBALS['probe']['scenario']['options'][$name] ?? '';
}

/**
 * Lockout stub, the account is never locked.
 *
 * @param string $username The account.
 * @param int    $realm    The realm.
 *
 * @return void
 */
function auth_checkclear_lockout($username, $realm) {
}

/**
 * Lockout stub, the account is never locked.
 *
 * @param string $username The account.
 * @param int    $realm    The realm.
 *
 * @return bool Always false.
 */
function auth_process_lockout_check($username, $realm) {
	return false;
}

/**
 * Records a failed login.
 *
 * @param string $username The account.
 * @param int    $realm    The realm.
 *
 * @return void
 */
function auth_process_lockout($username, $realm) {
	$GLOBALS['probe']['queries'][] = 'auth_process_lockout';
}

/**
 * Verifies the fixture's 'hash:<password>' hashes.
 *
 * @param string $password The password.
 * @param string $hash     The stored hash.
 *
 * @return bool True when they match.
 */
function compat_password_verify($password, $hash) {
	return $hash === 'hash:' . $password;
}

/**
 * Returns a hash no password matches.
 *
 * @return string The hash.
 */
function cacti_password_decoy_hash() {
	return 'decoy';
}

/**
 * Discards a log line.
 *
 * @param string $message The message.
 *
 * @return void
 */
function cacti_log($message) {
}

/**
 * Records a message raised for the user.
 *
 * @param string $id      The message id.
 * @param string $message The text.
 * @param int    $level   The level.
 *
 * @return void
 */
function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['probe']['messages'][] = array($id, $level);
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'is_page_ajax', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_password_change_pending', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_demand_password_change', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'secpass_check_pass', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'secpass_login_process', __NAMESPACE__);

ob_start();

register_shutdown_function(static function () : void {
	$body = (string) ob_get_clean();

	print json_encode(array(
		'body'     => $body,
		'code'     => http_response_code() ?: 200,
		'location' => $GLOBALS['probe']['location'],
		'session'  => $_SESSION,
		'cookie'   => $GLOBALS['probe']['cookie'],
		'messages' => $GLOBALS['probe']['messages'],
		'queries'  => $GLOBALS['probe']['queries'],
		'user'     => $GLOBALS['probe']['user'] ?? null,
		'error'    => $GLOBALS['error'] ?? false,
	));
});

$_SESSION = $scenario['session'] ?? array();

if (isset($scenario['ajax'])) {
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
	$_SERVER['HTTP_ACCEPT']           = $scenario['ajax'];
}

$GLOBALS['config'] = array('url_path' => '/cacti/');

$GLOBALS['error']     = false;
$GLOBALS['error_msg'] = '';

switch ($scenario['mode']) {
	case 'request':
		/* the unchanged remember-me and forced change block, which exits on a redirect */
		\cacti_fixture_source_block($root . '/include/auth.php', __NAMESPACE__,
			'/^(\tif \(\$auth_method != 2\) \{\n.*?^\t\}\n)/ms',
			array(
				'auth_method' => 1,
				'config'      => $GLOBALS['config'],
				'auth_json'   => $scenario['auth_json'] ?? null,
				'auth_text'   => $scenario['auth_text'] ?? null,
			));

		break;
	case 'cookie':
		/* the unchanged remember-me cookie block of a sign in that passed every check */
		\cacti_fixture_source_block($root . '/auth_login.php', __NAMESPACE__,
			'/^(\t{5}if \(\$auth_method != 2 && \$user\[\'id\'\] !== get_guest_account\(\).*?^\t{5}\}\n)/ms',
			array('auth_method' => 1, 'user' => $scenario['user']));

		break;
	case 'login':
		$GLOBALS['probe']['user'] = secpass_login_process('probe');

		break;
}
