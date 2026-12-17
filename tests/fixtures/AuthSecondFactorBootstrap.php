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

namespace Sonata\GoogleAuthenticator {
	class GoogleAuthenticator {
		function checkCode($secret, $code) {
			$GLOBALS['token_checks']++;

			return $code === 'valid';
		}
	}
}
namespace {
	$root = dirname(__DIR__, 2);

	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
		exit;
	}
	require $root . '/include/global_constants.php';
	require $root . '/tests/Helpers/SourceSlice.php';
	require $root . '/tests/Helpers/FixtureCoverage.php';
	require $root . '/tests/Helpers/RateLimiter/Autoload.php';
	require_once $root . '/lib/Auth/SecondFactorPolicy.php';
	class_alias(\Cacti\Auth\SecondFactorPolicy::class, 'SecondFactorPolicy');
	$mode                      = $argv[1] ?? 'valid';
	// lifetime: the stored Token Lifetime; verified: the time kept in the session;
	// agent: the User-Agent header, or null when the client sends none
	$options                   = json_decode($argv[4] ?? '{}', true, 8, JSON_THROW_ON_ERROR) + ['lifetime' => 60, 'agent' => 'Fixture'];
	$warnings                  = [];
	$cookies_sent              = [];
	set_error_handler(static function (int $level, string $message) : bool {
		// the library's own deprecations on newer PHP versions are not the page's
		if ($level === E_WARNING) {
			$GLOBALS['warnings'][] = $message;
		}

		return true;
	});
	$_SERVER['REQUEST_METHOD'] = $mode === 'get' ? 'GET' : 'POST';
	$realm                     = str_starts_with($mode,'external') ? 2 : 0;
	$pdo                       = new PDO('sqlite:' . ($argv[2] ?? ':memory:'), null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
	$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth(id INTEGER PRIMARY KEY, username TEXT, realm INTEGER, tfa_enabled TEXT, tfa_secret TEXT, login_opts INTEGER, enabled TEXT, lastfail INTEGER, failed_attempts INTEGER, locked TEXT, password TEXT)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS user_log(username TEXT, user_id INTEGER, result INTEGER, ip TEXT, time TEXT)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth_group(id INTEGER PRIMARY KEY, enabled TEXT, login_opts INTEGER)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth_group_members(group_id INTEGER, user_id INTEGER)');

	// Inside the one-minute unlock window, but never equal to a fresh time().
	$lastfail_before = str_contains($mode,'expired') ? time() - 120 : time() - 30;

	$user_id  = (int) ($argv[3] ?? 1);
	$existing = $pdo->prepare('SELECT COUNT(*) FROM user_auth WHERE id = ?');
	$existing->execute([$user_id]);

	if ($mode !== 'missing' && !$existing->fetchColumn()) {
		$statement = $pdo->prepare('INSERT INTO user_auth VALUES (?,?,?,?,?,?,?,?,?,?,?)');
		$statement->execute([$user_id, 'fixture' . $user_id, $realm, $mode === 'group-tfa-off' ? '' : 'on', str_starts_with($mode, 'unenrolled') ? '' : 'fixture', 1, 'on', $lastfail_before, isset($argv[2]) ? 0 : 1, str_contains($mode,'locked') || str_contains($mode,'expired') ? 'on' : '', '']);
	}

	// An enabled User Group whose Login Option (3) differs from the user's own (1)
	if (str_starts_with($mode, 'group')) {
		$pdo->exec("INSERT INTO user_auth_group VALUES (1, 'on', 3)");
		$pdo->prepare('INSERT INTO user_auth_group_members VALUES (1, ?)')->execute([$user_id]);
	}
	$_SESSION                   = [SESS_USER_ID=>$user_id];
	$_COOKIE                    = [];
	unset($_SERVER['HTTP_USER_AGENT']);

	if ($options['agent'] !== null) {
		$_SERVER['HTTP_USER_AGENT'] = $options['agent'];
	}

	if (isset($options['verified'])) {
		$_SESSION[SESS_USER_2FA] = $options['verified'];
	}
	$token_checks               = 0;
	$logged                     = [];

	// A browser that already passed the second factor sends this cookie and no code.
	if (str_ends_with($mode, 'cookie')) {
		$cookie_time                       = $options['cookie_time'] ?? time();
		$_COOKIE[session_name() . '_otp']  = $cookie_time . ':' . hash_hmac('sha1', 'fixture' . $user_id . ':60:' . $cookie_time . ':' . $options['agent'], str_starts_with($mode, 'unenrolled') ? '' : 'fixture');
	}
	function csrf_check(bool $fatal = true) : bool {
		return $GLOBALS['mode'] !== 'tokenless';
	}
	cacti_fixture_source_function($root . '/include/csrf.php', 'csrf_require_post', '');
	cacti_fixture_source_function($root . '/lib/auth.php', 'auth_apply_group_login_opts', '');

	function db_fetch_row_prepared($sql, $params = []) {
		$s = $GLOBALS['pdo']->prepare($sql);
		$s->execute($params);

		return $s->fetch(PDO::FETCH_ASSOC);
	}
	function db_fetch_cell_prepared($sql, $params = []) {
		$s = $GLOBALS['pdo']->prepare($sql);
		$s->execute($params);

		return $s->fetchColumn();
	}
	function db_execute_prepared($sql, $params = []) {
		$s = $GLOBALS['pdo']->prepare(str_replace(['INSERT IGNORE', 'NOW()'], ['INSERT OR IGNORE', "datetime('now')"], $sql));

		return $s->execute($params);
	}
	function read_config_option($name) {
		return ['secpass_2fatime'=>$GLOBALS['options']['lifetime'], 'secpass_lockfailed'=>2, 'secpass_unlocktime'=>1, 'auth_throttle_address_limit'=>200, 'auth_throttle_account_limit'=>str_ends_with($GLOBALS['mode'],'throttled') ? 1 : 10, 'auth_throttle_2fa_limit'=>str_ends_with($GLOBALS['mode'],'throttled-anywhere') ? 1 : 20, 'auth_throttle_interval'=>600][$name] ?? '';
	}
	// Sign-in Throttling keeps its counts in this request only.
	function auth_throttle_storage() {
		return $GLOBALS['throttle_storage'] ??= new \Cacti\RateLimiter\InMemoryStorage();
	}
	function cacti_sizeof($value) {
		return is_array($value) ? count($value) : false;
	}
	function cacti_count($value) {
		return count($value);
	}
	function cacti_log($message, $output = false, $environ = '', $level = 0) {
		$GLOBALS['logged'][] = $message;
	}
	function get_client_addr() {
		return $GLOBALS['client'] ?? '127.0.0.1';
	}
	function __($text) {
		return $text;
	}
	function set_default_action() {
	}
	function gnrv($name, $default = '') {
		return $name === 'action' ? (str_ends_with($GLOBALS['mode'], 'cookie') || $GLOBALS['mode'] === 'visit' ? '' : 'login_2fa') : (str_contains($GLOBALS['mode'],'invalid') ? 'invalid' : 'valid');
	}
	function cacti_cookie_set(...$args) {
		$GLOBALS['cookies_sent'][] = $args;
	}
	function auth_login_redirect($options) {
		$GLOBALS['login_opts'] = $options;
	}

	/**
	 * Report every table as present, as on an installed system.
	 *
	 * @param string $table The table name.
	 *
	 * @return bool Always true.
	 */
	function db_table_exists($table) {
		return true;
	}
	function api_plugin_hook_function($name, $default = null) {
		return $default;
	}
	function get_selected_theme() {
		return 'modern';
	}
	function html_auth_header(...$args) {
		exit;
	}

	foreach (['auth_second_factor_expired', 'auth_checkclear_lockout', 'auth_process_lockout_check', 'auth_process_lockout', 'auth_log_failure', 'auth_log_value', 'auth_realm_token', 'auth_throttle_address', 'auth_throttle_account_key', 'auth_throttle_identity', 'auth_throttle_limiters', 'auth_throttle_unavailable', 'auth_throttle_attempt', 'auth_throttle_clear'] as $function) {
		cacti_fixture_source_function($root . '/lib/auth.php',$function,'');
	}

	// A throttled request arrives after an earlier attempt used up a count:
	// from this address, or for "-anywhere" from another address.
	if (str_contains($mode, 'throttled')) {
		$GLOBALS['client'] = str_ends_with($mode, 'anywhere') ? '203.0.113.50' : '127.0.0.1';
		auth_throttle_attempt('2fa', 'fixture' . $user_id, 'local', userId: $user_id);
		$GLOBALS['client'] = '127.0.0.1';
	}
	register_shutdown_function(static function () {
		$statement = $GLOBALS['pdo']->prepare('SELECT realm,failed_attempts,locked,lastfail FROM user_auth WHERE id = ?');
		$statement->execute([$GLOBALS['user_id']]);
		$user = $statement->fetch(PDO::FETCH_ASSOC);

		if (is_array($user)) {
			$user['lastfail_before'] = $GLOBALS['lastfail_before'];
		}
		print json_encode(['status'=>http_response_code() ?: 200, 'user'=>$user, 'token_checks'=>$GLOBALS['token_checks'], 'authenticated'=>!empty($_SESSION[SESS_USER_2FA]), 'message'=>$GLOBALS['message'] ?? '', 'enrollment'=>$GLOBALS['enrollment'] ?? null, 'login_opts'=>$GLOBALS['login_opts'] ?? null, 'logged'=>$GLOBALS['logged'], 'account_counted'=>auth_throttle_storage()->fetch('auth_2fa_account:127.0.0.1' . "\0" . 'id:' . $GLOBALS['user_id']) !== null, 'cookies'=>$GLOBALS['cookies_sent'], 'warnings'=>$GLOBALS['warnings'], 'user_log'=>$GLOBALS['pdo']->query('SELECT username, user_id, result FROM user_log')->fetchAll(PDO::FETCH_NUM), 'user_counted'=>auth_throttle_storage()->fetch('auth_2fa_user:id:' . $GLOBALS['user_id']) !== null],JSON_THROW_ON_ERROR) . "\n";
	});
}
