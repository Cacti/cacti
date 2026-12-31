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
 * Runs the unchanged auth_resetpassword.php or auth_changepassword.php for one
 * request, with the accounts in SQLite and the real POST guard, password
 * policy and password hashing, and prints what the page answered and stored.
 *
 * The scenario is a JSON object, or the name of one of the scenarios below,
 * which the coverage runner uses. Keys: page, method, token (false for a
 * request without a valid CSRF token), request, config, users (rows of
 * [id, username, password, password_history, email_address]), tfa_enabled,
 * session, form (print the form instead of ending before it).
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/include/vendor/autoload.php';
require $root . '/include/global_constants.php';
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/Sqlite.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

$named = [
	'reset-request'  => ['page' => 'auth_resetpassword.php', 'request' => ['action' => 'resetrequest', 'identity' => 'john.doe']],
	'reset-unknown'  => ['page' => 'auth_resetpassword.php', 'request' => ['action' => 'resetrequest', 'identity' => ['john.doe']]],
	'reset-reused'   => ['page' => 'auth_resetpassword.php', 'config' => ['secpass_history' => '3'], 'request' => ['action' => 'resetpassword', 'hash' => 'abc123', 'password' => 'used before', 'password_confirm' => 'used before']],
	'reset-empty'    => ['page' => 'auth_resetpassword.php', 'request' => ['action' => 'resetpassword', 'hash' => 'abc123', 'password' => '', 'password_confirm' => '']],
	'reset-save'     => ['page' => 'auth_resetpassword.php', 'request' => ['action' => 'resetpassword', 'hash' => 'abc123', 'password' => 'brand new', 'password_confirm' => 'brand new']],
	'reset-form'     => ['page' => 'auth_resetpassword.php', 'form' => true, 'method' => 'GET', 'request' => ['action' => 'formreset', 'hash' => 'abc123']],
	'identity-form'  => ['page' => 'auth_resetpassword.php', 'form' => true, 'method' => 'GET', 'request' => []],
	'change-save'    => ['page' => 'auth_changepassword.php', 'request' => ['action' => 'changepassword', 'current_password' => 'current one', 'password' => 'brand new', 'password_confirm' => 'brand new']],
	'change-refused' => ['page' => 'auth_changepassword.php', 'method' => 'GET', 'request' => ['action' => 'changepassword', 'current_password' => 'current one', 'password' => 'brand new', 'password_confirm' => 'brand new']],
	'change-2fa'     => ['page' => 'auth_changepassword.php', 'method' => 'GET', 'request' => [], 'tfa_enabled' => 'on'],
	'change-form'    => ['page' => 'auth_changepassword.php', 'form' => true, 'method' => 'GET', 'request' => []],
];
$argument = $argv[1] ?? 'reset-request';
$scenario = $named[$argument] ?? json_decode($argument, true, 16, JSON_THROW_ON_ERROR);

define('CACTI_PATH_URL', '/cacti/');
define('CACTI_VERSION', '1.3.0');

$_SERVER['REQUEST_METHOD']  = $scenario['method'] ?? 'POST';
$_SERVER['SCRIPT_NAME']     = '/cacti/' . $scenario['page'];
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 3) . '/' . $scenario['page'];
$_SESSION                   = $scenario['session'] ?? ($scenario['page'] === 'auth_changepassword.php' ? [SESS_USER_ID => 7] : []);

$request  = $scenario['request'] ?? [];
$log      = [];
$mails    = [];
$messages = [];
$warnings = [];
$logins   = [];

set_error_handler(static function (int $level, string $message) : bool {
	$GLOBALS['warnings'][] = $message;

	return true;
});

$pdo = cacti_test_sqlite_connection([PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
cacti_test_sqlite_create_function($pdo, 'NOW', static fn () : int => time(), 0);
$pdo->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, password TEXT, password_history TEXT, email_address TEXT, realm INTEGER DEFAULT 0,
	enabled TEXT DEFAULT 'on', tfa_enabled TEXT DEFAULT '', password_change TEXT DEFAULT 'on', must_change_password TEXT DEFAULT '', lastchange INTEGER DEFAULT -1)");
$pdo->exec('CREATE TABLE user_auth_reset_hashes (user_id INTEGER, hash TEXT, expiry INTEGER)');
$pdo->exec('CREATE TABLE user_auth_cache (user_id INTEGER)');
$pdo->exec('CREATE TABLE sessions (user_id INTEGER)');
$pdo->exec('CREATE TABLE user_log (username TEXT, user_id INTEGER DEFAULT 0, time INTEGER, result INTEGER, ip TEXT)');

// cost 4 keeps the probe quick; the stored cost does not change what the pages decide
$quick_hash = static fn (string $password) : string => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);

foreach ($scenario['users'] ?? [[7, 'john.doe', 'current one', ['used before'], 'john@example.org']] as [$id, $username, $password, $history, $email]) {
	$pdo->prepare('INSERT INTO user_auth (id, username, password, password_history, email_address) VALUES (?, ?, ?, ?, ?)')
		->execute([$id, $username, $password === '' ? '' : $quick_hash($password), implode('|', array_map($quick_hash, $history)), $email]);
}
$pdo->exec('INSERT INTO user_auth_reset_hashes VALUES (7, \'abc123\', ' . (time() + 600) . ')');
$pdo->prepare('UPDATE user_auth SET tfa_enabled = ?')->execute([$scenario['tfa_enabled'] ?? '']);
$password_before = $pdo->query('SELECT password FROM user_auth WHERE id = 7')->fetchColumn();

function probe_statement(string $sql, array $params) : PDOStatement {
	// the statements the pages send, in the dialect of SQLite
	$sql = str_replace(['INSERT IGNORE', 'FOR UPDATE'], ['INSERT OR IGNORE', ''], $sql);
	$sql = preg_replace('/date_add\(now\(\), interval \? minute\)/', '(NOW() + ? * 60)', $sql);

	$statement = $GLOBALS['pdo']->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return probe_statement($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return probe_statement($sql, $params)->fetchColumn();
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	probe_statement($sql, $params);

	return true;
}

function db_begin_transaction() : bool {
	return $GLOBALS['pdo']->beginTransaction();
}

function db_commit_transaction() : bool {
	return $GLOBALS['pdo']->commit();
}

function db_rollback_transaction() : bool {
	return $GLOBALS['pdo']->rollBack();
}

function db_check_password_length() : void {
}

function db_qstr(mixed $value) : string {
	return "'" . $value . "'";
}

function read_config_option(string $name) : string {
	$config = ($GLOBALS['scenario']['config'] ?? []) + ['secpass_minlen' => '0', 'secpass_history' => '0', 'secnotify_resetlink_timeout' => '10', 'base_url' => 'https://cacti.example.org', 'secpass_2fa_enabled' => 'on', 'secpass_2fatime' => '1440'];

	return $config[$name] ?? '';
}

function cacti_sizeof(mixed $value) : int|false {
	return is_array($value) ? count($value) : false;
}

function cacti_count(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_strtolower(string $value) : string {
	return strtolower($value);
}

function cacti_log(string $message, bool $output = false, string $environ = '', int $level = 0) : void {
	$GLOBALS['log'][] = $message;
}

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function __esc(string $text, mixed ...$args) : string {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES);
}

function htmle(mixed $value) : string {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function htmlerv(string $name) : string {
	return htmle(grv($name));
}

function isrv(string $name) : bool {
	return isset($GLOBALS['request'][$name]);
}

function gnrv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['request'][$name] ?? $default;
}

function grv(string $name, mixed $default = '') : mixed {
	return gnrv($name, $default);
}

function srv(string $name, mixed $value) : void {
	$GLOBALS['request'][$name] = $value;
}

// The real gfrv() ends the request with a validation error page.
function gfrv(string $name, int $filter = FILTER_VALIDATE_INT, array $options = []) : mixed {
	$value = gnrv($name);

	if ($value === '' || ($value = filter_var($value, $filter, $options)) !== false) {
		return $value;
	}

	$GLOBALS['validation_error'] = $name;

	exit;
}

function set_default_action(string $default = '') : void {
	$GLOBALS['request']['action'] ??= $default;
}

function get_client_addr() : string {
	return '192.0.2.1';
}

function get_guest_account() : int {
	return 0;
}

function validate_redirect_url(string $url, string $fallback = 'index.php') : string {
	return $url === '' ? $fallback : $url;
}

function generate_hash() : string {
	return 'freshhash';
}

function auth_throttle_attempt(string $action, string $account, string $realm, ?int $userId = null) : ?object {
	$GLOBALS['throttle_calls'][] = [$action, $account];

	return null;
}

function send_mail(mixed $to, mixed ...$rest) : string {
	$GLOBALS['mails'][] = $to;

	return '';
}

function raise_message(mixed $id, string $text = '', int $level = 0) : void {
	$GLOBALS['messages'][] = $id;
}

function kill_session_var(string $name) : void {
	unset($_SESSION[$name]);
}

function csrf_check(bool $fatal = true) : bool {
	return $GLOBALS['scenario']['token'] ?? true;
}

function api_plugin_hook_function(string $name, mixed $default = null) : mixed {
	return isset($GLOBALS['scenario']['form']) ? $default : OPER_MODE_RESKIN;
}

function get_selected_theme() : string {
	return 'modern';
}

function display_tooltip(string $text) : string {
	return '';
}

function html_auth_header(string ...$args) : void {
	print '<form><table>';
}

function html_auth_footer(string $section, string $error = '', string $html = '') : void {
	print '</table></form>';
}

require_once $root . '/lib/Auth/SecondFactorPolicy.php';
class_alias(\Cacti\Auth\SecondFactorPolicy::class, 'SecondFactorPolicy');

foreach (['include/csrf.php' => ['csrf_require_post'],
	'lib/auth.php'              => ['auth_reset_token_replace', 'secpass_check_pass', 'secpass_check_history', 'compat_password_verify', 'compat_password_hash', 'cacti_password_algorithm',
		'cacti_password_decoy_for', 'cacti_password_decoy_hash', 'cacti_password_fill_login_work', 'cacti_password_login_forms', 'cacti_password_matching_form', 'cacti_password_verify_login',
		'is_2fa_enabled', 'auth_second_factor_expired']] as $file => $functions) {
	foreach ($functions as $function) {
		cacti_fixture_source_function($root . '/' . $file, $function, '');
	}
}

// Tests of include/auth.php cover what the real function answers; here it
// matters only that the page stops and asks for the second factor.
function auth_demand_second_factor(bool $json, bool $text) : never {
	$GLOBALS['demanded'] = [$json, $text];

	exit;
}

ob_start();

// the pages exit on most paths, so the verdict is printed at shutdown
register_shutdown_function(static function () : void {
	$body  = (string) ob_get_clean();
	$pdo   = $GLOBALS['pdo'];
	$error = error_get_last();

	print json_encode([
		'status'           => http_response_code() ?: 200,
		'fatal'            => $error !== null && $error['type'] === E_ERROR ? $error['message'] : null,
		'validation_error' => $GLOBALS['validation_error'] ?? null,
		'action'           => $GLOBALS['action'] ?? null,
		'message'          => $GLOBALS['errorMessage'] ?? null,
		'return'           => $GLOBALS['return'] ?? null,
		'raised'           => $GLOBALS['messages'],
		'second_factor'    => $GLOBALS['demanded'] ?? null,
		'mails'            => $GLOBALS['mails'],
		'throttled'        => $GLOBALS['throttle_calls'] ?? [],
		'hashes'           => $pdo->query('SELECT hash FROM user_auth_reset_hashes')->fetchAll(PDO::FETCH_COLUMN),
		'changed'          => $pdo->query('SELECT password FROM user_auth WHERE id = 7')->fetchColumn() !== $GLOBALS['password_before'],
		'user_log'         => $pdo->query('SELECT username, user_id, result FROM user_log')->fetchAll(PDO::FETCH_NUM),
		'warnings'         => $GLOBALS['warnings'],
		'log'              => $GLOBALS['log'],
		'body'             => $body,
	], JSON_THROW_ON_ERROR);
});

$page   = $root . '/' . $scenario['page'];
$source = str_replace("require('./include/global.php');", '', (string) file_get_contents($page), $count);

if ($count !== 1) {
	throw new RuntimeException('Expected auth bootstrap missing');
}

$temporary = tempnam(sys_get_temp_dir(), 'cacti-password-page-');
file_put_contents($temporary, $source);
$cacti_fixture_source_map[$temporary] = realpath($page);

register_shutdown_function(static fn () : bool => unlink($temporary));

require $temporary;
