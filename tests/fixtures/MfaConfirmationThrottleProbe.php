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
 * Runs the unchanged identity confirmation handler of auth_profile.php and
 * the Sign-in Throttling helpers of lib/auth.php against an in-memory count
 * store, with the request, the account record and the login provider
 * replaced by fakes, and prints how many confirmations reached the provider.
 */

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);

		exit;
	}

	$root = dirname(__DIR__, 2);

	require $root . '/include/global_constants.php';
	// Started before the source slices load, so a run for the changed-line gates credits them to the real files.
	require $root . '/tests/Helpers/RequestCoverage.php';
	require $root . '/tests/Helpers/SourceSlice.php';
	// The authenticator the Web Basic Authentication branch checks codes with.
	require $root . '/include/vendor/GoogleAuthenticator/FixedBitNotation.php';
	require $root . '/include/vendor/GoogleAuthenticator/GoogleAuthenticatorInterface.php';
	require $root . '/include/vendor/GoogleAuthenticator/GoogleAuthenticator.php';
	require $root . '/tests/Helpers/RateLimiter/Autoload.php';

	define('CACTI_PATH_URL', '/cacti/');

	$settings = ['auth_throttle_address_limit' => 200, 'auth_throttle_account_limit' => 10, 'auth_throttle_2fa_limit' => 20, 'auth_throttle_interval' => 600];
	$log      = [];
	$storage  = new \Cacti\RateLimiter\InMemoryStorage();

	final class MfaConfirmationRedirect extends \RuntimeException {
	}

	function read_config_option($name) {
		return $GLOBALS['settings'][$name] ?? '';
	}

	function cacti_log($message, $output = false, $environ = '', $level = 0) {
		$GLOBALS['log'][] = $environ . ' ' . $message;
	}

	function get_client_addr() {
		return $GLOBALS['client'] ?? '198.51.100.4';
	}

	function db_fetch_row_prepared($sql, $params = [], $log = true) {
		return str_contains($sql, 'information_schema') ? [] : $GLOBALS['account'];
	}

	function auth_throttle_storage() {
		return $GLOBALS['storage'];
	}

	function auth_checkclear_lockout($username, $realm) {
	}

	function auth_process_lockout_check($username, $realm) {
		return false;
	}

	function auth_process_lockout($username, $realm) {
		$GLOBALS['lockouts'][] = $username;
	}

	function get_basic_auth_username() {
		return $GLOBALS['account']['username'];
	}

	function sanitize_search_string($string) {
		return $string;
	}

	function __esc($message) {
		return $message;
	}

	function cacti_redirect($path, $params = []) {
		throw new MfaConfirmationRedirect($path);
	}

	foreach (['auth_log_failure', 'auth_log_value', 'auth_realm_token', 'auth_throttle_address', 'auth_throttle_account_key', 'auth_throttle_identity', 'auth_throttle_limiters', 'auth_throttle_unavailable', 'auth_throttle_attempt', 'auth_throttle_clear'] as $function) {
		cacti_fixture_source_function($root . '/lib/auth.php', $function, '');
	}
}

namespace Cacti\Auth {
	final class CountingCredentialProvider implements CredentialLoginProviderInterface {
		public int $checked = 0;

		public function getType() : int {
			return 0;
		}

		public function getId() : int {
			return 0;
		}

		public function getName() : string {
			return 'Local';
		}

		public function isEnabled() : bool {
			return true;
		}

		public function allowsAuthCookies() : bool {
			return true;
		}

		public function authenticate(string $username, string $password) : LoginResult {
			$this->checked++;

			return $password === 'correct' ? LoginResult::authenticated($username) : LoginResult::failure('bad', true);
		}

		public function getTemplateUserId() : int {
			return 0;
		}
	}

	function auth_profile_login_provider(int $realm) : ?LoginProviderInterface {
		return $GLOBALS['provider'];
	}

	function filter_has_var(int $type, string $name) : bool {
		return isset($_POST[$name]);
	}

	function filter_input(int $type, string $name, int $filter = FILTER_DEFAULT, array|int $options = 0) : mixed {
		return $_POST[$name] ?? null;
	}

	cacti_fixture_source_function($root . '/auth_profile.php', 'auth_profile_confirm_mfa_identity', __NAMESPACE__);

	/** Post one confirmation and report redirect, or the status the handler set. */
	$confirm = static function (array $post) : string {
		$_POST = $post;
		http_response_code(200);
		ob_start();

		try {
			auth_profile_confirm_mfa_identity();
		} catch (\MfaConfirmationRedirect $redirect) {
			return 'redirect';
		} finally {
			ob_end_clean();
		}

		return (string) http_response_code();
	};

	$_SESSION[SESS_USER_ID] = 21;
	$result                 = [];

	// A password realm: wrong passwords from one signed-in session.
	$GLOBALS['account']  = ['id' => 21, 'username' => 'alice', 'realm' => 0, 'enabled' => 'on', 'locked' => '', 'tfa_enabled' => '', 'tfa_secret' => ''];
	$GLOBALS['provider'] = new CountingCredentialProvider();
	$statuses            = [];

	for ($i = 0; $i < 30; $i++) {
		$statuses[] = $confirm(['confirmation_password' => 'wrong-' . $i]);
	}

	$result['password_statuses']       = array_count_values($statuses);
	$result['password_checked']        = $GLOBALS['provider']->checked;
	$result['correct_while_throttled'] = $confirm(['confirmation_password' => 'correct']);
	$result['checked_after_correct']   = $GLOBALS['provider']->checked;
	$result['throttle_log']            = count(array_filter($GLOBALS['log'], static fn ($line) => str_contains($line, 'throttled for')));

	// The limit follows the account to another client address.
	$GLOBALS['client']                 = '203.0.113.9';
	$result['correct_other_address']   = $confirm(['confirmation_password' => 'correct']);

	// A different account in a fresh window confirms at once, and that clears its count.
	$GLOBALS['storage']             = new \Cacti\RateLimiter\InMemoryStorage();
	$GLOBALS['account']['id']       = 22;
	$GLOBALS['account']['username'] = 'bob';
	$_SESSION[SESS_USER_ID]         = 22;
	$GLOBALS['provider']            = new CountingCredentialProvider();
	$statuses                       = [];

	for ($round = 0; $round < 3; $round++) {
		for ($i = 0; $i < 8; $i++) {
			$statuses[] = $confirm(['confirmation_password' => 'wrong-' . $i]);
		}

		$statuses[] = $confirm(['confirmation_password' => 'correct']);
	}

	$result['mistakes_then_success'] = array_count_values($statuses);

	// Cancelling is not an attempt.
	$GLOBALS['storage']  = new \Cacti\RateLimiter\InMemoryStorage();
	$GLOBALS['provider'] = new CountingCredentialProvider();

	for ($i = 0; $i < 30; $i++) {
		$confirm(['cancel_confirmation' => '1']);
	}

	$result['correct_after_cancels'] = $confirm(['confirmation_password' => 'correct']);

	// A Web Basic Authentication account with an enrolled authenticator: the
	// web server has already verified the name, so only a submitted code is a guess.
	$GLOBALS['settings']['auth_method'] = AUTH_METHOD_BASIC;
	$authenticator                      = new \Sonata\GoogleAuthenticator\GoogleAuthenticator();
	$secret                             = $authenticator->generateSecret();
	$GLOBALS['storage']                 = new \Cacti\RateLimiter\InMemoryStorage();
	$GLOBALS['provider']                = new BasicAuthLoginProvider();
	$GLOBALS['account']                 = ['id' => 31, 'username' => 'carol', 'realm' => 2, 'enabled' => 'on', 'locked' => '', 'tfa_enabled' => 'on', 'tfa_secret' => $secret];
	$_SESSION[SESS_USER_ID]             = 31;
	unset($_SESSION['sess_fresh_auth']);
	$GLOBALS['lockouts'] = [];
	$statuses            = [];

	for ($i = 0; $i < 15; $i++) {
		$statuses[] = $confirm(['confirmation_code' => 'wrong-' . $i]);
	}

	$result['basic_wrong_statuses']          = array_count_values($statuses);
	$result['basic_lockouts']                = count($GLOBALS['lockouts']);
	$result['basic_correct_while_throttled'] = $confirm(['confirmation_code' => $authenticator->getCode($secret)]);
	$result['basic_fresh_while_throttled']   = FreshAuthentication::isFresh(31);

	// A success clears the count, so mistakes between successes never add up to the limit.
	$GLOBALS['storage'] = new \Cacti\RateLimiter\InMemoryStorage();
	$statuses           = [];

	for ($round = 0; $round < 3; $round++) {
		for ($i = 0; $i < 8; $i++) {
			$statuses[] = $confirm(['confirmation_code' => 'wrong-' . $i]);
		}

		$statuses[] = $confirm(['confirmation_code' => $authenticator->getCode($secret)]);
	}

	$result['basic_mistakes_then_success'] = array_count_values($statuses);
	$result['basic_fresh_after_success']   = FreshAuthentication::isFresh(31);

	// No submitted code is no guess: it is neither counted nor refused.
	$GLOBALS['storage'] = new \Cacti\RateLimiter\InMemoryStorage();
	$statuses           = [];

	for ($i = 0; $i < 30; $i++) {
		$statuses[] = $confirm([]);
	}

	$result['basic_no_code_statuses']   = array_count_values($statuses);
	$result['basic_correct_after_none'] = $confirm(['confirmation_code' => $authenticator->getCode($secret)]);

	// An account without an authenticator has no code to guess either.
	$GLOBALS['storage']                = new \Cacti\RateLimiter\InMemoryStorage();
	$GLOBALS['account']['tfa_enabled'] = '';
	$statuses                          = [];

	for ($i = 0; $i < 30; $i++) {
		$statuses[] = $confirm(['confirmation_code' => 'wrong-' . $i]);
	}

	$result['basic_no_authenticator_statuses'] = array_count_values($statuses);

	print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
}
