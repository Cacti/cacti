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
 * Runs the unchanged sign-in or password reset page for one request with
 * the Cacti runtime replaced by fakes, and prints what the page decided.
 * Sign-in Throttling keeps its counts in memory for the request; a
 * "-throttled" mode uses up the account count before the page runs.
 *
 *   login-throttled | login-success | login-wrong | login-malformed | login-resolved
 *   | login-basic | login-provider-template | reset-throttled | reset-allowed
 *
 * login-resolved fills the count of failures already resolved to alice's
 * account before the page runs. login-provider-template signs in a directory
 * user who has no Cacti account yet, so one is created from the template.
 *       [client address] [password] [memory|database] [account name] [readonly]
 *
 * With "database" the counts live in the rate_limiter_state table of the
 * test database (see TestDatabase), so successive probes share them like
 * successive requests do, and the configured limits are Cacti's defaults.
 */

namespace Cacti\Auth {
	final class LocalAuthLoginProvider {
		public function authenticate(string $username, string $password) : object {
			$GLOBALS['credential_checks']++;

			return (object) ['success' => $password === 'secret', 'user' => $password === 'secret' ? $GLOBALS['account'] : []];
		}
	}

	final class BasicAuthLoginProvider {
		public function resolve(string $username) : object {
			return (object) ['user' => $GLOBALS['account']];
		}
	}
}

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
		exit;
	}

	$root = dirname(__DIR__, 2);

	require $root . '/include/global_constants.php';

	define('CACTI_PATH_URL', '/cacti/');
	require $root . '/tests/Helpers/SourceSlice.php';
	require $root . '/tests/Helpers/FixtureCoverage.php';
	require $root . '/tests/Helpers/RateLimiter/Autoload.php';

	$mode              = $argv[1] ?? 'login-throttled';
	$client            = $argv[2] ?? '192.0.2.10';
	$shared            = ($argv[4] ?? 'memory') === 'database';
	$page              = str_starts_with($mode, 'login') ? 'auth_login.php' : 'auth_resetpassword.php';
	$credential_checks = 0;
	$lookups           = 0;
	$redirected        = false;
	$log               = [];
	$account           = ['id' => 7, 'username' => 'alice', 'enabled' => 'on', 'must_change_password' => '', 'password_change' => '', 'login_opts' => 1];
	$providers         = str_contains($mode, 'provider') || str_contains($mode, 'dropdown');
	$request           = match ($mode) {
		'login-throttled', 'login-success', 'login-malformed', 'login-resolved', 'login-held-right', 'login-success-after-failures'                   => ['action' => 'login', 'login_password' => $argv[3] ?? 'secret', 'realm' => 0],
		'login-wrong', 'login-held-wrong'                                                                                                             => ['action' => 'login', 'login_password' => 'wrong', 'realm' => 0],
		'login-held-empty'                                                                                                                            => ['action' => 'login', 'login_password' => '', 'realm' => 0],
		'login-provider-wrong', 'login-held-provider-wrong', 'login-provider-alias'                                                                   => ['action' => 'login', 'login_password' => 'wrong', 'realm' => 1001],
		'login-provider-template'                                                                                                                     => ['action' => 'login', 'login_password' => 'secret', 'realm' => 1001],
		'login-dropdown-local'                                                                                                                        => ['action' => 'login', 'login_password' => 'wrong', 'realm' => 1],
		'login-dropdown-unknown'                                                                                                                      => ['action' => 'login', 'login_password' => 'secret', 'realm' => 2],
		'login-list-password', 'login-held-list-password'                                                                                             => ['action' => 'login', 'login_password' => ['secret'], 'realm' => 0],
		'login-dropdown-list-realm'                                                                                                                   => ['action' => 'login', 'login_password' => $argv[3] ?? 'secret', 'realm' => ['1001']],
		'login-basic'                                                                                                                                 => ['realm' => 0],
		default                                                                                                                                       => ['action' => 'resetrequest', 'identity' => 'alice'],
	};
	// alice's user_auth rows by realm: one local, one under Login Provider 1001.
	// The template mode has no directory row yet: the template creates it.
	$accounts                   = ['alice' => $mode === 'login-provider-template' ? [0 => 7] : [0 => 7, 1001 => 7]];
	$_SESSION                   = [];
	$_SERVER['REQUEST_METHOD']  = 'POST';
	$warnings                   = [];

	if (!in_array('no-agent', $argv, true)) {
		$_SERVER['HTTP_USER_AGENT'] = 'Probe';
	}

	set_error_handler(static function (int $level, string $message) : bool {
		if (str_contains($message, 'HTTP_USER_AGENT')) {
			$GLOBALS['warnings'][] = $message;
		}

		return false;
	});

	function read_config_option($name) {
		return [
			'auth_method'                 => match (true) {
				$GLOBALS['mode'] === 'login-basic' => AUTH_METHOD_BASIC,
				$GLOBALS['providers']              => AUTH_METHOD_PROVIDERS,
				default                            => AUTH_METHOD_CACTI,
			},
			'auth_throttle_address_limit' => 200,
			'auth_throttle_account_limit' => str_ends_with($GLOBALS['mode'], 'throttled') && !$GLOBALS['shared'] ? 1 : 10,
			'auth_throttle_interval'      => 600,
		][$name] ?? '';
	}
	function auth_throttle_storage() {
		if ($GLOBALS['shared']) {
			require_once dirname(__DIR__) . '/Helpers/RateLimiter/TestDatabase.php';

			if (!isset($GLOBALS['throttle_storage'])) {
				$connection = \Cacti\Tests\Helpers\RateLimiter\TestDatabase::connect();

				// "readonly" simulates a database that refuses writes, as during a failover.
				if (($GLOBALS['argv'][6] ?? '') === 'readonly') {
					$connection->exec('SET SESSION TRANSACTION READ ONLY');
				}

				$GLOBALS['throttle_storage'] = new \Cacti\RateLimiter\DatabaseStorage($connection, \Cacti\Tests\Helpers\RateLimiter\TestDatabase::SECRET);
			}

			return $GLOBALS['throttle_storage'];
		}

		return $GLOBALS['throttle_storage'] ??= new \Cacti\RateLimiter\InMemoryStorage();
	}
	function cacti_log($message, $output = false, $environ = '', $level = 0) {
		if ($level === 0) {
			$GLOBALS['log'][] = $message;
		}
	}
	function get_client_addr() {
		return $GLOBALS['client'];
	}
	function __($text, ...$args) {
		return $text;
	}
	function __esc($text, ...$args) {
		return $text;
	}
	function set_default_action($default = '') {
	}
	function gnrv($name, $default = '') {
		return $GLOBALS['request'][$name] ?? $default;
	}
	function srv($name, $value) {
		$GLOBALS['request'][$name] = $value;
	}
	function grv($name, $default = '') {
		return gnrv($name, $default);
	}
	function gfrv($name, $filter = 0, $options = []) {
		return filter_var(gnrv($name), $filter, $options);
	}
	function isrv($name) {
		return false;
	}
	function auth_get_username() {
		return $GLOBALS['argv'][5] ?? ($GLOBALS['mode'] === 'login-malformed' ? ' alice' : 'alice');
	}
	function get_basic_auth_username() {
		return 'alice';
	}
	function cacti_sizeof($value) {
		return is_array($value) ? count($value) : 0;
	}
	function get_template_account($username = '') {
		return $GLOBALS['mode'] === 'login-provider-template' ? 5 : 0;
	}
	// The account created from the template for a first-time directory user.
	function auth_login_create_user_from_template($username, $realm) {
		$GLOBALS['template_created'] = [$username, $realm];

		return ['id' => 8] + $GLOBALS['account'];
	}
	// A guest account is configured; a throttled attempt must not fall back to it.
	function get_guest_account() {
		return 9;
	}
	function db_execute_prepared($sql, $params = []) {
		return true;
	}
	// Counts account lookups only; the throttling collation query is not one.
	function db_fetch_row_prepared($sql, $params = [], $log = true) {
		if (str_contains($sql, 'FROM user_auth')) {
			$GLOBALS['lookups']++;
		}

		return [];
	}
	// Account ids by name and realm; any spelling of alice resolves to her rows.
	function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true) {
		if (!str_contains($sql, 'FROM user_auth')) {
			return 0;
		}

		// The local row keeps a bcrypt hash of cost 11; the directory row keeps none.
		if (str_contains($sql, 'password FROM user_auth')) {
			$GLOBALS['stored_hash_query'] = $sql;

			return ($params[1] ?? -1) === 0 ? '$2y$11$abcdefghijklmnopqrstuu5Sc0tNl0VnNnGh8i7ALf0tKa5U/2KKe' : '';
		}

		return $GLOBALS['accounts']['alice'][$params[1] ?? -1] ?? false;
	}
	function get_auth_realms($login = false) {
		return [0 => ['name' => 'Local'], 1001 => ['name' => 'Directory']];
	}
	// The provider signs "alice" in as another account (an alias such as a UPN).
	// In the template mode the directory accepts her, but Cacti has no account.
	function login_providers_login_process($username) {
		$GLOBALS['credential_checks']++;

		if ($GLOBALS['mode'] === 'login-provider-template') {
			$GLOBALS['realm'] = 1001;
		}

		return $GLOBALS['mode'] === 'login-provider-alias' ? ['id' => 8] + $GLOBALS['account'] : [];
	}
	function compat_password_verify($password, $hash) {
		$GLOBALS['hash_checks'][] = $hash;

		return false;
	}
	function cacti_password_login_forms($password) {
		return [$password];
	}
	// The work a withheld attempt adds is measured in Core/LoginWorkMatrix.php.
	function cacti_password_fill_login_work($password, $hash) {
	}
	function db_qstr($value) {
		return "'" . $value . "'";
	}
	function auth_user_has_access($user) {
		return true;
	}
	function cacti_auth_transition($id, $transition) {
		return true;
	}
	function auth_realm_allows_cookies($realm) {
		return false;
	}
	function auth_apply_group_login_opts($user) {
		return $user;
	}
	function user_setting_exists($name, $user) {
		return false;
	}
	function auth_login_redirect($options) {
		$GLOBALS['redirected'] = true;

		exit;
	}
	function api_plugin_hook_function($name, $default = null) {
		return OPER_MODE_RESKIN;
	}

	function csrf_check($fatal = true) {
		return true;
	}

	cacti_fixture_source_function($root . '/include/csrf.php', 'csrf_require_post', '');

	foreach (['auth_log_failure', 'auth_log_value', 'auth_realm_token', 'auth_throttle_address', 'auth_throttle_account_key', 'auth_username_well_formed', 'auth_throttle_identity', 'auth_throttle_limiters', 'auth_throttle_unavailable', 'auth_throttle_attempt', 'auth_throttle_clear', 'auth_login_realm', 'auth_login_record_failure', 'auth_login_withhold', 'auth_throttle_resolved_limiter', 'auth_throttle_resolved_charge', 'auth_throttle_resolved_clear', 'cacti_password_algorithm', 'cacti_password_decoy_for', 'cacti_password_decoy_hash'] as $function) {
		cacti_fixture_source_function($root . '/lib/auth.php', $function, '');
	}

	// Earlier failures from this address filled alice's account count.
	if (in_array($mode, ['login-resolved', 'login-held-right', 'login-held-wrong', 'login-held-empty', 'login-held-list-password', 'login-held-provider-wrong', 'login-success-after-failures'], true)) {
		for ($failure = $mode === 'login-success-after-failures' ? 8 : 1; $failure <= 10; $failure++) {
			auth_throttle_resolved_charge('login', 'alice', 0);
		}
	}

	// Failures counted against both accounts from this address.
	if ($mode === 'login-provider-alias') {
		for ($failure = 1; $failure <= 3; $failure++) {
			auth_throttle_resolved_charge('login', 'alice', 1001);
			auth_throttle_resolved_limiter('login', 8, auth_throttle_storage())->attempt();
		}
	}

	// Earlier failures from this address under the typed name, and against
	// the account id that the template will hand out.
	if ($mode === 'login-provider-template') {
		for ($failure = 1; $failure <= 3; $failure++) {
			auth_throttle_attempt('login', 'alice', 'domain');
			auth_throttle_resolved_limiter('login', 8, auth_throttle_storage())->attempt();
		}

		$log = [];
	}

	if (str_ends_with($mode, 'throttled') && !$shared) {
		auth_throttle_attempt($page === 'auth_login.php' ? 'login' : 'reset', 'alice', 'local');
		$log = [];
	}

	register_shutdown_function(static function () use ($page) : void {
		$action = $page === 'auth_login.php' ? 'login' : 'reset';

		try {
			$counted  = auth_throttle_storage()->fetch('auth_' . $action . '_account:' . auth_throttle_address($GLOBALS['client']) . "\0" . auth_throttle_identity('alice', 'local')) !== null;
			$named    = auth_throttle_storage()->fetch('auth_' . $action . '_account:' . auth_throttle_address($GLOBALS['client']) . "\0" . auth_throttle_identity('alice', 'domain')) !== null;
			$resolved = auth_throttle_storage()->fetch('auth_login_resolved:' . auth_throttle_address($GLOBALS['client']) . "\0id:7")?->toArray()['counts'];
			$signedIn = auth_throttle_storage()->fetch('auth_login_resolved:' . auth_throttle_address($GLOBALS['client']) . "\0id:8")?->toArray()['counts'];
		} catch (\Cacti\RateLimiter\Exception\StorageException) {
			$counted  = null;
			$named    = null;
			$resolved = null;
			$signedIn = null;
		}

		print json_encode([
			'error'                  => $GLOBALS['error'] ?? null,
			'error_msg'              => $GLOBALS['error_msg'] ?? null,
			'message'                => $GLOBALS['errorMessage'] ?? null,
			'credential_checks'      => $GLOBALS['credential_checks'],
			'lookups'                => $GLOBALS['lookups'],
			'hash_checks'            => $GLOBALS['hash_checks'] ?? [],
			'stored_hash_query'      => $GLOBALS['stored_hash_query'] ?? '',
			'resolved_counted'       => $resolved,
			'signed_in_counted'      => $signedIn,
			'redirected'             => $GLOBALS['redirected'],
			'warnings'               => $GLOBALS['warnings'],
			'session_user'           => $_SESSION[SESS_USER_ID] ?? null,
			'account_counted'        => $counted,
			'directory_name_counted' => $named,
			'template_created'       => $GLOBALS['template_created'] ?? null,
			'log'                    => $GLOBALS['log'],
		], JSON_THROW_ON_ERROR) . "\n";
	});

	$source = (string) file_get_contents($root . '/' . $page);
	$source = $page === 'auth_login.php'
		? str_replace("require_once(__DIR__ . '/lib/ldap.php');", '', $source, $count)
		: str_replace("require('./include/global.php');", '', $source, $count);

	if ($count !== 1) {
		throw new RuntimeException('The page bootstrap line moved.');
	}

	$temporary = tempnam(sys_get_temp_dir(), 'cacti-throttle-page-');
	file_put_contents($temporary, $source);
	register_shutdown_function(static function () use ($temporary) : void {
		unlink($temporary);
	});
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($root . '/' . $page);

	require $temporary;
}
