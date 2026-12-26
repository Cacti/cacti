<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/client_address.php');
require_once(__DIR__ . '/ldap.php');

include(__DIR__ . '/../include/vendor/GoogleAuthenticator/FixedBitNotation.php');
include(__DIR__ . '/../include/vendor/GoogleAuthenticator/GoogleAuthenticatorInterface.php');
include(__DIR__ . '/../include/vendor/GoogleAuthenticator/GoogleAuthenticator.php');
include(__DIR__ . '/../include/vendor/GoogleAuthenticator/GoogleQrUrl.php');
include(__DIR__ . '/../include/vendor/GoogleAuthenticator/RuntimeException.php');

use Cacti\Auth\CredentialLoginProviderInterface;
use Cacti\Auth\LoginProviderFactory;
use Cacti\Auth\PasswordChangePolicy;
use Cacti\Auth\SecondFactorPolicy;
use phpseclib3\Crypt\RSA;

if (!defined('CACTI_SECRET_CIPHER')) {
	define('CACTI_SECRET_CIPHER', 'aes-256-gcm');
}

if (!defined('CACTI_SECRET_TAG_LENGTH')) {
	define('CACTI_SECRET_TAG_LENGTH', 16);
}

/**
 * Clears a users security token
 */
function clear_auth_cookie() : void {
	if (isset($_COOKIE['cacti_remembers']) && read_config_option('auth_cache_enabled') == 'on') {
		if (!is_string($_COOKIE['cacti_remembers'])) {
			cacti_cookie_session_logout();

			return;
		}

		$parts = explode(',', $_COOKIE['cacti_remembers']);

		if (cacti_sizeof($parts) == 2) {
			$user_id  = $parts[0];
			$realm_id = -1;
			$token    = $parts[1];
		} elseif (cacti_sizeof($parts) == 3) {
			$user_id  = $parts[0];
			$realm_id = $parts[1];
			$token    = $parts[2];
		} else {
			cacti_cookie_session_logout();

			return;
		}

		// Legacy support which leaked usernames
		if (!is_numeric($user_id)) {
			$user_id = db_fetch_cell_prepared('SELECT id
				FROM user_auth
				WHERE username = ?',
				[$user_id]);
		}

		if ($user_id > 0) {
			$secret = hash('sha512', $token, false);

			db_execute_prepared('DELETE FROM user_auth_cache
				WHERE user_id = ?
				AND token = ?',
				[$user_id, $secret]);
		}

		// Revoke the server-side credential before clearing browser state.
		cacti_cookie_session_logout();
	}
}

/**
 * set_auth_cookie - sets a users security token
 *
 * @param array $user Is the user_auth row for the user
 */
function set_auth_cookie(array $user) : void {
	if (db_table_exists('user_auth_cache')) {
		clear_auth_cookie();

		$nssecret = bin2hex(random_bytes(32));

		$secret = hash('sha512', $nssecret, false);

		db_execute_prepared('REPLACE INTO user_auth_cache
			(user_id, hostname, last_update, token)
			VALUES
			(?, ?, NOW(), ?);',
			[$user['id'], get_client_addr(), $secret]);

		cacti_cookie_session_set($user['id'], $user['realm'], $nssecret);
	}
}

/**
 * Validates the remember-me cookie. The caller rotates the token with
 * set_auth_cookie() once cacti_auth_transition() has accepted the session.
 *
 * @return int|false The user of the session cookie, otherwise false
 */
function check_auth_cookie() : int|false {
	if (isset($_COOKIE['cacti_remembers']) &&
		read_config_option('auth_cache_enabled') == 'on' &&
		db_table_exists('user_auth_cache')) {
		if (!is_string($_COOKIE['cacti_remembers'])) {
			return false;
		}

		$parts = explode(',', $_COOKIE['cacti_remembers']);

		if (cacti_sizeof($parts) == 2) {
			$user_id  = $parts[0];
			$realm_id = -1;
			$token    = $parts[1];
		} elseif (cacti_sizeof($parts) == 3) {
			$user_id  = $parts[0];
			$realm_id = $parts[1];
			$token    = $parts[2];
		} else {
			return false;
		}

		if (!is_numeric($user_id)) {
			$user_id = db_fetch_cell_prepared('SELECT id
				FROM user_auth
				WHERE username = ?',
				[$user_id]);
		}

		if ($user_id > 0 && (int) $user_id !== get_guest_account()) {
			if ($realm_id == -1) {
				$user_info = db_fetch_row_prepared('SELECT *
					FROM user_auth
					WHERE id = ?',
					[$user_id]);
			} else {
				$user_info = db_fetch_row_prepared('SELECT *
					FROM user_auth
					WHERE id = ?
					AND realm = ?',
					[$user_id, $realm_id]);
			}

			if (cacti_sizeof($user_info)) {
				$secret = hash('sha512', $token, false);

				// GHSA-xq26-f282-f998: reject remember-me tokens past the 90-day retention window instead of trusting the cron purge alone.
				$found  = db_fetch_cell_prepared('SELECT user_id
					FROM user_auth_cache
					WHERE user_id = ?
					AND token = ?
					AND last_update >= DATE_SUB(NOW(), INTERVAL 90 DAY)',
					[$user_info['id'], $secret]
				);

				if (empty($found)) {
					return false;
				}

				// a disabled account must not authenticate from a cookie issued before it was disabled
				if ($user_info['enabled'] != 'on') {
					db_execute_prepared('DELETE FROM user_auth_cache
						WHERE user_id = ?',
						[$user_info['id']]);

					return false;
				}

				// A remember-me sign in also counts as activity for the inactive
				// account policy, which disables an account past the limit instead
				if (!auth_cookie_user_currently_allowed($user_info) || !secpass_login_expiry_check((int) $user_info['id'], time())) {
					db_execute_prepared('DELETE FROM user_auth_cache
						WHERE user_id = ?',
						[$user_info['id']]);

					return false;
				}

				cacti_log(sprintf('LOGIN: User %s Authenticated via Authentication Cookie from IP Address %s', $user_info['username'], get_client_addr()), false, 'AUTH');

				db_execute_prepared('INSERT IGNORE INTO user_log
					(username, user_id, result, ip, time)
					VALUES
					(?, ?, 2, ?, NOW())',
					[$user_info['username'], $user_info['id'], get_client_addr()]
				);

				return $user_info['id'];
			}
		}
	}

	return false;
}

/**
 * Checks whether a local account still has to change its password before it
 * may use Cacti. The answer comes from user_auth, not from the session, so it
 * holds for a session restored from a remember-me cookie as well as for the
 * session the sign-in form started.
 *
 * @param int $user_id The id of the current user.
 *
 * @return bool True when the user must change the password first.
 */
function auth_password_change_pending(int $user_id) : bool {
	if ($user_id <= 0 || $user_id === get_guest_account()) {
		return false;
	}

	$user = db_fetch_row_prepared('SELECT realm, must_change_password, password_change
		FROM user_auth
		WHERE id = ?',
		[$user_id]);

	return is_array($user) && $user !== [] && PasswordChangePolicy::isPending($user, (int) read_config_option('auth_method'));
}

/**
 * Checks whether the second factor of the current session is older than the
 * Token Lifetime setting allows.
 *
 * @return bool True when the session has a verification and it has ended.
 */
function auth_second_factor_expired() : bool {
	return !empty($_SESSION[SESS_USER_2FA])
		&& SecondFactorPolicy::isExpired($_SESSION[SESS_USER_2FA], SecondFactorPolicy::lifetime(read_config_option('secpass_2fatime')), time());
}

/**
 * Ends a request of a user who must change the password first.
 *
 * @param bool $json The page answers with JSON, as graph_json.php does.
 * @param bool $text The page answers with text, as graph_image.php does.
 *
 * @return never
 */
function auth_demand_password_change(bool $json, bool $text) : never {
	auth_refuse_request($json, $text, __('Password Change Required'), __('You must change your password to access this area of Cacti.'),
		'auth_changepassword.php?ref=' . rawurlencode(validate_redirect_url($_SERVER['HTTP_REFERER'] ?? '', 'index.php')));
}

/**
 * Ends a request of a user who must enter a second factor token first.
 *
 * @param bool $json The page answers with JSON, as graph_json.php does.
 * @param bool $text The page answers with text, as graph_image.php does.
 *
 * @return never
 */
function auth_demand_second_factor(bool $json, bool $text) : never {
	auth_refuse_request($json, $text, __('2FA Verification'), __('You must verify your second factor to access this area of Cacti.'), 'auth_2fa.php');
}

/**
 * Ends a request that needs another sign-in step first. A page is redirected
 * to the form of that step. A request for data is refused in the format its
 * caller reads, so it never receives the form's HTML.
 *
 * @param bool   $json    The page answers with JSON, as graph_json.php does.
 * @param bool   $text    The page answers with text, as graph_image.php does.
 * @param string $status  The short reason for a JSON caller.
 * @param string $message The message for a caller that cannot show the form.
 * @param string $form    The form to redirect a page to, below the Cacti URL path.
 *
 * @return never
 */
function auth_refuse_request(bool $json, bool $text, string $status, string $message, string $form) : never {
	$ajax      = is_page_ajax();
	$ajax_json = $ajax && str_contains(cacti_strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

	if ($json || $ajax_json) {
		// graph_json.php callers read the status from the reply, others need an HTTP error
		if (!$json) {
			http_response_code(403);
		}

		print json_encode(
			[
				'status'       => '403',
				'statusText'   => $status,
				'responseText' => $message
			]
		);
	} elseif ($text) {
		print $message;
	} elseif ($ajax) {
		// the page loader reloads the page on this marker, which leads to the form
		print '<span style="display:none;">cactiRedirect</span>';
	} else {
		header('Location: ' . CACTI_PATH_URL . $form);
	}

	exit;
}

/**
 * Confirms that a remember-me cookie still belongs to an enabled account
 * with current access before the cookie is allowed to create a new session.
 *
 * @param array $user_info The user_auth row loaded from the cookie identity.
 *
 * @return bool True when the account can still authenticate with the cookie.
 */
function auth_cookie_user_currently_allowed(array $user_info) : bool {
	if (($user_info['enabled'] ?? '') != 'on') {
		return false;
	}

	if (($user_info['locked'] ?? '') == 'on') {
		return false;
	}

	if (!auth_realm_allows_cookies((int) ($user_info['realm'] ?? 0))) {
		return false;
	}

	return auth_user_has_access($user_info);
}

/**
 * cacti_auth_transition - move a session from unauthenticated to authenticated.
 *
 * Issues a new session id so a session identifier planted by an attacker before
 * login cannot be reused afterwards, and drops the permission caches so the new identity is
 * evaluated from scratch rather than inheriting the previous one.
 *
 * Call this at every point that first sets the session user id, apart from the
 * guest account, which is not a privilege gain.
 *
 * @param int    $user_id The account the session is becoming.
 * @param string $reason  Where the transition came from, for the log.
 *
 * @return bool False when the account is locked and must not be let in.
 */
function cacti_auth_transition(int $user_id, string $reason = 'login') : bool {
	// Read the account as the session is bound, so one locked or disabled since
	// its credential or cookie was checked is not let in
	$account = db_fetch_row_prepared('SELECT locked, enabled
		FROM user_auth
		WHERE id = ?',
		[$user_id]);

	if (!is_array($account) || $account === [] || $account['locked'] == 'on' || $account['enabled'] != 'on') {
		cacti_log(sprintf('SECURITY: auth transition blocked for unavailable, locked or disabled user %d, reason %s', $user_id, $reason), false, 'AUTH');

		return false;
	}

	if (session_status() === PHP_SESSION_ACTIVE) {
		if (!session_regenerate_id(true)) {
			cacti_log(sprintf('SECURITY: auth transition blocked because session regeneration failed for user %d, reason %s', $user_id, $reason), false, 'AUTH');

			return false;
		}
	}

	unset($_SESSION['sess_fresh_auth'], $_SESSION['sess_mfa_challenge']);
	kill_session_var(SESS_USER_REALMS);
	kill_session_var(SESS_AUTH_NAMES);
	kill_session_var(SESS_TREE_PERMS);
	kill_session_var(SESS_SIMPLE_PERMS);
	kill_session_var(SESS_SIMPLE_TEMPLATE_PERMS);
	kill_session_var(SESS_USER_PERMS_KEY);
	kill_session_var(SESS_USER_2FA);
	kill_session_var(OPTIONS_USER);
	kill_session_var(OPTIONS_WEB);

	// the theme and language cached before sign-in belong to no user
	kill_session_var('selected_theme');
	kill_session_var(SESS_USER_LANGUAGE);

	// Forms rendered for the previous identity must not post as the new one.
	csrf_guard()->rotate();

	cacti_log(sprintf('NOTE: auth transition completed for user %d, reason %s', $user_id, $reason), false, 'AUTH', POLLER_VERBOSITY_MEDIUM);

	return true;
}

/**
 * Given a username or user_id test if this is a template account
 * Template accounts could be accounts used for the administrative email, for both
 * the guest and template accounts, or a user that is specified by a plugin as a
 * template account.
 *
 * @param null|int|string $user_id The user ID or username to check.
 *
 * @return bool True if the user is a template account, false otherwise.
 */
function is_template_account(null|int|string $user_id) : bool {
	if (is_string($user_id)) {
		$user_id = db_fetch_cell_prepared('SELECT id FROM user_auth WHERE username = ?', [$user_id]);
	}

	if (empty($user_id)) {
		return false;
	}

	if (read_config_option('admin_user') == $user_id) {
		return true;
	}

	if (read_config_option('guest_user') == $user_id) {
		return true;
	}

	if (read_config_option('user_template') == $user_id) {
		return true;
	} else {
		$domain_template = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM login_providers
			WHERE user_id = ?',
			[$user_id]);

		if ($domain_template > 0) {
			return true;
		} else {
			$plugin_template = get_template_account($user_id);

			if ($plugin_template == $user_id) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Checks whether the inactive account policy has to leave an account enabled.
 * Account 1, the Primary Admin, the guest account and every account used as a
 * user template are exempt, so the policy can neither lock out the
 * administrator nor break guest access or new user creation. The guest and
 * template settings may hold either an id or a username, as
 * get_guest_account() and get_template_account() accept.
 *
 * @param int $user_id The id of the account.
 *
 * @return bool True if the account is exempt, otherwise false.
 */
function secpass_expire_exempt(int $user_id) : bool {
	// Account 1 is the original admin account and stays exempt whoever the Primary Admin is
	if ($user_id <= 1 || (int) read_config_option('admin_user') === $user_id) {
		return true;
	}

	foreach (['guest_user', 'user_template'] as $setting) {
		$value = read_config_option($setting);

		if ($value != '' && $value != '0') {
			$account = db_fetch_cell_prepared('SELECT id
				FROM user_auth
				WHERE username = ?
				OR id = ?',
				[$value, $value]);

			if ((int) $account === $user_id) {
				return true;
			}
		}
	}

	// Login provider templates and accounts a plugin reports as a template
	return is_template_account($user_id);
}

/**
 * Returns the enabled local accounts that hold User Management rights,
 * either directly or through an enabled user group. Accounts of other realms
 * are not counted, as they cannot sign in once Cacti uses local
 * authentication again.
 *
 * @return array<int, bool> Whether each account, by id, is locked.
 */
function secpass_user_admin_ids() : array {
	$accounts = db_fetch_assoc("SELECT DISTINCT ua.id, ua.locked
		FROM user_auth AS ua
		LEFT JOIN user_auth_realm AS uar
		ON uar.user_id = ua.id
		AND uar.realm_id = 1
		LEFT JOIN user_auth_group_members AS uagm
		ON uagm.user_id = ua.id
		LEFT JOIN user_auth_group AS uag
		ON uag.id = uagm.group_id
		AND uag.enabled = 'on'
		LEFT JOIN user_auth_group_realm AS uagr
		ON uagr.group_id = uag.id
		AND uagr.realm_id = 1
		WHERE ua.enabled = 'on'
		AND ua.realm = 0
		AND (uar.user_id IS NOT NULL OR uagr.group_id IS NOT NULL)");

	$admins = [];

	foreach (is_array($accounts) ? $accounts : [] as $account) {
		$admins[(int) $account['id']] = $account['locked'] == 'on';
	}

	return $admins;
}

/**
 * Disables the enabled local accounts that have not signed in for the given
 * number of days, and marks them as disabled for inactivity. Exempt accounts
 * are skipped, and when no unlocked local account with User Management
 * rights would stay enabled, the newest of them being disabled stays enabled,
 * preferring an unlocked one. An
 * account that has never signed in (lastlogin -1) is left alone; poller
 * maintenance stamps it first so it gets a full period. Each disabled account
 * is logged with its idle days.
 *
 * @param int $days    The number of days an account may go without signing in.
 * @param int $now     The current time as a Unix timestamp.
 * @param int $user_id Check only this account, or 0 to check every account.
 *
 * @return array<int> The ids of the accounts that were disabled.
 */
function secpass_expire_inactive_accounts(int $days, int $now, int $user_id = 0) : array {
	// Most recently active first, so the account kept for User Management is the
	// newest one. The id range is the one account to check, or every account.
	$candidates = db_fetch_assoc_prepared("SELECT id, username, lastlogin
		FROM user_auth
		WHERE realm = 0
		AND enabled = 'on'
		AND lastlogin >= 0
		AND lastlogin < ?
		AND id BETWEEN ? AND ?
		ORDER BY lastlogin DESC, id",
		[$now - $days * 86400, $user_id, $user_id > 0 ? $user_id : 4294967295]);

	$expire = [];

	foreach (is_array($candidates) ? $candidates : [] as $candidate) {
		if (!secpass_expire_exempt((int) $candidate['id'])) {
			$expire[(int) $candidate['id']] = $candidate;
		}
	}

	if ($expire === []) {
		return [];
	}

	$admins = secpass_user_admin_ids();

	// A locked account cannot manage users until its lock clears, so it does not
	// count as the one left; when no unlocked one is left, one of those being
	// disabled is kept, a locked one only if none is unlocked, as a lock clears
	// and a disable does not
	$unlocked = array_keys(array_filter($admins, fn (bool $locked) : bool => !$locked));

	if ($admins !== [] && array_diff($unlocked, array_keys($expire)) === []) {
		// The newest unlocked administrator, or the newest one if all of them are locked
		$keep = null;

		foreach (array_keys($expire) as $id) {
			if (isset($admins[$id]) && ($keep === null || ($admins[$keep] && !$admins[$id]))) {
				$keep = $id;
			}
		}

		if ($keep !== null) {
			cacti_log(sprintf('NOTE: User %s was not disabled for inactivity because it is the last enabled account with User Management rights', $expire[$keep]['username']), false, 'AUTH', POLLER_VERBOSITY_MEDIUM);

			unset($expire[$keep]);
		}
	}

	$disabled = [];

	foreach ($expire as $id => $candidate) {
		// A sign in since the accounts were read moves lastlogin, and then the account stays enabled
		db_execute_prepared("UPDATE user_auth
			SET enabled = '', disabled_reason = 'inactive'
			WHERE id = ?
			AND enabled = 'on'
			AND lastlogin = ?",
			[$id, $candidate['lastlogin']]);

		if (db_affected_rows() > 0) {
			$disabled[] = $id;

			// Revoke remember-me tokens and open sessions as user_disable() does
			db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', [$id]);
			db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ?', [$id]);
			db_execute_prepared('DELETE FROM sessions WHERE user_id = ?', [$id]);

			reset_user_perms($id);

			cacti_log(sprintf('NOTE: User %s disabled for inactivity after %d days without signing in', $candidate['username'], intdiv($now - (int) $candidate['lastlogin'], 86400)), false, 'AUTH');
		}
	}

	return $disabled;
}

/**
 * Returns the warning for a local account that signs in after coming within
 * the configured number of days of being disabled for inactivity, or an empty
 * string when there is nothing to warn about. Signing in restarts the period,
 * so the warning tells the user how close the account came.
 *
 * @param int $user_id The id of the account signing in.
 * @param int $now     The current time as a Unix timestamp.
 *
 * @return string The warning, or an empty string.
 */
function secpass_expire_warning(int $user_id, int $now) : string {
	$days = (int) read_config_option('secpass_expireaccount');
	$warn = (int) read_config_option('secpass_expirewarn');

	if ($days <= 0 || $warn <= 0 || secpass_expire_exempt($user_id)) {
		return '';
	}

	$lastlogin = db_fetch_cell_prepared('SELECT lastlogin
		FROM user_auth
		WHERE id = ?
		AND realm = 0',
		[$user_id]);

	if (!is_numeric($lastlogin) || $lastlogin < 0) {
		return '';
	}

	$idle = intdiv($now - (int) $lastlogin, 86400);

	if ($days - $idle > $warn) {
		return '';
	}

	return __('Your account had not been used for %d days.  Accounts that are not used for %d days are disabled.', $idle, $days);
}

/**
 * Applies the inactive account policy to an account that has just proved
 * its password or a remember-me token. A local account past the limit is
 * disabled, as the next maintenance run would do, instead of restarting its
 * clock. An account close to the limit gets a warning message, and the
 * period restarts. The account is read again afterwards, and the sign in is
 * refused unless it is still enabled.
 *
 * @param int $user_id The id of the account signing in.
 * @param int $now     The current time as a Unix timestamp.
 *
 * @return bool False if the account is not enabled and must not sign in, otherwise true.
 */
function secpass_login_expiry_check(int $user_id, int $now) : bool {
	$days = (int) read_config_option('secpass_expireaccount');

	if ($days > 0) {
		secpass_expire_inactive_accounts($days, $now, $user_id);

		// Read before the period restarts, so it names the days the account was idle
		$warning = secpass_expire_warning($user_id, $now);

		// Restart the period now, so a sign in that a forced password change
		// redirects, or a remember-me sign in, still counts as activity
		db_execute_prepared("UPDATE user_auth
			SET lastlogin = ?
			WHERE id = ?
			AND realm = 0
			AND enabled = 'on'",
			[$now, $user_id]);
	}

	// Fail closed: whatever the policy did, and whatever disabled the account
	// since its credential was checked, only an account still enabled signs in
	if (db_fetch_cell_prepared('SELECT enabled FROM user_auth WHERE id = ?', [$user_id]) != 'on') {
		return false;
	}

	if (($warning ?? '') !== '') {
		raise_message('secpass_expire_warning', $warning, MESSAGE_LEVEL_WARN);
	}

	return true;
}

/**
 * Whether the current request originates from a reverse proxy that config.php
 * lists in $trusted_proxies. Only such proxies may assert a pre-authenticated
 * user via forwarded HTTP headers. Matching is IP-normalized, so equivalent
 * spellings (for example ::1 and 0:0:0:0:0:0:0:1) match regardless of text
 * representation, while an IPv4-mapped entry never silently matches its bare
 * IPv4 form. CIDR entries such as 10.0.0.0/8 are accepted. A malformed or
 * non-IP entry falls back to exact string equality. An empty or unset list
 * trusts no proxy.
 *
 * @return bool true when REMOTE_ADDR matches a trusted proxy entry.
 */
function is_trusted_proxy() : bool {
	global $config;

	if (!isset($_SERVER['REMOTE_ADDR'])) {
		return false;
	}

	$trusted = $config['trusted_proxies'] ?? [];

	if (!is_array($trusted) || !cacti_sizeof($trusted)) {
		return false;
	}

	return cacti_trusted_proxy_match((string) $_SERVER['REMOTE_ADDR'], $trusted);
}

/**
 * If basic auth is used, return the valid username
 *
 * @return string|false The username if found and processed, or false if no username is found.
 */
function get_basic_auth_username() : string|false {
	global $config;

	// Unprefixed server identities take precedence over forwarded/client data.
	$keys = ['REMOTE_USER', 'REDIRECT_REMOTE_USER'];

	if (is_trusted_proxy()) {
		$keys = array_merge($keys, ['HTTP_X_FORWARDED_USER', 'HTTP_PHP_AUTH_USER', 'HTTP_REMOTE_USER', 'HTTP_REDIRECT_REMOTE_USER']);
	}

	// PHP may populate PHP_AUTH_USER by decoding a client Authorization header
	// without verifying its password. Require an explicit upstream-auth opt-in.
	if (($config['auth_basic_allow_php_auth_user'] ?? false) === true) {
		$keys[] = 'PHP_AUTH_USER';
	}

	$username = false;

	foreach ($keys as $key) {
		if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
			$username = str_replace('\\', '\\\\', $_SERVER[$key]);

			break;
		}
	}

	if ($username !== false && is_string($username)) {
		if (str_contains($username, '@')) {
			$upart    = explode('@', $username);
			$username = $upart[0];
		}

		/* Handle mapping basic accounts to shortform accounts.
		 * Format of map file is CSV: basic,shortform */
		$mapfile = read_config_option('path_basic_mapfile');

		if ($mapfile != '' && file_exists($mapfile) && is_readable($mapfile)) {
			$records = file($mapfile);
			$found   = false;

			if (cacti_sizeof($records)) {
				foreach (($records ?: []) as $r) {
					if (trim($r) === '') {
						continue;
					}

					[$basic, $shortform] = array_pad(str_getcsv($r, ',', '"', '\\'), 2, '');

					if ($basic === null || trim($basic) === '') {
						continue;
					}

					if (trim($basic) == $username) {
						$username = trim($shortform ?? '');
						$found    = true;

						break;
					}
				}
			}

			// this runs on every request, so only log when signing in
			if (!$found && !isset($_SESSION[SESS_USER_ID])) {
				cacti_log("WARNING: Username $username not found in basic mapfile.", false, 'AUTH');
			}
		}
	}

	return is_string($username) ? $username : false;
}

/**
 * Validate a Web Basic Single Logout (SLO) URL. The URL is sent to the browser as a
 * redirect, so only absolute http and https URLs are accepted.
 *
 * @param mixed $url The URL to validate.
 *
 * @return string|false The trimmed URL, an empty string when no URL is set, or false when
 *                      the URL is not valid.
 */
function auth_basic_logout_url_validate(mixed $url) : string|false {
	if (!is_string($url)) {
		return false;
	}

	$url = trim($url);

	if ($url === '') {
		return '';
	}

	if (filter_var($url, FILTER_VALIDATE_URL) === false) {
		return false;
	}

	$scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

	if ($scheme !== 'http' && $scheme !== 'https') {
		return false;
	}

	return $url;
}

/**
 * Return the Single Logout (SLO) URL to redirect to when a Web Basic user logs out.
 *
 * @return string The validated SLO URL, or an empty string when Web Basic logout is not
 *                enabled or the URL is not set or not valid.
 */
function auth_basic_logout_url() : string {
	if (read_config_option('auth_method') != AUTH_METHOD_BASIC || read_config_option('basic_auth_logout') != 'on') {
		return '';
	}

	$url = auth_basic_logout_url_validate(read_config_option('basic_auth_logout_url'));

	return $url === false ? '' : $url;
}

/**
 * Check that a Web Basic Single Logout (SLO) request came from Cacti. An SLO also ends
 * the identity provider session, so it requires either a POST with a valid CSRF token,
 * or the token carried by the Logout link in the user menu.
 *
 * @return bool True when the request carries a valid token.
 */
function auth_basic_logout_request_valid() : bool {
	if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
		return csrf_check(false);
	}

	$token = gnrv(CactiCsrfGuard::INPUT_NAME);

	return is_string($token) && $token !== '' && csrf_guard()->validate($token);
}

/**
 * Copies a user from a template user to a new user, optionally overwriting an existing user.
 *
 * @param string $template_user  The username of the template user to copy from.
 * @param string $new_user       The username of the new user to create.
 * @param int    $template_realm The realm of the template user. Default is 0.
 * @param int    $new_realm      The realm of the new user. Default is 0.
 * @param bool   $overwrite      Whether to overwrite an existing user with the same username and realm. Default is false.
 * @param array  $data_override  An associative array of fields to override in the new user's data. Default is an empty array.
 *
 * @return mixed - The ID of the new user if successful, or false if the operation failed.
 */
function user_copy(string $template_user, string $new_user, int $template_realm = 0, int $new_realm = 0, bool $overwrite = false, array $data_override = []) : mixed {
	// ================= input validation =================
	input_validate_input_number($template_realm, 'template_realm');
	input_validate_input_number($new_realm, 'new_realm');
	// ====================================================

	// Check get template users array
	$user_auth = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE username = ?
		AND realm = ?',
		[$template_user, $template_realm]);

	if (!cacti_sizeof($user_auth)) {
		return false;
	}

	$template_id = $user_auth['id'];

	// Create update/insert for new/existing user
	$user_exist = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE username = ?
		AND realm = ?',
		[$new_user, $new_realm]);

	if (cacti_sizeof($user_exist)) {
		if ($overwrite === true) {
			// Overwrite existing user
			$user_auth['id']                   = $user_exist['id'];
			$user_auth['username']             = $user_exist['username'];
			$user_auth['password']             = $user_exist['password'];
			$user_auth['realm']                = $user_exist['realm'];
			$user_auth['full_name']            = $user_exist['full_name'];
			$user_auth['email_address']        = $user_exist['email_address'];
			$user_auth['must_change_password'] = $user_exist['must_change_password'];
			$user_auth['enabled']              = $user_exist['enabled'];

			// The second factor, lock state, password history, activity dates and the
			// inactivity mark belong to the account, not to the template its rights are
			// copied from. The row decides which columns are written, so skip any that a
			// schema still being upgraded does not have yet.
			foreach (['lastchange', 'lastlogin', 'password_history', 'locked', 'failed_attempts', 'lastfail', 'tfa_enabled', 'tfa_secret', 'disabled_reason'] as $field) {
				if (is_array($user_exist) && array_key_exists($field, $user_exist)) {
					$user_auth[$field] = $user_exist[$field];
				}
			}
		} else {
			// User already exists, duplicate users are bad
			raise_message(19);

			return false;
		}
	} else {
		try {
			$password = $data_override['password'] ?? compat_password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
		} catch (\Random\RandomException) {
			cacti_log('ERROR: Cannot generate a secure placeholder password for user copy.', false, 'AUTH');

			return false;
		}

		$user_auth['id']            = 0;
		$user_auth['username']      = $new_user;
		$user_auth['enabled']       = 'on';
		$user_auth['password']      = $password;
		$user_auth['email_address'] = '';
		$user_auth['realm']         = $new_realm;

		// a new account starts unlocked, with no second factor, no history, and was
		// never disabled for inactivity
		foreach (['lastchange' => -1, 'lastlogin' => -1, 'password_history' => '-1', 'locked' => '', 'failed_attempts' => 0, 'lastfail' => 0, 'tfa_enabled' => '', 'tfa_secret' => '', 'disabled_reason' => ''] as $field => $value) {
			if (array_key_exists($field, $user_auth)) {
				$user_auth[$field] = $value;
			}
		}
	}

	// Update data_override fields
	if (cacti_sizeof($data_override)) {
		foreach ($data_override as $field => $value) {
			if (isset($user_auth[$field]) && $field != 'id' && $field != 'username') {
				$user_auth[$field] = $value;
			}
		}
	}

	// Save the user
	$new_id = sql_save($user_auth, 'user_auth');

	// false, or '0' when the save assigned no id
	if (empty($new_id)) {
		return false;
	}

	// Create/Update permissions and settings
	if (cacti_sizeof($user_exist) && $overwrite === true) {
		db_execute_prepared('DELETE FROM user_auth_perms WHERE user_id = ?', [$user_exist['id']]);
		db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id = ?', [$user_exist['id']]);
		db_execute_prepared('DELETE FROM settings_user WHERE user_id = ?', [$user_exist['id']]);
		db_execute_prepared('DELETE FROM settings_tree WHERE user_id = ?', [$user_exist['id']]);
	}

	$user_auth_perms = db_fetch_assoc_prepared('SELECT *
		FROM user_auth_perms
		WHERE user_id = ?',
		[$template_id]);

	if (cacti_sizeof($user_auth_perms)) {
		foreach ($user_auth_perms as $row) {
			$row['user_id'] = $new_id;
			sql_save($row, 'user_auth_perms', ['user_id', 'item_id', 'type'], false);
		}
	}

	$user_auth_realm = db_fetch_assoc_prepared('SELECT *
		FROM user_auth_realm
		WHERE user_id = ?',
		[$template_id]);

	if (cacti_sizeof($user_auth_realm)) {
		foreach ($user_auth_realm as $row) {
			$row['user_id'] = $new_id;
			sql_save($row, 'user_auth_realm', ['realm_id', 'user_id'], false);
		}
	}

	$settings_user = db_fetch_assoc_prepared('SELECT *
		FROM settings_user
		WHERE user_id = ?',
		[$template_id]);

	if (cacti_sizeof($settings_user)) {
		foreach ($settings_user as $row) {
			$row['user_id'] = $new_id;
			sql_save($row, 'settings_user', ['user_id', 'name'], false);
		}
	}

	$settings_tree = db_fetch_assoc_prepared('SELECT *
		FROM settings_tree
		WHERE user_id = ?',
		[$template_id]);

	if (cacti_sizeof($settings_tree)) {
		foreach ($settings_tree as $row) {
			$row['user_id'] = $new_id;
			sql_save($row, 'settings_tree', ['user_id', 'graph_tree_item_id'], false);
		}
	}

	// an overwritten user ends up in the template's groups only; a user
	// copied onto itself keeps them, as they are read after this point
	if ($overwrite === true && is_array($user_exist) && isset($user_exist['id']) && $user_exist['id'] != $template_id) {
		db_execute_prepared('DELETE FROM user_auth_group_members WHERE user_id = ?', [$user_exist['id']]);
	}

	// apply group permissions for the user
	$groups = db_fetch_assoc_prepared('SELECT group_id
		FROM user_auth_group_members
		WHERE user_id = ?',
		[$template_id]);

	if (cacti_sizeof($groups)) {
		$sql        = [];
		$sql_params = [];

		foreach ($groups as $g) {
			$sql[]        = '(?, ?)';
			$sql_params[] = $new_id;
			$sql_params[] = $g['group_id'];
		}

		db_execute_prepared('INSERT IGNORE INTO user_auth_group_members
			(user_id, group_id) VALUES ' . implode(',', $sql),
			$sql_params);
	}

	api_plugin_hook_function('copy_user', ['template_id' => $template_id, 'new_id' => $new_id]);

	// the copied row carries the template's reset_perms, which can equal the
	// overwritten user's, so expire that user's cached permissions explicitly
	if ($overwrite === true && is_array($user_exist) && isset($user_exist['id'])) {
		reset_user_perms($user_exist['id']);
	}

	return $new_id;
}

/**
 * Removes a user and all associated data from the database.
 *
 * @param int $user_id The ID of the user to be removed.
 */
function user_remove(int $user_id) : void {
	// ================= input validation =================
	input_validate_input_number($user_id, 'user_id');
	// ====================================================

	// the template and guest accounts are in use by the login process
	if (is_template_account($user_id) || $user_id === get_guest_account()) {
		raise_message(21);

		return;
	}

	user_remove_rows($user_id);

	api_plugin_hook_function('user_remove', $user_id);
}

/**
 * Deletes a user's account row and every row that belongs to it.
 *
 * user_remove() calls this and then tells plugins. A caller that removes an
 * account inside a transaction calls it there and runs the plugin hook after
 * the commit, so no row of the account outlives it under a reusable id.
 *
 * @param int $user_id The ID of the user whose rows are deleted.
 */
function user_remove_rows(int $user_id) : void {
	db_execute_prepared('DELETE FROM user_auth WHERE id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_perms WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_group_members WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_identity WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_identity_legacy WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM settings_user WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM settings_tree WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_layouts WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM sessions WHERE user_id = ?', [$user_id]);
}

/**
 * Disable a user account
 *
 * @param int $user_id The ID of the user to disable.
 */
function user_disable(int $user_id) : void {
	// ================= input validation =================
	input_validate_input_number($user_id, 'user_id');
	// ====================================================

	db_execute_prepared("UPDATE user_auth SET enabled = '' WHERE id = ?", [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ?', [$user_id]);
	db_execute_prepared('DELETE FROM sessions WHERE user_id = ?', [$user_id]);

	reset_user_perms($user_id);
}

/**
 * Enable a user account
 *
 * @param int $user_id The ID of the user to enable.
 */
function user_enable(int $user_id) : void {
	// ================= input validation =================
	input_validate_input_number($user_id, 'user_id');
	// ====================================================

	// Re-enabling a disabled account clears the inactivity mark and starts a new
	// period, or the inactive account policy disables it again on the next run
	db_execute_prepared("UPDATE user_auth SET lastlogin = ?, disabled_reason = '' WHERE id = ? AND enabled != 'on'", [time(), $user_id]);
	db_execute_prepared("UPDATE user_auth SET enabled = 'on' WHERE id = ?", [$user_id]);

	reset_user_perms($user_id);
}

/**
 * Replace every outstanding password-reset token for a local user.
 *
 * Locking the user row serializes the self-service and administrator issuance
 * paths, so concurrent requests cannot leave multiple valid reset links.
 *
 * @param int    $user_id         The local user receiving the token
 * @param string $hash            Cryptographically random reset-token hash
 * @param int    $timeout_minutes Token lifetime in minutes
 *
 * @return bool True when the replacement token was committed
 */
function auth_reset_token_replace(int $user_id, string $hash, int $timeout_minutes) : bool {
	if ($user_id <= 0 || $hash === '' || $timeout_minutes <= 0 || !db_begin_transaction()) {
		return false;
	}

	$locked_user = db_fetch_cell_prepared('SELECT id
		FROM user_auth
		WHERE id = ?
		AND realm = 0
		AND enabled = "on"
		FOR UPDATE',
		[$user_id]);

	$success = (int) $locked_user === $user_id &&
		db_execute_prepared('DELETE FROM user_auth_reset_hashes WHERE user_id = ?', [$user_id]) !== false &&
		db_execute_prepared('INSERT INTO user_auth_reset_hashes
			(user_id, hash, expiry)
			VALUES (?, ?, date_add(now(), interval ? minute))',
			[$user_id, $hash, $timeout_minutes]) !== false;

	if ($success && db_commit_transaction()) {
		return true;
	}

	db_rollback_transaction();

	return false;
}

/**
 * Retrieves the authentication realms based on the configured authentication method.
 *
 * @param bool $login Whether the function is being called during a login process. Default is false.
 *
 * @return array An array of authentication realms
 */
function get_auth_realms(bool $login = false) : array {
	if (read_config_option('auth_method') == AUTH_METHOD_PROVIDERS) {
		// SAML2/OpenID are redirect-only and cannot be driven from this username
		// + password realm dropdown; they get their own login page buttons instead.
		$drealms = db_fetch_assoc('SELECT id, name
			FROM login_providers
			WHERE enabled="on"
			AND type IN (' . PROVIDER_TYPE_LDAP . ', ' . PROVIDER_TYPE_AD . ')
			ORDER BY name');

		$drealms = is_array($drealms) ? $drealms : [];

		if (cacti_sizeof($drealms)) {
			if ($login) {
				$new_realms['0'] = [
					'name'     => __('Local'),
					'selected' => false
				];

				foreach ($drealms as $realm) {
					$new_realms[1000 + $realm['id']] = [
						'name'     => $realm['name'],
						'selected' => false
					];
				}

				$default_realm = db_fetch_cell('SELECT id
					FROM login_providers
					WHERE is_default=1
					AND enabled="on"
					AND type IN (' . PROVIDER_TYPE_LDAP . ', ' . PROVIDER_TYPE_AD . ')');

				if (!empty($default_realm)) {
					$new_realms[1000 + $default_realm]['selected'] = true;
				} else {
					$new_realms['0']['selected'] = true;
				}
			} else {
				$new_realms['0'] = __('Local');

				foreach ($drealms as $realm) {
					$new_realms[1000 + $realm['id']] = $realm['name'];
				}
			}

			return $new_realms;
		}

		return ['0' => $login ? ['name' => __('Local'), 'selected' => false] : __('Local')];
	}

	// the login page reads a name from each realm, a form dropdown takes the text itself
	$realms = [
		'0' => __('Local'),
		'3' => __('LDAP'),
		'2' => __('Web Basic'),
	];

	return $login ? array_map(static fn (string $name) : array => ['name' => $name], $realms) : $realms;
}

/**
 * Returns the enabled SAML2/OpenID Login Providers, for rendering as
 * "Login with <button label>" buttons on the login page. Unlike
 * get_auth_realms(), these are never part of the username/password realm
 * dropdown since authenticating with them always starts with a browser
 * redirect to the external IdP, handled by login_sso.php.
 *
 * @return array<int, array{realm: int, label: string}>
 */
function get_sso_login_providers() : array {
	if (read_config_option('auth_method') != AUTH_METHOD_PROVIDERS) {
		return [];
	}

	$providers = db_fetch_assoc('SELECT id, name, button_label
		FROM login_providers
		WHERE enabled = "on"
		AND type IN (' . PROVIDER_TYPE_SAML2 . ', ' . PROVIDER_TYPE_OPENID . ')
		ORDER BY name');

	$buttons = [];

	foreach ($providers as $provider) {
		$buttons[] = [
			'realm' => 1000 + $provider['id'],
			'label' => $provider['button_label'] !== '' ? $provider['button_label'] : $provider['name'],
		];
	}

	return $buttons;
}

/**
 * Whether a login realm's provider allows "remember me" auth cookies.
 * Realms below 1000 (local/basic/single-LDAP) always defer to the global
 * auth_cache_enabled setting only, since they have no per-provider row.
 *
 * @param int $realm The login realm (0/2/3, or 1000 + login_providers.id).
 */
function auth_realm_allows_cookies(int $realm) : bool {
	if ($realm < 1000) {
		return true;
	}

	// Disabling or deleting a provider must revoke the ability for its
	// existing remember-me cookies to keep restoring a session; a missing
	// or disabled row is treated as "deny", not "allow".
	$allowed = db_fetch_cell_prepared('SELECT allow_auth_cookies
		FROM login_providers
		WHERE id = ?
		AND enabled = "on"',
		[$realm - 1000]);

	return $allowed === 'on';
}

/**
 * Determines whether the current user is allowed to view a certain graph
 *
 * @param int  $local_graph_id The ID of the local graph to check.
 * @param int  $user_id        The ID of the user to check permissions for.
 * @param bool $hide_disabled  False to ignore the user's "Hide Disabled Devices" display setting.
 *
 * @return bool True if the graph is allowed for the user, false otherwise.
 */
function is_graph_allowed(int $local_graph_id, int $user_id = 0, bool $hide_disabled = true) : bool {
	$rows  = 0;

	get_allowed_graphs('', '', '', $rows, $user_id, $local_graph_id, [], $hide_disabled);

	return ($rows > 0);
}

/**
 * A helper function to checking Tree permissions
 *
 * @param array $objects An array of objects to check permissions against.
 * @param int   $policy  The policy to apply
 *
 * @return bool Returns true or false based on the policy and the presence of objects
 */
function auth_check_perms(array $objects, int $policy) : bool {
	$objectSize = cacti_sizeof($objects);

	// policy == allow AND matches = DENY
	if ($objectSize && $policy === 1) {
		return false;
		// policy == deny AND matches = ALLOW
	}

	if ($objectSize && $policy === 2) {
		return true;
		// policy == allow AND no matches = ALLOW
	}

	if (!$objectSize && $policy === 1) {
		return true;
		// policy == deny AND no matches = DENY
	}

	if (!$objectSize && $policy === 2) {
		return false;
	}

	return false;
}

/**
 *  A helper function to extend Cacti roles with additional realms or to add a new role.
 *
 * @param string $role_name The name of the role to augment.
 * @param array  $files     An array of file paths to check and associate with realm IDs.
 */
function auth_augment_roles(string $role_name, array $files) : void {
	global $user_auth_roles, $user_auth_realm_filenames;

	foreach ($files as $file) {
		if (array_search($file, $user_auth_realm_filenames, true) !== false) {
			if (array_search($user_auth_realm_filenames[$file], $user_auth_roles[$role_name], true) === false) {
				$user_auth_roles[$role_name][] = $user_auth_realm_filenames[$file];
			}
		} else {
			if (isset($_SESSION[SESS_AUTH_NAMES][$file])) {
				$realm_id = $_SESSION[SESS_AUTH_NAMES][$file];
			} else {
				$realm_id = db_fetch_cell_prepared('SELECT id+100 AS realm
					FROM plugin_realms
					WHERE file = ?
					OR file LIKE ?
					OR file LIKE ?
					OR file LIKE ?',
					[
						$file,
						$file . ',%',
						'%,' . $file . ',%',
						'%,' . $file
					]
				);

				if ($realm_id > 0) {
					$_SESSION[SESS_AUTH_NAMES][$file] = $realm_id;
				}
			}

			if (!empty($realm_id)) {
				if (!isset($user_auth_roles[$role_name])) {
					$user_auth_roles[$role_name][] = $realm_id;
				} elseif (array_search($realm_id, $user_auth_roles[$role_name], true) === false) {
					$user_auth_roles[$role_name][] = $realm_id;
				}
			}
		}
	}
}

/**
 * A helper function to extend Cacti roles with additional realms or to add a new role.
 *
 * @param string $role_name The name of the role to augment.
 * @param string $auth_name The authentication name to look up the realm ID.
 */
function auth_augment_roles_byname(string $role_name, string $auth_name) : void {
	global $user_auth_roles, $user_auth_realm_filenames;

	if (isset($_SESSION[SESS_AUTH_NAMES][$auth_name])) {
		$realm_id = $_SESSION[SESS_AUTH_NAMES][$auth_name];
	} else {
		$realm_id = db_fetch_cell_prepared('SELECT id+100 AS realm
			FROM plugin_realms
			WHERE display = ?',
			[$auth_name]);

		if ($realm_id > 0) {
			$_SESSION[SESS_AUTH_NAMES][$auth_name] = $realm_id;
		}
	}

	if (!empty($realm_id)) {
		if (!isset($user_auth_roles[$role_name])) {
			$user_auth_roles[$role_name][] = $realm_id;
		} elseif (array_search($realm_id, $user_auth_roles[$role_name], true) === false) {
			$user_auth_roles[$role_name][] = $realm_id;
		}
	}
}

/**
 * Determines whether the tree permissions of a user include a certain graph tree
 *
 * This is the permission only, and tree management relies on it for trees that
 * are not published. Code that shows a tree must also check that it is enabled,
 * as get_allowed_trees() does.
 *
 * @param int $tree_id The ID of the tree to check access for.
 * @param int $user_id The ID of the user to check access for.
 *
 * @return bool True if the user is allowed to access the tree, false otherwise.
 */
function is_tree_allowed(int $tree_id, int $user_id = 0) : bool {
	if ($user_id == -1) {
		return true;
	}

	$session_user = (int) ($_SESSION[SESS_USER_ID] ?? 0);

	if ($user_id == 0) {
		$user_id = $session_user;
	}

	if ($user_id == 0) {
		return false;
	}

	// the session remembers answers for the signed-in user only
	if ($user_id === $session_user) {
		if (!isset($_SESSION[SESS_TREE_PERMS][$tree_id])) {
			$_SESSION[SESS_TREE_PERMS][$tree_id] = auth_tree_permitted($tree_id, $user_id);
		}

		return $_SESSION[SESS_TREE_PERMS][$tree_id];
	}

	return auth_tree_permitted($tree_id, $user_id);
}

/**
 * Evaluates the tree policies of a user and of the user's groups for one tree
 *
 * @param int $tree_id The ID of the tree to check access for.
 * @param int $user_id The ID of the user to check access for.
 *
 * @return bool True if the user or one of the user's groups grants the tree, false otherwise.
 */
function auth_tree_permitted(int $tree_id, int $user_id) : bool {
	$policy = db_fetch_cell_prepared('SELECT policy_trees
		FROM user_auth
		WHERE id = ?',
		[$user_id]);

	$trees  = db_fetch_assoc_prepared('SELECT user_id
		FROM user_auth_perms
		WHERE user_id = ?
		AND type = 2
		AND item_id = ?',
		[$user_id, $tree_id]);

	if (auth_check_perms($trees, $policy)) {
		return true;
	}

	// each group's policy is judged against that group's own Tree exceptions
	$groups = db_fetch_assoc_prepared("SELECT uag.policy_trees, uagp.item_id
		FROM user_auth_group AS uag
		INNER JOIN user_auth_group_members AS uagm
		ON uag.id = uagm.group_id
		LEFT JOIN user_auth_group_perms AS uagp
		ON uagp.group_id = uag.id
		AND uagp.type = 2
		AND uagp.item_id = ?
		WHERE uag.enabled = 'on'
		AND uagm.user_id = ?",
		[$tree_id, $user_id]);

	foreach ($groups as $g) {
		$gtrees = $g['item_id'] === null ? [] : [$g['item_id']];

		if (auth_check_perms($gtrees, $g['policy_trees'])) {
			return true;
		}
	}

	return false;
}

/**
 * Determines whether the current user is allowed to view a certain device
 *
 * @param int $device_id The ID of the device to check.
 * @param int $user_id   The ID of the user to check.
 *
 * @return bool True if the device is allowed for the user, false otherwise.
 */
function is_device_allowed(int $device_id, int $user_id = 0) : bool {
	$total_rows = -2;
	get_allowed_devices('', '', '', $total_rows, $user_id, $device_id);

	return ($total_rows > 0);
}

/**
 * Returns which of the given graphs the current user may manage. The "Hide Disabled Devices"
 * setting is a display choice and does not apply, and a user without graph restrictions may
 * also manage the graphs of a deleted device.
 *
 * @param array $local_graph_ids The graphs to check.
 *
 * @return array The ids of the graphs the user may manage, in the given order.
 */
function get_manageable_graphs(array $local_graph_ids) : array {
	$user_id         = (int) $_SESSION[SESS_USER_ID];
	$local_graph_ids = array_values(array_filter(array_map(intval(...), $local_graph_ids), static fn (int $id) : bool => $id > 0));

	if (!cacti_sizeof($local_graph_ids) || get_simple_graph_perms($user_id)) {
		return $local_graph_ids;
	}

	$allowed = [];

	foreach (array_chunk(array_unique($local_graph_ids), 1000) as $chunk) {
		$total_rows = -1;

		foreach (get_allowed_graphs('gl.id IN(' . implode(',', $chunk) . ')', '', '', $total_rows, $user_id, 0, [], false) as $graph) {
			$allowed[(int) $graph['local_graph_id']] = true;
		}
	}

	return array_values(array_filter($local_graph_ids, static fn (int $id) : bool => isset($allowed[$id])));
}

/**
 * Returns which of the given graphs the current user could manage after a change of the device
 * or graph template, by the rules that get_allowed_graphs() applies to a stored graph. It lets
 * a page refuse a change that would leave the user with a graph they may not open.
 *
 * @param array    $local_graph_ids   The graphs to change, or [0] for a new graph.
 * @param int|null $host_id           The new device, 0 for none, or null to keep the device.
 * @param int|null $graph_template_id The new graph template, 0 for none, or null to keep it.
 * @param bool     $copy              True to check a copy of each graph, which has no permission
 *                                    of its own yet, and not the graph itself.
 *
 * @return array The ids of the graphs the user could manage, in the given order.
 */
function get_manageable_graphs_after_change(array $local_graph_ids, ?int $host_id = null, ?int $graph_template_id = null, bool $copy = false) : array {
	$user_id         = (int) $_SESSION[SESS_USER_ID];
	$local_graph_ids = array_map(intval(...), array_values($local_graph_ids));

	if (!cacti_sizeof($local_graph_ids) || get_simple_graph_perms($user_id)) {
		return $local_graph_ids;
	}

	// a graph may keep a device that has no row, as get_allowed_graphs() lists it, but not move to one
	$sql_where = get_policy_where(read_config_option('graph_auth_method'), get_policies($user_id), 'WHERE (' . ($host_id === null ? 'h.id IS NULL' : 'gl.host_id = 0') . " OR (h.id > 0 AND h.deleted = ''))");
	$allowed   = [];

	foreach (array_chunk(array_unique($local_graph_ids), 1000) as $chunk) {
		if ($chunk === [0]) {
			$graphs = 'SELECT 0 AS id, 0 AS source_id, CAST(? AS UNSIGNED) AS host_id, CAST(? AS UNSIGNED) AS graph_template_id';
			$params = [(int) $host_id, (int) $graph_template_id];
		} else {
			[$in, $ids] = db_in_params($chunk);

			$graphs = 'SELECT ' . ($copy ? '0 AS id' : 'id') . ', id AS source_id, ' . ($host_id === null ? 'host_id' : 'CAST(? AS UNSIGNED)') . ' AS host_id, ' . ($graph_template_id === null ? 'graph_template_id' : 'CAST(? AS UNSIGNED)') . " AS graph_template_id
				FROM graph_local
				WHERE id IN ($in)";
			$params = [...array_filter([$host_id, $graph_template_id], is_int(...)), ...$ids];
		}

		$rows = db_fetch_assoc_prepared("SELECT gl.source_id
			FROM ($graphs) AS gl
			LEFT JOIN host AS h
			ON h.id = gl.host_id
			$sql_where", $params);

		if (cacti_sizeof($rows)) {
			foreach ($rows as $row) {
				$allowed[(int) $row['source_id']] = true;
			}
		}
	}

	return array_values(array_filter($local_graph_ids, static fn (int $id) : bool => isset($allowed[$id])));
}

/**
 * Returns which of the given devices the current user may use for a graph or data source. The
 * "Hide Disabled Devices" setting is a display choice and does not apply.
 *
 * is_device_allowed() finds a device through its graphs under Restrictive (2) and Graph
 * Template Based (4) graph permissions, so a device without a graph the user may view is not
 * allowed there. Device permission is enough here under Restrictive. Graph Template Based has
 * no device permissions to set, so there it only decides about a device without any graphs. A
 * user must not reach a device by adding a graph to it when they may not view the graphs it has.
 *
 * @param array $host_ids The devices to check.
 *
 * @return array The ids of the devices the user may use.
 */
function get_manageable_devices(array $host_ids) : array {
	$user_id  = (int) $_SESSION[SESS_USER_ID];
	$method   = (int) read_config_option('graph_auth_method');
	$host_ids = array_unique(array_filter(array_map(intval(...), $host_ids), static fn (int $id) : bool => $id > 0));
	$allowed  = [];

	foreach (array_chunk($host_ids, 1000) as $chunk) {
		$total_rows = -1;

		foreach (get_allowed_devices('h.id IN(' . implode(',', $chunk) . ')', '', '', $total_rows, $user_id, 0, [], false) as $host) {
			$allowed[] = (int) $host['id'];
		}
	}

	$host_ids = array_diff($host_ids, $allowed);

	if (cacti_sizeof($host_ids) && ($method === 2 || $method === 4)) {
		// Device Based rules without a graph to match leave the device permissions
		$policies = array_map(static fn (mixed $policy) : array => ['policy_graphs' => 2] + (array) $policy, get_policies($user_id));

		foreach (array_chunk($host_ids, 1000) as $chunk) {
			[$in, $params] = db_in_params($chunk);

			$sql_where = "WHERE h.deleted = '' AND h.id IN ($in)" .
				($method === 4 ? ' AND NOT EXISTS (SELECT 1 FROM graph_local AS hg WHERE hg.host_id = h.id)' : '');

			$hosts = db_fetch_assoc_prepared('SELECT h.id
				FROM host AS h
				INNER JOIN (SELECT 0 AS id) AS gl
				' . get_policy_where(3, $policies, $sql_where), $params);

			if (is_array($hosts)) {
				$allowed = array_merge($allowed, array_map(intval(...), array_column($hosts, 'id')));
			}
		}
	}

	return $allowed;
}

/**
 * Returns which of the given data sources the current user may manage. A data source of a
 * device needs permission for that device, and one without a device does not. The "Hide
 * Disabled Devices" setting is a display choice and does not apply, and a user without device
 * restrictions may also manage the data sources of a deleted device.
 *
 * @param array $local_data_ids The data sources to check.
 *
 * @return array The ids of the data sources the user may manage, in the given order. It is
 *               empty when their devices could not be read.
 */
function get_manageable_data_sources(array $local_data_ids) : array {
	$user_id        = (int) $_SESSION[SESS_USER_ID];
	$local_data_ids = array_values(array_filter(array_map(intval(...), $local_data_ids), static fn (int $id) : bool => $id > 0));

	if (!cacti_sizeof($local_data_ids) || get_simple_device_perms($user_id)) {
		return $local_data_ids;
	}

	$hosts = [];

	foreach (array_chunk(array_unique($local_data_ids), 1000) as $chunk) {
		[$in, $params] = db_in_params($chunk);

		$rows = db_fetch_assoc_prepared("SELECT id, host_id FROM data_local WHERE id IN ($in) AND host_id > 0", $params);

		if (!is_array($rows)) {
			return [];
		}

		foreach ($rows as $row) {
			$hosts[(int) $row['id']] = (int) $row['host_id'];
		}
	}

	$allowed = array_flip(get_manageable_devices($hosts));

	return array_values(array_filter($local_data_ids, static fn (int $id) : bool => !isset($hosts[$id]) || isset($allowed[$hosts[$id]])));
}

/**
 * Determines whether the current user is allowed to view a certain graph template
 *
 * @param int $graph_template_id The ID of the graph template to check.
 * @param int $user              The ID of the user to check permissions for. Defaults to 0.
 *
 * @return bool Returns true if the graph template is allowed for the user, false otherwise.
 */
function is_graph_template_allowed(int $graph_template_id, int $user = 0) : bool {
	$total_rows = -2;
	get_allowed_graph_templates('', '', '', $total_rows, $user, $graph_template_id);

	return ($total_rows > 0);
}

/**
 * Checks whether the current user may see an item of a tree, by the rules the tree navigation
 * uses to list it: the tree is published and allowed, a device is an allowed device and a branch
 * holds something the user may view. The branch check is answered from the visibility
 * that get_tree_visible_branches() keeps for the request, so a tree write or a permission
 * reset is seen by the next check.
 *
 * @param int $item_id The id of the tree item.
 *
 * @return bool True if the user may see the item, otherwise false.
 */
function is_tree_item_allowed(int $item_id) : bool {
	$item = db_fetch_row_prepared('SELECT gti.graph_tree_id, gti.parent, gti.host_id, gti.site_id
		FROM graph_tree_items AS gti
		INNER JOIN graph_tree AS gt
		ON gt.id = gti.graph_tree_id
		WHERE gti.id = ?
		AND gt.enabled = \'on\'',
		[$item_id]);

	if (!is_array($item) || !cacti_sizeof($item) || !is_tree_allowed($item['graph_tree_id'])) {
		$allowed = false;
	} elseif ($item['host_id'] > 0) {
		$allowed = is_device_allowed($item['host_id']);
	} elseif ($item['site_id'] > 0) {
		// a site is listed under any branch the user sees
		$allowed = $item['parent'] == 0 || !is_tree_branch_empty($item['graph_tree_id'], $item['parent']);
	} else {
		$allowed = !is_tree_branch_empty($item['graph_tree_id'], $item_id);
	}

	return $allowed;
}

/**
 * Returns a true or false as to whether or not a specific view type is allowed
 *   View options include 'show_tree', 'show_list', 'show_preview', 'graph_settings'
 *
 * @param string $view The view to check permissions for. Default is 'show_tree'.
 *
 * @return bool Returns true if the view is allowed for the user, false otherwise.
 */
function is_view_allowed(string $view = 'show_tree') : bool {
	$allowed_views = ['show_tree', 'show_list', 'show_preview', 'graph_settings'];

	if (!in_array($view, $allowed_views, true)) {
		cacti_log("WARNING: Invalid view parameter '$view' in is_view_allowed()", false, 'AUTH');

		return false;
	}

	if (!isset($_SESSION[SESS_USER_ID])) {
		return false;
	}

	if (db_table_exists('user_auth_group')) {
		$values = array_rekey(
			db_fetch_assoc_prepared("SELECT DISTINCT `$view`
				FROM user_auth_group AS uag
				INNER JOIN user_auth_group_members AS uagm
				ON uag.id = uagm.group_id
				WHERE uag.enabled = 'on'
				AND uagm.user_id = ?",
				[$_SESSION[SESS_USER_ID]]
			), $view, $view
		);

		if (isset($values[3])) {
			return false;
		}

		if (isset($values['on'])) {
			return true;
		}

		if (isset($values[2])) {
			return true;
		}
	}

	$value = db_fetch_cell_prepared("SELECT `$view`
		FROM user_auth
		WHERE id = ?",
		[$_SESSION[SESS_USER_ID]]
	);

	return ($value == 'on');
}

/**
 * Given a tree id and a branch id, check if it's empty
 *
 * A branch is not empty when it holds a graph, device or site with a device
 * the current user may view, directly or through any nested branch.
 *
 * @param int $tree_id The ID of the tree to check.
 * @param int $parent  The parent ID of the branch to check. Default is 0.
 *
 * @return bool Returns true if the branch is empty, false otherwise.
 */
function is_tree_branch_empty(int $tree_id, int $parent = 0) : bool {
	$visible = get_tree_visible_branches($tree_id);

	return !isset($visible[$parent]);
}

/**
 * Returns the branches of a tree that hold something the selected user may view
 *
 * The tree's items are read once and the graphs and devices they reference are
 * checked in batches against the user's permissions; every ancestor of a
 * visible leaf is then marked in memory. Only branches (items with neither a
 * graph nor a device) pass visibility on to their parent, as the per-branch
 * walk did. The result is kept for the rest of the request per user and set of
 * trees; reset_tree_visible_branches() drops it after a tree or permission change.
 *
 * @param int|int[] $tree_id One tree or the IDs in a report.
 * @param int       $user_id The selected user, defaulting to the session user.
 *
 * @return array<int, true> The non-empty branch ids; key 0 is the tree root.
 */
function get_tree_visible_branches(int|array $tree_id, int $user_id = 0) : array {
	$user_id  = $user_id ?: (int) ($_SESSION[SESS_USER_ID] ?? 0);
	$tree_ids = array_values(array_unique(array_map(intval(...), (array) $tree_id)));
	$items    = [];

	sort($tree_ids);

	$cache = &tree_visible_branches_cache();
	$key   = $user_id . ':' . implode(',', $tree_ids);

	if (isset($cache[$key])) {
		return $cache[$key];
	}

	foreach (array_chunk($tree_ids, 1000) as $chunk) {
		$rows = db_fetch_assoc_prepared('SELECT id, graph_tree_id, parent, local_graph_id, host_id, site_id
			FROM graph_tree_items
			WHERE graph_tree_id IN (' . implode(',', array_fill(0, cacti_sizeof($chunk), '?')) . ')',
			$chunk);

		$items = array_merge($items, is_array($rows) ? $rows : []);
	}

	$trees      = [];
	$parents    = [];
	$containers = [];
	$graphs     = [];
	$hosts      = [];
	$sites      = [];

	foreach ($items as $item) {
		$id = (int) $item['id'];

		$trees[$id]   = (int) $item['graph_tree_id'];
		$parents[$id] = (int) $item['parent'];

		if ($item['local_graph_id'] > 0) {
			$graphs[(int) $item['local_graph_id']] = true;
		}

		if ($item['host_id'] > 0) {
			$hosts[(int) $item['host_id']] = true;
		}

		if ($item['site_id'] > 0) {
			$sites[(int) $item['site_id']] = true;
		}

		if ($item['local_graph_id'] == 0 && $item['host_id'] == 0) {
			$containers[$id] = true;
		}
	}

	$allowed_graphs = [];

	if (cacti_sizeof($graphs)) {
		if (get_simple_graph_perms($user_id)) {
			$allowed_graphs = $graphs;
		} else {
			foreach (array_chunk(array_keys($graphs), 1000) as $chunk) {
				$total_rows = -1;

				foreach (get_allowed_graphs('gl.id IN(' . implode(',', $chunk) . ')', '', '', $total_rows, $user_id) as $graph) {
					$allowed_graphs[(int) $graph['local_graph_id']] = true;
				}
			}
		}
	}

	$site_hosts = [];

	foreach (array_chunk(array_keys($sites), 1000) as $site_ids) {
		$site_rows = db_fetch_assoc_prepared('SELECT id, site_id
			FROM host
			WHERE site_id IN (' . implode(',', array_fill(0, cacti_sizeof($site_ids), '?')) . ')',
			$site_ids);

		foreach ($site_rows as $row) {
			$site_hosts[(int) $row['id']] = (int) $row['site_id'];
			$hosts[(int) $row['id']]      = true;
		}
	}

	$allowed_hosts = [];

	if (cacti_sizeof($hosts)) {
		foreach (array_chunk(array_keys($hosts), 1000) as $chunk) {
			$total_rows = -1;

			foreach (get_allowed_devices('h.id IN(' . implode(',', $chunk) . ')', '', '', $total_rows, $user_id) as $host) {
				$allowed_hosts[(int) $host['id']] = true;
			}
		}
	}

	$allowed_sites = [];

	foreach ($site_hosts as $host_id => $site_id) {
		if (isset($allowed_hosts[$host_id])) {
			$allowed_sites[$site_id] = true;
		}
	}

	$visible = [];

	foreach ($items as $item) {
		if (!(($item['local_graph_id'] > 0 && isset($allowed_graphs[(int) $item['local_graph_id']]))
			|| ($item['host_id'] > 0 && isset($allowed_hosts[(int) $item['host_id']]))
			|| ($item['site_id'] > 0 && isset($allowed_sites[(int) $item['site_id']])))) {
			continue;
		}

		// stopping at an already visible branch also ends a stored parent cycle
		$branch = (int) $item['parent'];

		while (!isset($visible[$branch])) {
			if ($branch !== 0 && ($trees[$branch] ?? null) !== (int) $item['graph_tree_id']) {
				break;
			}

			$visible[$branch] = true;

			if ($branch == 0 || !isset($containers[$branch])) {
				break;
			}

			$branch = $parents[$branch];
		}
	}

	$cache[$key] = $visible;

	return $visible;
}

/**
 * Holds the visible branches that get_tree_visible_branches() worked out in
 * this request, keyed by user and set of trees
 *
 * @return array<string, array<int, true>>
 */
function &tree_visible_branches_cache() : array {
	static $cache = [];

	return $cache;
}

/**
 * Drops the visible branches kept for this request, so the next lookup reads
 * the tree and the permissions again. Tree writes and permission resets call it.
 */
function reset_tree_visible_branches() : void {
	$cache = &tree_visible_branches_cache();
	$cache = [];
}

/**
 * Clears the session caches of the current user's permissions and of the
 * settings derived from them, so the next lookup reads them again. The theme
 * and language are included because a User Group can supply them.
 */
function auth_clear_session_caches() : void {
	reset_tree_visible_branches();
	kill_session_var(SESS_USER_REALMS);
	kill_session_var(OPTIONS_USER);
	kill_session_var(OPTIONS_WEB);
	kill_session_var(SESS_AUTH_NAMES);
	kill_session_var(SESS_TREE_PERMS);
	kill_session_var(SESS_SIMPLE_PERMS);
	kill_session_var(SESS_SIMPLE_TEMPLATE_PERMS);
	kill_session_var('selected_theme');
	kill_session_var(SESS_USER_LANGUAGE);
}

/**
 * Given a realm and a user, check their permissions if the
 *   admin changed a users settings, setup the case to redirect by clearing
 *   session variables so that when an admin makes a change, the user does not
 *   have to login again to receive them.
 *
 * @param int      $realm      The realm to check permissions for.
 * @param int|bool $check_user Optional. The user ID to check permissions for. If false, checks the current session user.
 *
 * @return bool True if the user has permission to access the realm, false otherwise.
 */
function is_realm_allowed(int $realm, int|bool $check_user = false) : bool {
	global $config;

	// if we are only checking another users permission, don't check cache
	if ($check_user == false) {
		// user is not set, no permissions
		if (!isset($_SESSION[SESS_USER_ID])) {
			return false;
		}

		// check to see if the admin invalidated a permission
		if (!is_user_perms_valid($_SESSION[SESS_USER_ID])) {
			if (db_table_exists('user_auth_cache')) {
				$enabled = db_fetch_cell_prepared('SELECT enabled
					FROM user_auth
					WHERE id = ?',
					[$_SESSION[SESS_USER_ID]]);

				if ($enabled == '' && get_guest_account() !== $_SESSION[SESS_USER_ID]) {
					db_execute_prepared('DELETE FROM user_auth_cache
						WHERE user_id = ?',
						[$_SESSION[SESS_USER_ID]]);

					kill_session_var(SESS_USER_ID);
					auth_clear_session_caches();

					print '<span style="display:none;">cactiLoginSuspend</span>';

					exit;
				} else {
					auth_clear_session_caches();
				}

				print '<span style="display:none;">cactiRedirect</span>';

				exit;
			} else {
				auth_clear_session_caches();
			}
		}

		// if the permission is already valid, the session variable will be set
		if (isset($_SESSION[SESS_USER_REALMS][$realm])) {
			return $_SESSION[SESS_USER_REALMS][$realm];
		}

		$user_id = $_SESSION[SESS_USER_ID];
	} else {
		$user_id = $check_user;
	}

	/**
	 * check the permissions from the table, should only happen once per login
	 * of after a permission change by the administrator.
	 */
	if (cacti_version_compare($config['cacti_db_version'], '1.0.0', '>=')) {
		$user_realm = db_fetch_cell_prepared("SELECT realm_id
			FROM user_auth_realm
			WHERE user_id = ?
			AND realm_id = ?
			UNION
			SELECT realm_id
			FROM user_auth_group_realm AS uagr
			INNER JOIN user_auth_group AS uag
			ON uag.id = uagr.group_id
			INNER JOIN user_auth_group_members AS uagm
			ON uag.id = uagm.group_id
			WHERE uag.enabled = 'on'
			AND uagr.realm_id = ?
			AND uagm.user_id = ?",
			[$user_id, $realm, $realm, $user_id]);
	} else {
		$user_realm = db_fetch_cell_prepared('SELECT realm_id
			FROM user_auth_realm
			WHERE user_id = ?
			AND realm_id = ?',
			[$user_id, $realm]);
	}

	if (!empty($user_realm)) {
		if ($check_user == false) {
			$_SESSION[SESS_USER_REALMS][$realm] = true;
		} else {
			return true;
		}
	} else {
		if ($check_user == false) {
			$_SESSION[SESS_USER_REALMS][$realm] = false;
		} else {
			return false;
		}
	}

	return $_SESSION[SESS_USER_REALMS][$realm];
}

/**
 * One place to ask whether a user may use a realm or see an object.
 *
 * The answer comes from the existing is_*_allowed() policy functions, which
 * stay unchanged for plugins; this only routes the request and denies what it
 * does not recognize, so a typo in a permission name fails closed.
 *
 * @param string   $permission One of 'realm', 'graph', 'tree', 'device' or 'graph_template'.
 * @param int      $id         The realm or object id. Must be positive.
 * @param int|bool $user_id    A positive user id, or 0 for the current session user.
 *
 * @return bool True only when the policy function grants the permission.
 */
function auth_authorize(string $permission, int $id, int|bool $user_id = 0) : bool {
	// A bool is refused rather than coerced: callers do not declare strict_types,
	// and true would otherwise check user 1. An id below 1 never names a single
	// object: is_graph_allowed(0) asks whether any graph is visible, and
	// is_tree_allowed() treats user -1 as unrestricted.
	if (is_bool($user_id) || $user_id < 0 || $id < 1) {
		return false;
	}

	switch ($permission) {
		case 'realm':
			return is_realm_allowed($id, $user_id > 0 ? $user_id : false);
		case 'graph':
			return is_graph_allowed($id, $user_id);
		case 'tree':
			return is_tree_allowed($id, $user_id);
		case 'device':
			return is_device_allowed($id, $user_id);
		case 'graph_template':
			return is_graph_template_allowed($id, $user_id);
	}

	cacti_log(sprintf("WARNING: Unknown permission '%s' denied in auth_authorize()", $permission), false, 'AUTH');

	return false;
}

/**
 * Get the permitted tree branch data available to the user
 *
 * @param int  $tree_id   The ID of the tree.
 * @param int  $parent_id The ID of the parent node.
 * @param bool $editing   Whether the user is in editing mode (default: false).
 * @param int  $user_id   The ID of the user (default: 0).
 *
 * @return array The list of allowed tree items.
 */
function get_allowed_tree_level(int  $tree_id, int  $parent_id, bool $editing = false, int  $user_id = 0) : array {
	$items = db_fetch_assoc_prepared('SELECT gti.id, gti.title, gti.host_id,
		gti.site_id, gti.local_graph_id, gti.host_grouping_type,
		h.description AS hostname, s.name AS sitename
		FROM graph_tree_items AS gti
		INNER JOIN graph_tree AS gt
		ON gt.id = gti.graph_tree_id
		LEFT JOIN host AS h
		ON h.id = gti.host_id
		LEFT JOIN sites AS s
		ON s.id = gti.site_id
		WHERE gti.graph_tree_id = ?
		AND gti.parent = ?
		ORDER BY gti.position ASC',
		[$tree_id, $parent_id]);

	if (!$editing) {
		$i = 0;

		if (cacti_sizeof($items)) {
			foreach ($items as $item) {
				if ($item['host_id'] > 0) {
					if (!is_device_allowed($item['host_id'], $user_id)) {
						unset($items[$i]);
					}
				} elseif ($item['local_graph_id'] > 0) {
					if (!is_graph_allowed($item['local_graph_id'], $user_id)) {
						unset($items[$i]);
					}
				}

				$i++;
			}
		}
	}

	return $items;
}

/**
 * Gathers items and statistics of those items that are permitted on the tree specified
 *
 * @param int    $tree_id    The ID of the tree to retrieve content for.
 * @param int    $parent     The parent ID to filter the tree content. Default is 0.
 * @param string $sql_where  Additional SQL WHERE conditions. Default is an empty string.
 * @param string $sql_order  SQL ORDER BY clause. Default is an empty string.
 * @param string $sql_limit  SQL LIMIT clause. Default is an empty string.
 * @param int    $total_rows Reference to a variable to store the total number of rows. Default is 0.
 * @param int    $user_id    The ID of the user to filter the allowed trees. Default is 0.
 * @param array  $sql_params Values bound to the placeholders in $sql_where, in order.
 *
 * @return array - An array of allowed tree content.
 */
function get_allowed_tree_content(int $tree_id, int $parent = 0, string $sql_where = '', string $sql_order = '', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, array $sql_params = []) : array {
	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($sql_where !== '') {
		$sql_where = 'WHERE gti.local_graph_id=0
			AND gti.parent = ?
			AND gti.graph_tree_id = ?
			AND (' . $sql_where . ')';
	} else {
		$sql_where = 'WHERE gti.local_graph_id=0
			AND gti.parent = ?
			AND gti.graph_tree_id = ?';
	}

	$sql_params = array_merge([$parent, $tree_id], $sql_params);

	$trees = array_rekey(
		get_allowed_trees(false, false, '', '', '', $total_rows, $user_id),
		'id', 'name'
	);

	$hierarchy = [];

	if (!cacti_sizeof($trees)) {
		return [];
	}

	if ($tree_id > 0) {
		if (!isset($trees[$tree_id])) {
			return [];
		}

		[$tree_in, $tree_params] = db_in_params(array_keys($trees));

		$sql_where .= " AND gt.enabled = 'on' AND gt.id IN ($tree_in)";
		$sql_params = array_merge($sql_params, $tree_params);

		$hierarchy = db_fetch_assoc_prepared("SELECT gti.graph_tree_id AS tree_id, gti.id, gti.title, gti.host_id, gti.site_id,
			gti.local_graph_id, gti.host_grouping_type, h.description AS hostname, s.name AS sitename
			FROM graph_tree_items AS gti
			INNER JOIN graph_tree AS gt
			ON gt.id = gti.graph_tree_id
			LEFT JOIN host AS h
			ON h.id = gti.host_id
			LEFT JOIN sites AS s
			ON gti.site_id=s.id
			$sql_where
			ORDER BY gti.position",
			$sql_params);
	} else {
		[$tree_in, $tree_params] = db_in_params(array_keys($trees));

		$hierarchy = db_fetch_assoc_prepared("SELECT gt.id AS tree_id, '0' AS id, gt.name AS title, '0' AS host_id, '0' AS site_id,
			'0' AS local_graph_id, '1' AS host_grouping_type, '' AS hostname, '' AS sitename
			FROM graph_tree AS gt
			WHERE enabled='on'
			AND gt.id IN ($tree_in)
			ORDER BY gt.sequence",
			$tree_params);
	}

	$new_hierarchy = [];
	$visible       = [];

	if (cacti_sizeof($hierarchy)) {
		foreach ($hierarchy as $h) {
			$h_tree = (int) $h['tree_id'];

			// one read per tree answers every branch of this listing
			if ($h['host_id'] == 0 && $h['site_id'] == 0) {
				$visible[$h_tree] ??= get_tree_visible_branches($h_tree, $user_id);
			}

			if ($h['host_id'] > 0) {
				if (is_device_allowed($h['host_id'], $user_id)) {
					$new_hierarchy[] = $h;
				}
			} elseif ($h['id'] == 0) {
				// The permitted tree list is already scoped to the selected user.
				// Only consult the session tree cache for the signed-in user.
				$session_view = $user_id === 0 || $user_id === (int) ($_SESSION[SESS_USER_ID] ?? 0);

				if (isset($trees[$h_tree], $visible[$h_tree][0]) && (!$session_view || is_tree_allowed($h_tree, $user_id))) {
					$new_hierarchy[] = $h;
				}
			} elseif ($h['site_id'] > 0) {
				$new_hierarchy[] = $h;
			} elseif (isset($visible[$h_tree][(int) $h['id']])) {
				$new_hierarchy[] = $h;
			}
		}
	}

	return $new_hierarchy;
}

/**
 * Searches both the users and the users groups and returns a policy
 * array to be used for determining object permissions.
 *
 * @param int $user_id The ID of the user for whom to retrieve policies.
 *
 * @return array - An array of policies
 */
function get_policies(int $user_id) : array {
	// get policies for all user groups
	$policies = db_fetch_assoc_prepared("SELECT uag.id, 'group' AS type, uag.name,
		uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates, uag.policy_trees
		FROM user_auth_group AS uag
		INNER JOIN user_auth_group_members AS uagm
		ON uag.id = uagm.group_id
		WHERE uag.enabled = 'on'
		AND uagm.user_id = ?",
		[$user_id]);

	// get policies for the user
	$policies[] = db_fetch_row_prepared("SELECT id, 'user' AS type, 'user' AS name,
		policy_graphs, policy_hosts, policy_graph_templates, policy_trees
		FROM user_auth
		WHERE id = ?",
		[$user_id]);

	return $policies;
}

/**
 * Returns the graphs that are permitted at the branch/leaf id specified
 *
 * @param int    $tree_id    The ID of the tree.
 * @param int    $leaf_id    The ID of the leaf (default is 0).
 * @param string $sql_where  Additional SQL WHERE conditions (default is '').
 * @param string $sql_order  SQL ORDER BY clause (default is 'gti.position').
 * @param string $sql_limit  SQL LIMIT clause (default is '').
 * @param int    $total_rows Reference to a variable to store the total number of rows (default is 0).
 * @param int    $user_id    The ID of the user (default is 0).
 * @param array  $sql_params Values bound to the placeholders in $sql_where, in order.
 *
 * @return array - An array of allowed tree header graphs.
 */
function get_allowed_tree_header_graphs(int $tree_id, int $leaf_id = 0, string $sql_where = '', string $sql_order = 'gti.position', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, array $sql_params = []) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	if ($user_id == -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id == 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return [];
		}
	}

	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($sql_where != '') {
		$sql_where = " AND ($sql_where)";
	}

	$sql_where  = 'WHERE (gti.graph_tree_id = ? AND gti.parent = ?)' . $sql_where;
	$sql_params = array_merge([$tree_id, $leaf_id], $sql_params);

	if (read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	$graph_auth_method = read_config_option('graph_auth_method');

	// get policies for all groups and user
	$policies = get_policies($user_id);

	$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);

	$graphs = db_fetch_assoc_prepared("SELECT gti.id, gti.title, gtg.local_graph_id, h.description,
		gt.name AS template_name, gtg.title_cache, gtg.width, gtg.height, gl.host_id, h.disabled,
		gl.snmp_index, gl.snmp_query_id
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id = gtg.local_graph_id
		INNER JOIN graph_tree_items AS gti
		ON gti.local_graph_id = gl.id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	$sql = "SELECT COUNT(*)
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id = gtg.local_graph_id
		INNER JOIN graph_tree_items AS gti
		ON gti.local_graph_id = gl.id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		$sql_where";

	$total_rows = get_total_row_data($user_id, $sql, $sql_params, 'graph');

	return is_array($graphs) ? $graphs : [];
}

/**
 * Returns the graphs that are permitted by the user.  Used for table displays
 *   where users will view the graphs that they are permitted to access
 *
 * @param string $sql_where The SQL where when searching for specific content
 * @param mixed  $sql_order The SQL Order clause to use for the sorting of graphs, if using order by
 *                          Data source, the following must be passed in an array
 *
 *                      array(
 *                          'data_source' => 'traffic_in',
 *                          'order'       => 'asc'|'desc',
 *                          'start_time'  => unix_timestamp,
 *                          'end_time'    => unix_timestamp,
 *                          'cf'          => avg (0) | max (1)
 *                          'measure'     => average | peak | sum | p25n | p50n | p75n | p90n | p95n
 *                      )
 *
 * @param string $sql_limit     SQL LIMIT clause.
 * @param int    &$total_rows   Reference to a variable to store the total number of rows.
 * @param int    $user_id       User ID for which to retrieve the graphs.
 * @param int    $graph_id      Specific graph ID to retrieve.
 * @param array  $sql_params    Values bound to the placeholders in $sql_where, in order.
 * @param bool   $hide_disabled False to include graphs of disabled devices even when the user hides them.
 *
 * @return array An array of allowed graphs.
 */
function get_allowed_graphs(string $sql_where = '', mixed $sql_order = 'gtg.title_cache', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $graph_id = 0, array $sql_params = [], bool $hide_disabled = true) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($user_id == -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id == 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return [];
		}
	}

	if ($sql_limit != '') {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	$sql_order_join   = '';
	$sql_join_params  = [];

	if (is_array($sql_order)) {
		require_once(CACTI_PATH_LIBRARY . '/dsstats.php');
		require_once(CACTI_PATH_LIBRARY . '/html_utility.php');

		$table = dsstats_get_best_partition($sql_order['start_time'], $sql_order['end_time']);

		if ($table != '' && $sql_order['data_source'] != '') {
			if ($sql_order['cf'] == 'avg') {
				$cf = 0;
			} elseif ($sql_order['cf'] == 'max') {
				$cf = 1;
			} else {
				$cf = 0;
			}

			$sql_order_join = "INNER JOIN
			(
				SELECT DISTINCT gti.local_graph_id, ot.*
				FROM graph_templates_item AS gti
				INNER JOIN data_template_rrd AS dtr
				ON gti.task_item_id = dtr.id
				INNER JOIN $table AS ot
				ON dtr.local_data_id = ot.local_data_id
				WHERE ot.rrd_name = ?
				AND ot.cf = ?
			) AS rs
			ON gl.id = rs.local_graph_id";

			$sql_join_params = [$sql_order['data_source'], $cf];

			$sql_order = get_dsstats_order_string($sql_order);
		} elseif ($sql_order['data_source'] == '') {
			cacti_log('WARNING: Graph Order missing Data Source name for ordering.', false, 'AUTH');
			cacti_log('ORDER, DETAIL: ' . json_encode($sql_order), false, 'AUTH');
		} else {
			cacti_log('WARNING: Graph Order unable to determine table for ordering.', false, 'AUTH');
			cacti_log('ORDER DETAIL: ' . json_encode($sql_order), false, 'AUTH');
		}
	} elseif ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	$sql_order = is_string($sql_order) ? $sql_order : '';

	if ($graph_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : ' ') . ' gl.id = ?';
		$sql_params[] = $graph_id;
	}

	if ($hide_disabled && read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) AND $sql_where";
	} else {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL)";
	}

	// see if permissions are simple
	$simple_perms = get_simple_graph_perms($user_id);

	// in case we need to review get the graph_auth_method
	$graph_auth_method = read_config_option('graph_auth_method');

	// get policies for all groups and user
	$policies = get_policies($user_id);

	if (!$simple_perms) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	// the order join precedes the WHERE clause, so its values bind first
	$sql_params = array_merge($sql_join_params, $sql_params);

	$graphs = db_fetch_assoc_prepared("SELECT gtg.local_graph_id, h.description, gt.name AS template_name,
		gtg.title_cache, gtg.width, gtg.height, gl.snmp_index, gl.snmp_query_id, gl.host_id, h.disabled,
		IF(gl.graph_template_id = 0, 0, IF(gl.snmp_query_id = 0, 2, 1)) AS graph_source,
		s.id AS site_id, s.name AS site_name, h.location
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id = gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		LEFT JOIN sites AS s
		ON h.site_id = s.id
		$sql_order_join
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	$sql = "SELECT COUNT(*)
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id = gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		LEFT JOIN sites AS s
		ON h.site_id = s.id
		$sql_order_join
		$sql_where";

	if ($graph_id == 0) {
		$total_rows = get_total_row_data($user_id, $sql, $sql_params, 'graph');
	} else {
		$total_rows = db_fetch_cell_prepared($sql, $sql_params);
	}

	return is_array($graphs) ? $graphs : [];
}

/**
 * Returns the aggregate graphs that are permitted by the user.
 *   Used for table displays where users will view the graphs that they are permitted to access
 *
 * @param string $sql_where   Additional SQL WHERE conditions.
 * @param string $sql_order   SQL ORDER BY clause.
 * @param string $sql_limit   SQL LIMIT clause.
 * @param int    &$total_rows Reference to a variable to store the total number of rows.
 * @param int    $user_id     The ID of the user.
 * @param int    $graph_id    The ID of the graph.
 * @param array  $sql_params  Values bound to the placeholders in $sql_where, in order.
 *
 * @return array The list of allowed aggregate graphs.
 */
function get_allowed_aggregate_graphs(string $sql_where = '', string $sql_order = 'gtg.title_cache', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $graph_id = 0, array $sql_params = []) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($user_id == -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id == 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return [];
		}
	}

	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($graph_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : ' ') . ' gl.id = ?';
		$sql_params[] = $graph_id;
	}

	if (read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) AND $sql_where";
	} else {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL)";
	}

	// see if permissions are simple
	$simple_perms = get_simple_graph_perms($user_id);

	// in case we need to review get the graph_auth_method
	$graph_auth_method = read_config_option('graph_auth_method');

	// get policies for all groups and user
	$policies = get_policies($user_id);

	if (!$simple_perms) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	$graphs = db_fetch_assoc_prepared("SELECT gtg.local_graph_id, '' AS description, gt.name AS template_name,
		gtg.title_cache, gtg.width, gtg.height, gl.snmp_index, gl.snmp_query_id, gl.host_id, h.disabled
		FROM graph_templates_graph AS gtg
		INNER JOIN (
			SELECT ag.local_graph_id AS id, gl.host_id, gl.graph_template_id,
			gl.snmp_query_id, gl.snmp_query_graph_id, gl.snmp_index
			FROM aggregate_graphs AS ag
			INNER JOIN aggregate_graphs_items AS agi
			ON ag.id=agi.aggregate_graph_id
			INNER JOIN graph_local AS gl
			ON gl.id=agi.local_graph_id
		) AS gl
		ON gl.id=gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id=gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id=gl.host_id
		$sql_where
		GROUP BY gtg.local_graph_id
		$sql_order
		$sql_limit",
		$sql_params);

	$sql = "SELECT COUNT(DISTINCT gl.id)
		FROM graph_templates_graph AS gtg
		INNER JOIN (
			SELECT ag.local_graph_id AS id, gl.host_id, gl.graph_template_id,
			gl.snmp_query_id, gl.snmp_query_graph_id, gl.snmp_index
			FROM aggregate_graphs AS ag
			INNER JOIN aggregate_graphs_items AS agi
			ON ag.id=agi.aggregate_graph_id
			INNER JOIN graph_local AS gl
			ON gl.id=agi.local_graph_id
		) AS gl
		ON gl.id=gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id=gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id=gl.host_id
		$sql_where";

	$total_rows = get_total_row_data($user_id, $sql, $sql_params, 'aggregate_graph');

	return is_array($graphs) ? $graphs : [];
}

/**
 * Returns a boolean true or false if the user was never restricted: the user,
 *   or one of the user's enabled groups, has a Graph, Tree, Device and Graph
 *   Template policy of Allow with no exceptions of those types.  Policies
 *   combine as get_policies() and get_policy_where() combine them, so one such
 *   policy grants every object under every graph permission method, and
 *   callers may skip get_policy_where().
 *
 * @param int $user_id The ID of the user whose permissions are being checked.
 *
 * @return bool True if the user has fully simple permissions, false otherwise.
 */
function get_fully_simple_perms(int $user_id) : bool {
	$user_simple = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM user_auth AS ua
		WHERE ua.id = ?
		AND ua.policy_graphs = 1
		AND ua.policy_trees = 1
		AND ua.policy_hosts = 1
		AND ua.policy_graph_templates = 1
		AND NOT EXISTS (
			SELECT 1
			FROM user_auth_perms AS uap
			WHERE uap.user_id = ua.id
			AND uap.type IN (1, 2, 3, 4)
		)',
		[$user_id]);

	if ($user_simple > 0) {
		return true;
	}

	$group_simple = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM user_auth_group AS uag
		INNER JOIN user_auth_group_members AS uagm
		ON uagm.group_id = uag.id
		WHERE uagm.user_id = ?
		AND uag.enabled = 'on'
		AND uag.policy_graphs = 1
		AND uag.policy_trees = 1
		AND uag.policy_hosts = 1
		AND uag.policy_graph_templates = 1
		AND NOT EXISTS (
			SELECT 1
			FROM user_auth_group_perms AS uagp
			WHERE uagp.group_id = uag.id
			AND uagp.type IN (1, 2, 3, 4)
		)",
		[$user_id]);

	return $group_simple > 0;
}

/**
 * Returns a boolean true or false if the user has full access to
 *   all devices in the system.  This function is used to shortcut complex queries that may
 *   take multiple seconds to return an answer.
 *
 * @param int $user The user ID to check permissions for.
 *
 * @return bool True if the user has simple device permissions, false otherwise.
 */
function get_simple_device_perms(int $user) : bool {
	/*
	 * Device access alone grants every Device only under Permissive (1) and
	 * Device Based (3) graph permissions. Restrictive (2) and Graph Template
	 * Based (4) also depend on Graph and Graph Template access, so there only
	 * a user who was never restricted skips get_policy_where().
	 */
	$graph_auth_method = (int) read_config_option('graph_auth_method');

	if ($graph_auth_method !== 1 && $graph_auth_method !== 3) {
		return get_fully_simple_perms($user);
	}

	$policy_hosts = db_fetch_cell_prepared('SELECT policy_hosts
		FROM user_auth
		WHERE id = ?',
		[$user]);

	$perm_count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM user_auth_perms
		WHERE user_id = ?
		AND type = 3',
		[$user]);

	// a failed query returns false, which must not count as no exceptions
	if ($policy_hosts == 1 && $perm_count !== false && $perm_count == 0) {
		return true;
	} else {
		// a group without Device exceptions has no user_auth_group_perms rows
		$policies = db_fetch_assoc_prepared("SELECT uag.policy_hosts, COUNT(uagp.item_id) AS exceptions
			FROM user_auth_group AS uag
			INNER JOIN user_auth_group_members AS uagm
			ON uagm.group_id = uag.id
			LEFT JOIN user_auth_group_perms AS uagp
			ON uagp.group_id = uag.id
			AND uagp.type = 3
			WHERE uag.enabled = 'on'
			AND uagm.user_id = ?
			GROUP BY uag.id, uag.policy_hosts",
			[$user]);

		if (cacti_sizeof($policies)) {
			foreach ($policies as $p) {
				if ($p['policy_hosts'] == 1 && $p['exceptions'] == 0) {
					return true;
				}
			}
		}

		return false;
	}
}

/**
 * Returns a boolean true or false if the user has full access to
 *   all graphs in the system.  This function is used to shortcut complex queries that may
 *   take multiple seconds to return an answer.
 *
 * @param int $user_id The ID of the user whose permissions are being retrieved.
 *
 * @return bool True if the user has simple graph permissions, false otherwise.
 */
function get_simple_graph_perms(int $user_id) : bool {
	// cache per user, as a caller may ask about a user other than the session user
	if (!isset($_SESSION[SESS_SIMPLE_PERMS]) || !is_array($_SESSION[SESS_SIMPLE_PERMS])) {
		$_SESSION[SESS_SIMPLE_PERMS] = [];
	} elseif (isset($_SESSION[SESS_SIMPLE_PERMS][$user_id])) {
		return (bool) $_SESSION[SESS_SIMPLE_PERMS][$user_id];
	}

	$policy_graphs = db_fetch_cell_prepared('SELECT policy_graphs
		FROM user_auth
		WHERE id = ?',
		[$user_id]);

	$perm_count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM user_auth_perms
		WHERE user_id = ?
		AND type = 1',
		[$user_id]);

	// a failed query returns false, which must not count as no exceptions
	if ($policy_graphs == 1 && $perm_count !== false && $perm_count == 0) {
		$_SESSION[SESS_SIMPLE_PERMS][$user_id] = true;

		return true;
	} else {
		// a group without Graph exceptions has no user_auth_group_perms rows
		$policies = db_fetch_assoc_prepared("SELECT uag.policy_graphs, COUNT(uagp.item_id) AS exceptions
			FROM user_auth_group AS uag
			INNER JOIN user_auth_group_members AS uagm
			ON uagm.group_id = uag.id
			LEFT JOIN user_auth_group_perms AS uagp
			ON uagp.group_id = uag.id
			AND uagp.type = 1
			WHERE uag.enabled = 'on'
			AND uagm.user_id = ?
			GROUP BY uag.id, uag.policy_graphs",
			[$user_id]);

		if (cacti_sizeof($policies)) {
			foreach ($policies as $p) {
				if ($p['policy_graphs'] == 1 && $p['exceptions'] == 0) {
					$_SESSION[SESS_SIMPLE_PERMS][$user_id] = true;

					return true;
				}
			}
		}

		// ask again next time when one of the queries failed
		if ($policy_graphs !== false && $perm_count !== false && $policies !== false) {
			$_SESSION[SESS_SIMPLE_PERMS][$user_id] = false;
		}

		return false;
	}
}

/**
 * Returns a boolean true or false if the user has full access to
 *   all graphs templates in the system.  This function is used to shortcut complex queries that may
 *   take multiple seconds to return an answer.
 *
 * @param int $user_id The ID of the user whose permissions are being retrieved.
 *
 * @return bool True if the user has simple graph template permissions, false otherwise.
 */
function get_simple_graph_template_perms(int $user_id) : bool {
	// cache per user, as a caller may ask about a user other than the session user
	if (!isset($_SESSION[SESS_SIMPLE_TEMPLATE_PERMS]) || !is_array($_SESSION[SESS_SIMPLE_TEMPLATE_PERMS])) {
		$_SESSION[SESS_SIMPLE_TEMPLATE_PERMS] = [];
	} elseif (isset($_SESSION[SESS_SIMPLE_TEMPLATE_PERMS][$user_id])) {
		return (bool) $_SESSION[SESS_SIMPLE_TEMPLATE_PERMS][$user_id];
	}

	$policy_graph_templates = db_fetch_cell_prepared('SELECT policy_graph_templates
		FROM user_auth
		WHERE id = ?',
		[$user_id]);

	$perm_count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM user_auth_perms
		WHERE user_id = ?
		AND type = 4',
		[$user_id]);

	// a failed query returns false, which must not count as no exceptions
	if ($policy_graph_templates == 1 && $perm_count !== false && $perm_count == 0) {
		$_SESSION[SESS_SIMPLE_TEMPLATE_PERMS][$user_id] = true;

		return true;
	} else {
		// a group without Graph Template exceptions has no user_auth_group_perms rows
		$policies = db_fetch_assoc_prepared("SELECT uag.policy_graph_templates, COUNT(uagp.item_id) AS exceptions
			FROM user_auth_group AS uag
			INNER JOIN user_auth_group_members AS uagm
			ON uagm.group_id = uag.id
			LEFT JOIN user_auth_group_perms AS uagp
			ON uagp.group_id = uag.id
			AND uagp.type = 4
			WHERE uag.enabled = 'on'
			AND uagm.user_id = ?
			GROUP BY uag.id, uag.policy_graph_templates",
			[$user_id]);

		if (cacti_sizeof($policies)) {
			foreach ($policies as $p) {
				if ($p['policy_graph_templates'] == 1 && $p['exceptions'] == 0) {
					$_SESSION[SESS_SIMPLE_TEMPLATE_PERMS][$user_id] = true;

					return true;
				}
			}
		}

		// ask again next time when one of the queries failed
		if ($policy_graph_templates !== false && $perm_count !== false && $policies !== false) {
			$_SESSION[SESS_SIMPLE_TEMPLATE_PERMS][$user_id] = false;
		}

		return false;
	}
}

/**
 * Returns the list of Graph Templates that the user is allowed to access.
 *   This function is generally intended for both listbox and table displays.
 *
 * @param string   $sql_where         Additional SQL WHERE conditions.
 * @param string   $sql_order         SQL ORDER BY clause.
 * @param string   $sql_limit         SQL LIMIT clause.
 * @param int|null &$total_rows       Reference to the total number of rows.
 * @param int      $user_id           User ID to check permissions for.
 * @param int      $graph_template_id Specific graph template ID to filter by.
 * @param array    $sql_params        Values bound to the placeholders in $sql_where, in order.
 *
 * @return array List of allowed graph templates.
 */
function get_allowed_graph_templates(string $sql_where = '', string $sql_order = 'gt.name', string $sql_limit = '', int|null &$total_rows = 0, int $user_id = 0, int $graph_template_id = 0, array $sql_params = []) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($user_id == -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($user_id == 0) {
		if (isset($_SESSION[SESS_USER_ID])) {
			$user_id = $_SESSION[SESS_USER_ID];
		} else {
			return [];
		}
	}

	// For timing
	$start = microtime(true);

	$init_rows = $total_rows;

	$templates = [];

	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($graph_template_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : ' ') . '(gl.graph_template_id = ?)';
		$sql_params[] = $graph_template_id;
	}

	$sql_where = 'WHERE ' . ($sql_where != '' ? $sql_where . ' AND ' : ' ') . '(gt.id IS NOT NULL) ';

	// see if permissions are simple
	$simple_perms = get_simple_graph_perms($user_id);

	// in case we need to review get the graph_auth_method
	$graph_auth_method = read_config_option('graph_auth_method');

	// get policies for all groups and user
	$policies = get_policies($user_id);

	// short circuit if we don't have a user
	if ($user_id == 0) {
		return [];
	}

	if (!$simple_perms) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	if ($total_rows != -2) {
		$templates = db_fetch_assoc_prepared("SELECT gt.id, gt.name, COUNT(*) AS graphs
			FROM graph_local AS gl
			LEFT JOIN graph_templates AS gt
			ON gt.id = gl.graph_template_id
			LEFT JOIN host AS h
			ON h.id = gl.host_id
			$sql_where
			GROUP BY gl.graph_template_id
			$sql_order
			$sql_limit",
			$sql_params);
	}

	if ($total_rows >= 0 || $total_rows == -2) {
		$sql = "SELECT COUNT(DISTINCT gl.graph_template_id) AS id
			FROM graph_local AS gl
			LEFT JOIN graph_templates AS gt
			ON gt.id = gl.graph_template_id
			LEFT JOIN host AS h
			ON h.id = gl.host_id
			$sql_where";

		if ($graph_template_id === 0) {
			$total_rows = get_total_row_data($user_id, $sql, $sql_params, 'graph');
		} else {
			$total_rows = db_fetch_cell_prepared($sql, $sql_params);
		}
	}

	// For timing
	$end = microtime(true);

	cacti_log(sprintf('The Get Templates total time was %4.2f', $end - $start), false, 'AUTH', POLLER_VERBOSITY_DEBUG);

	if (!is_array($templates)) {
		$templates = [];
	}

	return $templates;
}

/**
 * Parse the policies in order to visually display user permissions
 *
 * @param array $policies The list of user and group policies.  Will be reversed to show user permissions first.
 *
 * @return array An associative array containing both $sql_select and $sql_join
 */
function get_policy_join_select(array $policies) : array {
	$sql_join   = '';
	$sql_select = '';

	$i = 1;
	$j = 1;

	foreach ($policies as $p) {
		$sql_join .= 'LEFT JOIN (SELECT * FROM user_auth_' . ($p['type'] == 'user' ? '' : 'group_') . 'perms WHERE ' . $p['type'] . '_id = ' . $p['id'] . ") AS uap$j ON (gl.id = uap$j.item_id AND uap$j.type = 1) ";
		$sql_select .= ($sql_select !== '' ? ', ' : '') . "uap$j." . $p['type'] . "_id AS graph$i";
		$j++;

		$sql_join .= 'LEFT JOIN (SELECT * FROM user_auth_' . ($p['type'] == 'user' ? '' : 'group_') . 'perms WHERE ' . $p['type'] . '_id = ' . $p['id'] . ") AS uap$j ON (gl.host_id = uap$j.item_id AND uap$j.type = 3) ";
		$sql_select .= ($sql_select !== '' ? ', ' : '') . "uap$j." . $p['type'] . "_id AS device$i";
		$j++;

		$sql_join .= 'LEFT JOIN (SELECT * FROM user_auth_' . ($p['type'] == 'user' ? '' : 'group_') . 'perms WHERE ' . $p['type'] . '_id = ' . $p['id'] . ") AS uap$j ON (gl.graph_template_id = uap$j.item_id AND uap$j.type = 4) ";
		$sql_select .= ($sql_select !== '' ? ', ' : '') . "uap$j." . $p['type'] . "_id AS template$i";
		$j++;

		$i++;
	}

	// callers append the select after a comma, so a disabled group, which has no policy, still needs a column
	if ($sql_select === '') {
		$sql_select = 'NULL AS graph1';
	}

	return ['sql_select' => $sql_select, 'sql_join' => $sql_join];
}

/**
 * Parse the policies in order to downselect matching graphs
 *   without the use of the SQL Having clause which is very inefficient
 *
 * @param string|int $graph_auth_method The graph auth method: permissive, restrictive, device, graph_template
 * @param array      $policies          The list of user and group policies.
 * @param string     $sql_where         The SQL where filter provided by the calling function.
 *
 * @return string Updated sql_where value
 */
function get_policy_where(string|int $graph_auth_method, array $policies, string $sql_where) : string {
	// without a policy nothing grants access, and the clauses below would be empty
	if (!cacti_sizeof($policies)) {
		return $sql_where . ($sql_where !== '' ? ' AND ' : 'WHERE ') . '1 = 0';
	}

	if ($graph_auth_method == 1) {
		// Policy Rows include
		// id, type (group|user), policy_graphs, policy_hosts, policy_graph_templates

		// Table user_auth_perms has user_id, item_id, type
		// Types can be:
		// 1 - Graph
		// 2 - Trees
		// 3 - Device
		// 4 - Graph Template

		// Policies are
		// 1 - Default Allow, all exceptions are denied
		// 2 - Default Deny, all exceptions are allowed

		// Permissive means access to the graph, or access to either the host or template

		$sql_where .= ($sql_where !== '' ? ' AND (' : 'WHERE (');

		foreach ($policies as $index => $p) {
			$sql_where .= ($index > 0 ? ' OR (' : '(');

			if ($p['type'] == 'user') {
				if ($p['policy_graphs'] == 1) {
					$sql_where .= 'gl.id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 1)';
				} else {
					$sql_where .= 'gl.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 1)';
				}

				$sql_where .= ' OR ';

				if ($p['policy_hosts'] == 1) {
					$sql_where .= 'h.id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 3)';
				} else {
					$sql_where .= 'h.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 3)';
				}

				$sql_where .= ' OR ';

				if ($p['policy_graph_templates'] == 1) {
					$sql_where .= 'gl.graph_template_id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 4)';
				} else {
					$sql_where .= 'gl.graph_template_id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 4)';
				}
			} else {
				if ($p['policy_graphs'] == 1) {
					$sql_where .= 'gl.id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 1)';
				} else {
					$sql_where .= 'gl.id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 1)';
				}

				$sql_where .= ' OR ';

				if ($p['policy_hosts'] == 1) {
					$sql_where .= 'h.id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 3)';
				} else {
					$sql_where .= 'h.id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 3)';
				}

				$sql_where .= ' OR ';

				if ($p['policy_graph_templates'] == 1) {
					$sql_where .= 'gl.graph_template_id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 4)';
				} else {
					$sql_where .= 'gl.graph_template_id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 4)';
				}
			}

			$sql_where .= ')';
		}

		$sql_where .= ')';
	} elseif ($graph_auth_method == 2) {
		// Policy Rows include
		// id, type (group|user), policy_graphs, policy_hosts, policy_graph_templates

		// Table user_auth_perms has user_id, item_id, type
		// Types can be:
		// 1 - Graph
		// 2 - Trees
		// 3 - Device
		// 4 - Graph Template

		// Policies are
		// 1 - Default Allow, all exceptions are denied
		// 2 - Default Deny, all exceptions are allowed

		// Restrictive means access to the graph, or access to both the host and template

		$sql_where .= ($sql_where !== '' ? ' AND (' : 'WHERE (');

		foreach ($policies as $index => $p) {
			$sql_where .= ($index == 0 ? '((' : ' OR ((');

			if ($p['type'] == 'user') {
				if ($p['policy_graphs'] == 1) {
					$sql_where .= 'gl.id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 1)';
				} else {
					$sql_where .= 'gl.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 1)';
				}

				$sql_where .= ') OR (';

				if ($p['policy_hosts'] == 1) {
					$sql_where .= 'h.id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 3)';
				} else {
					$sql_where .= 'h.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 3)';
				}

				$sql_where .= ' AND ';

				if ($p['policy_graph_templates'] == 1) {
					$sql_where .= ' gl.graph_template_id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 4)';
				} else {
					$sql_where .= ' gl.graph_template_id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 4)';
				}

				$sql_where .= ')';
			} else {
				if ($p['policy_graphs'] == 1) {
					$sql_where .= 'gl.id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 1)';
				} else {
					$sql_where .= 'gl.id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 1)';
				}

				$sql_where .= ') OR (';

				if ($p['policy_hosts'] == 1) {
					$sql_where .= 'h.id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 3)';
				} else {
					$sql_where .= 'h.id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 3)';
				}

				$sql_where .= ' AND ';

				if ($p['policy_graph_templates'] == 1) {
					$sql_where .= 'gl.graph_template_id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 4)';
				} else {
					$sql_where .= 'gl.graph_template_id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 4)';
				}

				$sql_where .= ')';
			}

			$sql_where .= ')';
		}

		$sql_where .= ')';
	} elseif ($graph_auth_method == 3) {
		// Policy Rows include
		// id, type (group|user), policy_graphs, policy_hosts, policy_graph_templates

		// Table user_auth_perms has user_id, item_id, type
		// Types can be:
		// 1 - Graph
		// 2 - Trees
		// 3 - Device
		// 4 - Graph Template

		// Policies are
		// 1 - Default Allow, all exceptions are denied
		// 2 - Default Deny, all exceptions are allowed

		$sql_where .= ($sql_where !== '' ? ' AND (' : 'WHERE (');

		foreach ($policies as $index => $p) {
			$sql_where .= ($index == 0 ? '((' : ') OR ((');

			if ($p['type'] == 'user') {
				if ($p['policy_graphs'] == 1) {
					$sql_where .= 'gl.id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 1)';
				} else {
					$sql_where .= 'gl.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 1)';
				}

				$sql_where .= ') OR (';

				if ($p['policy_hosts'] == 1) {
					$sql_where .= 'h.id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 3)';
				} else {
					$sql_where .= 'h.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 3)';
				}
			} else {
				if ($p['policy_graphs'] == 1) {
					$sql_where .= 'gl.id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 1)';
				} else {
					$sql_where .= 'gl.id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 1)';
				}

				$sql_where .= ') OR (';

				if ($p['policy_hosts'] == 1) {
					$sql_where .= 'h.id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 3)';
				} else {
					$sql_where .= 'h.id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 3)';
				}
			}

			$sql_where .= ')';
		}

		$sql_where .= '))';
	} elseif ($graph_auth_method == 4) {
		// Policy Rows include
		// id, type (group|user), policy_graphs, policy_hosts, policy_graph_templates

		// Table user_auth_perms has user_id, item_id, type
		// Types can be:
		// 1 - Graph
		// 2 - Trees
		// 3 - Device
		// 4 - Graph Template

		// Policies are
		// 1 - Default Allow, all exceptions are denied
		// 2 - Default Deny, all exceptions are allowed

		$sql_where .= ($sql_where !== '' ? ' AND (' : 'WHERE (');

		foreach ($policies as $index => $p) {
			$sql_where .= ($index == 0 ? '((' : ') OR ((');

			if ($p['type'] == 'user') {
				if ($p['policy_graphs'] == 1) {
					$sql_where .= 'gl.id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 1)';
				} else {
					$sql_where .= 'gl.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 1)';
				}

				$sql_where .= ') OR (';

				if ($p['policy_graph_templates'] == 1) {
					$sql_where .= 'gl.graph_template_id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 4)';
				} else {
					$sql_where .= 'gl.graph_template_id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . $p['id'] . ' AND type = 4)';
				}
			} else {
				if ($p['policy_graphs'] == 1) {
					$sql_where .= 'gl.id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 1)';
				} else {
					$sql_where .= 'gl.id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 1)';
				}

				$sql_where .= ') OR (';

				if ($p['policy_graph_templates'] == 1) {
					$sql_where .= 'gl.graph_template_id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = ' . $p['id'] . ' AND type = 4)';
				} else {
					$sql_where .= 'gl.graph_template_id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id =' . $p['id'] . ' AND type = 4)';
				}
			}

			$sql_where .= ')';
		}

		$sql_where .= '))';
	}

	return $sql_where;
}

/**
 * Get the effective permission string for the graph in question.  The
 * logic for this is somewhat complex, but understandable.  First, the $graph object will include
 * three columns generally graphX, deviceX, and templateX for each of the user or groups in the collection.
 * The way we assign a restrictive or permissive value is based upon the graph permission setting
 * in Cacti, but also whether or not the default access for the object type is either 'Allow' or 'Deny'.
 *
 * - If the 'default access' for the object type is 'Deny', then a numeric value in userX means
 *   the user has permission to an object.
 * - If the default access for the object is 'Allow', then a numeric
 *   value in userX means that the object is blocked.
 *
 * Again, each of the graphX, deviceX, and templateX will always come in three's.  They equate to:
 *
 * - graphX    - The user does or does not have permission to the Graph at the Graph Level
 * - deviceX   - The user does or does not have permission to the Graph at the Device Level
 * - templateX - The user does or does not have permission to the Graph at the Graph Template Level
 *
 * Then, the effective permission are calculated by the Graph Permission Model in Cacti.  They are
 *
 * - Permissive - If the user has access to the Graph, the Device, or Graph Template, then the
 *   user will have access to the Graph.
 *
 * - Restrictive - If the user has access to the Graph, or both the Device and Graph Template,
 *   then the user will have access to the Graph
 *
 * - Device - If the user has access to the Graph, or the Device, then the user will have
 *   access to the Graph
 *
 * - Graph Template - If the user has access to the Graph, or the Graph Template, then the user
 *   will have access to the Graph.
 *
 * This function will apply this logic, and then respond to the user a 'Granted' or 'Restricted'
 * column value, and a Tooltip, that shows how the permissions were evaluated.  In other words
 * why was the user either permitted to or denied access to the Graph.
 *
 * @param array $graph    The graph data.
 * @param array $policies The policies to evaluate.
 *
 * @return string The permission string
 */
function get_permission_string(array &$graph, array &$policies) : string {
	$grantStr   = '';
	$rejectStr  = '';
	$reasonStr  = '';
	$drejectStr = '';

	// Methods:
	// 1 - Permissive
	// 2 - Restrictive
	// 3 - Device
	// 4 - Graph Template
	$method = read_config_option('graph_auth_method');

	if ($graph['disabled'] == 'on' && read_user_setting('hide_disabled', false, false, grv('user_id'))) {
		$drejectStr .= __esc('Device:(Hide Disabled)');
	}

	// Policies:
	// 1 - Default Allow All - Numeric means blocked
	// 2 - Default Deny All  - Numeric means allowed

	$i = 1;

	foreach ($policies as $p) {
		$allowed  = 0;
		$rejected = 0;

		// Perform the Graph Check first
		// If a user has access at the Graph Access, they always get Access
		if ($p['policy_graphs'] == 1) {
			// Default is to allow
			if (empty($graph["graph$i"])) {
				// Allow the access at the level
				$grantStr .= ($grantStr !== '' ? ', ' : '') . __esc('Graph:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
			} else {
				$rejectStr .= ($rejectStr !== '' ? ', ' : '') . __esc('Graph:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
				$rejected++;
			}
		} else {
			// Default is to Deny
			if (!empty($graph["graph$i"])) {
				$grantStr .= ($grantStr !== '' ? ', ' : '') . __esc('Graph:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
			} else {
				$rejectStr .= ($rejectStr !== '' ? ', ' : '') . __esc('Graph:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
				$rejected++;
			}
		}

		/**
		 * Now we check at the Device and Graph Template Level.  Here the permission get a bit more dicey, so we will
		 * Use case logic to make it read more simply.
		 */
		switch($method) {
			case 1: // Permissive
				if ($p['policy_hosts'] == 1) {
					if (empty($graph["device$i"])) {
						$grantStr .= ($grantStr !== '' ? ', ' : '') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					} else {
						$rejected++;
					}
				} else {
					if (!empty($graph["device$i"])) {
						$grantStr = $grantStr . ($grantStr !== '' ? ', ' : '') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					} else {
						$rejected++;
					}
				}

				if ($p['policy_graph_templates'] == 1) {
					if (empty($graph["template$i"])) {
						$grantStr .= ($grantStr !== '' ? ', ' : '') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					} else {
						$rejected++;
					}
				} else {
					if (!empty($graph["template$i"])) {
						$grantStr .= ($grantStr !== '' ? ', ' : '') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					} else {
						$rejected++;
					}
				}

				if ($rejected == 3) {
					$rejectStr .= ($rejectStr !== '' ? ', ' : '') . __esc('Graph+Device+Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
				}

				break;
			case 2: // Restrictive
				$allowed  = 0;
				$rejected = 0;

				if ($p['policy_hosts'] == 1) {
					if (empty($graph["device$i"])) {
						$allowed++;
					} else {
						$rejected++;
					}
				} else {
					if (!empty($graph["device$i"])) {
						$allowed++;
					} else {
						$rejected++;
					}
				}

				if ($p['policy_graph_templates'] == 1) {
					if (empty($graph["template$i"])) {
						$allowed++;
					} else {
						$rejected++;
					}
				} else {
					if (!empty($graph["template$i"])) {
						$allowed++;
					} else {
						$rejected++;
					}
				}

				if ($allowed == 2) {
					$grantStr = $grantStr . ($grantStr !== '' ? ', ' : '') . __esc('Device+Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
				} else {
					$rejectStr = $rejectStr . ($rejectStr !== '' ? ', ' : '') . __esc('Device+Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
				}

				break;
			case 3: // Device
				if ($p['policy_hosts'] == 1) {
					if (empty($graph["device$i"])) {
						$grantStr = $grantStr . ($grantStr !== '' ? ', ' : '') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					} else {
						$rejectStr = $rejectStr . ($rejectStr !== '' ? ', ' : '') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					}
				} else {
					if (!empty($graph["device$i"])) {
						$grantStr = $grantStr . ($grantStr !== '' ? ', ' : '') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					} else {
						$rejectStr = $rejectStr . ($rejectStr !== '' ? ', ' : '') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					}
				}

				break;
			case 4: // Graph Template
				if ($p['policy_graph_templates'] == 1) {
					if (empty($graph["template$i"])) {
						$grantStr = $grantStr . ($grantStr !== '' ? ', ' : '') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					} else {
						$rejectStr = $rejectStr . ($rejectStr !== '' ? ', ' : '') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					}
				} else {
					if (!empty($graph["template$i"])) {
						$grantStr = $grantStr . ($grantStr !== '' ? ', ' : '') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					} else {
						$rejectStr = $rejectStr . ($rejectStr !== '' ? ', ' : '') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name'] : ''));
					}
				}

				break;
		}

		$i++;
	}

	$permStr = '';

	if ($drejectStr !== '') {
		$reasonStr = __esc('Restricted By: ') . $drejectStr;
	}

	if ($grantStr !== '') {
		$reasonStr .= ($reasonStr !== '' ? ', ' : '') . __esc('Granted By: ') . trim($grantStr, ',');

		if ($rejectStr !== '') {
			$reasonStr .= ', ' . __esc('Restricted By: ') . trim($rejectStr, ',');
		}

		if ($drejectStr === '') {
			$permStr = "<span data-tooltip='" . trim($reasonStr) . "' class='accessGranted'>" . __('Granted') . '</span>';
		} else {
			$permStr = "<span data-tooltip='" . trim($reasonStr) . "' class='accessRestricted'>" . __('Restricted') . '</span>';
		}
	} elseif ($rejectStr !== '') {
		$reasonStr .= ($reasonStr !== '' ? ', ' : '') . __esc('Restricted By: ') . trim($rejectStr, ',');

		$permStr   = "<span data-tooltip='" . $reasonStr . "' class='accessRestricted'>" . __('Restricted') . '</span>';
	} else {
		$permStr = __('Unknown');
	}

	return $permStr;
}

/**
 * Returns the list of Trees that the user is allowed to access.
 * This function is generally intended for both listbox and table displays as well as to build out the tree for a user.
 *
 * @param bool   $edit        If true, includes trees that are not enabled.
 * @param bool   $return_sql  If true, returns the SQL query instead of executing it.
 * @param string $sql_where   Additional SQL WHERE conditions.
 * @param string $sql_order   SQL ORDER BY clause.
 * @param string $sql_limit   SQL LIMIT clause.
 * @param int    &$total_rows Reference to a variable to store the total number of rows.
 * @param int    $user_id     The ID of the user. If 0, the current session user ID is used.
 * @param array  $sql_params  Values bound to the placeholders in $sql_where, in order.
 *
 * @return array|string The allowed graph trees or the SQL query string if $return_sql is true.
 *                      A caller that requests the SQL binds $sql_params to it itself.
 */
function get_allowed_trees(bool $edit = false, bool $return_sql = false, string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, array $sql_params = []) : array|string {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	$auth_method = read_config_option('auth_method');

	if ($user_id == 0) {
		if (isset($_SESSION[SESS_USER_ID])) {
			$user_id = $_SESSION[SESS_USER_ID];
		} else {
			return [];
		}
	}

	// get policies for all groups and user
	$policies = db_fetch_assoc_prepared("SELECT uag.id, 'group' AS type, policy_trees FROM user_auth_group AS uag
		INNER JOIN user_auth_group_members AS uagm
		ON uag.id = uagm.group_id
		WHERE uag.enabled = 'on'
		AND uagm.user_id = ?",
		[$user_id]);

	$policies[] = db_fetch_row_prepared("SELECT id, 'user' as type, policy_trees FROM user_auth WHERE id = ?", [$user_id]);

	$i          = 0;
	$sql_join   = '';
	$sql_where1 = '';

	foreach ($policies as $policy) {
		if ($policy['policy_trees'] == '1') {
			$sql_where1 .= ($sql_where1 !== '' ? ' OR' : '') . " uap$i." . $policy['type'] . '_id IS NULL';
		} elseif ($policy['policy_trees'] == '2') {
			$sql_where1 .= ($sql_where1 !== '' ? ' OR' : '') . " uap$i." . $policy['type'] . '_id IS NOT NULL';
		}

		$sql_join .= 'LEFT JOIN user_auth_' . ($policy['type'] == 'group' ? 'group_' : '') . "perms AS uap$i
			ON (gt.id=uap$i.item_id AND uap$i.type=2 AND uap$i." . $policy['type'] . '_id=' . $policy['id'] . ') ';

		$i++;
	}

	if ($sql_where !== '') {
		$sql_where = 'WHERE ' . ($edit === false ? '(gt.enabled="on") AND ' : '') . '(' . $sql_where . ') AND (' . $sql_where1 . ')';
	} else {
		$sql_where = 'WHERE ' . ($edit === false ? '(gt.enabled="on") AND ' : '') . '(gt.enabled="on") AND (' . $sql_where1 . ')';
	}

	$sql = "SELECT id, name
		FROM graph_tree AS gt
		$sql_join
		$sql_where
		$sql_order
		$sql_limit";

	if ($return_sql) {
		return $sql;
	} else {
		$trees = db_fetch_assoc_prepared($sql, $sql_params);

		$sql = "SELECT COUNT(gt.id)
			FROM graph_tree AS gt
			$sql_join
			$sql_where";

		$total_rows = get_total_row_data($user_id, $sql, $sql_params, 'tree');
	}

	return is_array($trees) ? $trees : [];
}

/**
 * Returns the list of Tree branches that the user is allowed to access.
 * This function is generally intended for both listbox and table displays as well as to build out the tree for a user.
 *
 * @param string $sql_where   Optional SQL WHERE clause to filter the branches.
 * @param string $sql_order   Optional SQL ORDER BY clause to sort the branches. Default is 'name'.
 * @param string $sql_limit   Optional SQL LIMIT clause to limit the number of branches returned.
 * @param int    &$total_rows Reference to a variable to store the total number of rows.
 * @param int    $user_id     Optional user ID to retrieve branches for. Default is 0.
 * @param array  $sql_params  Values bound to the placeholders in $sql_where, in order.
 *
 * @return array An array of allowed branches.
 */
function get_allowed_branches(string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, array $sql_params = []) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	$sql_join = '';

	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	// suppress total rows
	$total_rows = -1;

	$auth_method = read_config_option('auth_method');

	if ($user_id == 0) {
		if (isset($_SESSION[SESS_USER_ID])) {
			$user_id = $_SESSION[SESS_USER_ID];
		} else {
			return [];
		}
	}

	$tree_rows = -1;
	$trees     = get_allowed_trees(false, false, '', '', '', $tree_rows, $user_id);

	if (!is_array($trees) || !cacti_sizeof($trees)) {
		$total_rows = 0;

		return [];
	}

	$simple_perms = get_simple_device_perms($user_id);

	// get policies for all groups and user
	$policies = get_policies($user_id);

	$sql_hosts_where = '';

	if (!$simple_perms) {
		$host_rows = -1;
		$hosts     = get_allowed_devices('', 'description', '', $host_rows, $user_id);
		$hosts     = cacti_sizeof($hosts) ? array_rekey($hosts, 'id', 'description') : [];

		$tree_hosts = db_fetch_assoc_prepared('SELECT DISTINCT h.id, h.description
			FROM graph_tree_items AS gti
			INNER JOIN graph_tree AS gt
			ON gti.graph_tree_id = gt.id
			INNER JOIN host AS h
			ON gti.host_id = h.id
			WHERE gti.host_id > 0' .
			($sql_where !== '' ? " AND ($sql_where)" : ''), $sql_params, false);

		$tree_hosts = cacti_sizeof($tree_hosts) ? array_rekey($tree_hosts, 'id', 'description') : [];
		$hosts      = array_intersect_key($hosts, $tree_hosts);

		// fail closed when no permitted device is on a permitted tree
		$sql_hosts_where = cacti_sizeof($hosts) > 0
			? 'AND h.id IN (' . implode(',', array_keys($hosts)) . ')'
			: 'AND 1 = 0';
	}

	// as in the tree view, offer a restricted user only the branches that hold something to view, and the sites in them
	$sql_filled = '';

	if (!$simple_perms || !get_simple_graph_perms($user_id)) {
		$tree_ids = array_column($trees, 'id');

		if ($sql_where !== '') {
			// the condition can limit the trees, and only those need to be read
			$rows = db_fetch_assoc_prepared("SELECT DISTINCT gt.id
				FROM graph_tree AS gt
				INNER JOIN graph_tree_items AS gti
				ON gti.graph_tree_id = gt.id
				LEFT JOIN host AS h
				ON h.id = gti.host_id
				WHERE ($sql_where)", $sql_params);

			$tree_ids = array_values(array_intersect($tree_ids, is_array($rows) ? array_column($rows, 'id') : []));
		}

		$filled     = implode(',', array_keys([0 => true] + get_tree_visible_branches($tree_ids, $user_id)));
		$sql_filled = "AND IF(gti.site_id > 0, gti.parent, gti.id) IN ($filled)";
	}

	$i          = 0;
	$sql_join   = '';
	$sql_where1 = '';

	foreach ($policies as $policy) {
		if ($policy['policy_trees'] == '1') {
			$sql_where1 .= ($sql_where1 !== '' ? ' OR' : '') . " uap$i." . $policy['type'] . '_id IS NULL';
		} elseif ($policy['policy_trees'] == '2') {
			$sql_where1 .= ($sql_where1 !== '' ? ' OR' : '') . " uap$i." . $policy['type'] . '_id IS NOT NULL';
		}

		$sql_join .= 'LEFT JOIN user_auth_' . ($policy['type'] == 'group' ? 'group_' : '') . "perms AS uap$i
			ON (gt.id=uap$i.item_id AND uap$i.type=2 AND uap$i." . $policy['type'] . '_id=' . $policy['id'] . ') ';

		$i++;
	}

	if ($sql_where !== '') {
		$sql_where = 'WHERE gt.enabled="on" AND (' . $sql_where . ')' . ($sql_where1 !== '' ? ' AND (' . $sql_where1 . ')' : '');
	} elseif ($sql_where1 !== '') {
		$sql_where = 'WHERE gt.enabled="on" AND (' . $sql_where1 . ')';
	}

	$sql = "(SELECT gti.id, CONCAT(?, gti.title) AS name
		FROM graph_tree AS gt
		INNER JOIN graph_tree_items AS gti
		ON gti.graph_tree_id = gt.id
		AND gti.host_id = 0
		AND gti.local_graph_id=0
		$sql_filled
		$sql_join
		$sql_where
		) UNION (
		SELECT gti.id, CONCAT(?, h.description) AS name
		FROM graph_tree AS gt
		INNER JOIN graph_tree_items AS gti
		ON gti.graph_tree_id = gt.id
		INNER JOIN host AS h
		ON h.id=gti.host_id
		$sql_hosts_where
		$sql_join
		$sql_where
 		)
		$sql_order
		$sql_limit";

	// both halves of the UNION carry $sql_where, so its values bind twice
	$union_params = array_merge([__('Branch:') . ' '], $sql_params, [__('Device:') . ' '], $sql_params);

	$branches = db_fetch_assoc_prepared($sql, $union_params);

	$sql = 'SELECT COUNT(*) FROM (' . $sql . ') AS rower';

	$total_rows = get_total_row_data($user_id, $sql, $union_params, 'branch');

	if (!is_array($branches)) {
		return [];
	}

	return $branches;
}

/**
 * Returns the WHERE clause that limits the devices of a query to those a user may view
 *
 * The clause reads host AS h, graph_local AS gl, graph_templates AS gt and
 * host_template AS ht, joined as get_allowed_devices() joins them. It leaves out
 * deleted devices, and disabled ones when the user hides them.
 *
 * @param int    $user_id       The user whose permissions apply.
 * @param string $sql_where     An extra condition, already in parentheses.
 * @param bool   $hide_disabled False to include disabled devices even when the user hides them.
 *
 * @return string The clause, starting with WHERE.
 */
function get_allowed_devices_where(int $user_id, string $sql_where = '', bool $hide_disabled = true) : string {
	if ($hide_disabled && read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) AND $sql_where";
	} else {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) ";
	}

	if (!get_simple_device_perms($user_id)) {
		$sql_where = get_policy_where(read_config_option('graph_auth_method'), get_policies($user_id), $sql_where);
	}

	return $sql_where;
}

/**
 * Returns the list of devices that the user is allowed to access.
 * This function is generally intended for both listbox and table displays as well as other tasks.
 *
 * @param string $sql_where     Additional SQL WHERE conditions to filter devices.
 * @param string $sql_order     SQL ORDER BY clause to sort the results. Default is 'description'.
 * @param string $sql_limit     SQL LIMIT clause to limit the number of results. Default is no limit.
 * @param int    &$total_rows   Reference to a variable to store the total number of rows found.
 * @param int    $user_id       The ID of the user for whom to retrieve allowed devices. Default is 0.
 * @param int    $device_id     The ID of a specific device to retrieve. Default is 0.
 * @param array  $sql_params    Values bound to the placeholders in $sql_where, in order.
 * @param bool   $hide_disabled False to include disabled devices even when the user hides them.
 *
 * @return array An array of allowed devices for the user.
 */
function get_allowed_devices(string $sql_where = '', string $sql_order = 'description', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $device_id = 0, array $sql_params = [], bool $hide_disabled = true) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	$auth_method = read_config_option('auth_method');

	if ($user_id == 0) {
		if (isset($_SESSION[SESS_USER_ID])) {
			$user_id = $_SESSION[SESS_USER_ID];
		} else {
			return [];
		}
	}

	$init_rows = $total_rows;

	$host_list = [];

	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	$sql_where = get_allowed_devices_where($user_id, $sql_where, $hide_disabled);

	if ($device_id > 0) {
		$sql_where .= ' AND h.id = ?';
		$sql_params[] = $device_id;
	}

	if ($total_rows != -2) {
		$host_list = db_fetch_assoc_prepared("SELECT h1.*
			FROM host AS h1
			INNER JOIN (
				SELECT DISTINCT id
				FROM (
					SELECT h.id
					FROM host AS h
					LEFT JOIN graph_local AS gl
					ON h.id=gl.host_id
					LEFT JOIN graph_templates AS gt
					ON gt.id=gl.graph_template_id
					LEFT JOIN host_template AS ht
					ON h.host_template_id=ht.id
					$sql_where
				) AS rs1
			) AS rs2
			ON rs2.id=h1.id
			$sql_order
			$sql_limit",
			$sql_params);
	}

	if ($total_rows >= 0 || $total_rows == -2) {
		$sql = "SELECT COUNT(DISTINCT id)
			FROM (
				SELECT h.id
				FROM host AS h
				LEFT JOIN graph_local AS gl
				ON h.id=gl.host_id
				LEFT JOIN graph_templates AS gt
				ON gt.id=gl.graph_template_id
				LEFT JOIN host_template AS ht
				ON h.host_template_id=ht.id
				$sql_where
			) AS rower";

		if ($device_id === 0) {
			$total_rows = get_total_row_data($user_id, $sql, $sql_params, 'device');
		} else {
			$total_rows = db_fetch_cell_prepared($sql, $sql_params);
		}
	}

	return is_array($host_list) ? $host_list : [];
}

/**
 * Returns the list of sites that the user is allowed to access.
 * This function is generally intended for both listbox and table displays as well as other tasks.
 *
 * @param  string $sql_where   Optional SQL WHERE clause to filter the sites.
 * @param  string $sql_order   Optional SQL ORDER BY clause to sort the sites. Default is 'name'.
 * @param  string $sql_limit   Optional SQL LIMIT clause to limit the number of results.
 * @param  int    &$total_rows Reference to a variable to store the total number of rows.
 * @param  int    $user_id     Optional user ID to filter the sites by user. Default is 0.
 * @param  int    $site_id     Optional site ID to filter the sites by a specific site. Default is 0.
 * @param  array  $sql_params  Values bound to the placeholders in $sql_where, in order.
 * @return array  An associative array of allowed sites.
 */
function get_allowed_sites(string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $site_id = 0, array $sql_params = []) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($sql_where !== '') {
		$sql_where = "WHERE ($sql_where)";
	}

	if ($site_id > 0) {
		$sql_where .= ($sql_where !== '' ? ' AND ' : 'WHERE ') . ' s.id = ?';
		$sql_params[] = $site_id;
	}

	$auth_method = read_config_option('auth_method');

	if ($auth_method > 0 && $user_id == 0) {
		if (!isset($_SESSION[SESS_USER_ID])) {
			return [];
		}

		$user_id = (int) $_SESSION[SESS_USER_ID];
	}

	// with per-device permissions, only list sites holding a permitted device
	if ($auth_method != 0 && !get_simple_device_perms($user_id)) {
		$host_rows = -1;
		$hosts     = get_allowed_devices('', '', '', $host_rows, $user_id);

		if (!cacti_sizeof($hosts)) {
			$total_rows = 0;

			return [];
		}

		[$host_in, $host_params] = db_in_params(array_column($hosts, 'id'));

		$sql_where .= ($sql_where !== '' ? ' AND ' : 'WHERE ') . "h.id IN ($host_in)";
		$sql_params = array_merge($sql_params, $host_params);
	}

	$sites = db_fetch_assoc_prepared("SELECT s.id, s.name
		FROM sites AS s
		INNER JOIN host AS h
		ON s.id=h.site_id
		$sql_where
		GROUP BY s.id
		$sql_order
		$sql_limit",
		$sql_params);

	$sql = "SELECT COUNT(DISTINCT s.id)
		FROM sites AS s
		INNER JOIN host AS h
		ON s.id=h.site_id
		$sql_where";

	$total_rows = get_total_row_data($user_id, $sql, $sql_params, 'site_device');

	return is_array($sites) ? $sites : [];
}

/**
 * Returns the list of devices in a site that the user is allowed to access.
 * This function is generally intended for both listbox and table displays as well as other tasks.
 *
 * @param int    $site_id     The ID of the site to filter devices by.
 * @param string $sql_where   Additional SQL WHERE conditions to apply.
 * @param string $sql_order   The column to order the results by. Default is 'description'.
 * @param string $sql_limit   The limit for the number of results to return.
 * @param int    &$total_rows The total number of rows that match the criteria.
 * @param int    $user_id     The ID of the user to check permissions for. Default is 0.
 * @param array  $sql_params  Values bound to the placeholders in $sql_where, in order.
 *
 * @return array An associative array of allowed site devices.
 */
function get_allowed_site_devices(int $site_id, string $sql_where = '', string $sql_order = 'description', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, array $sql_params = []) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	$auth_method = read_config_option('auth_method');

	if ($user_id == 0) {
		if (isset($_SESSION[SESS_USER_ID])) {
			$user_id = $_SESSION[SESS_USER_ID];
		} else {
			return [];
		}
	}

	$simple_perms = get_simple_device_perms($user_id);

	$policies = get_policies($user_id);

	$graph_auth_method = read_config_option('graph_auth_method');

	if ($sql_limit !== '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if (read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) AND $sql_where";
	} else {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) ";
	}

	if ($site_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . ' h.site_id = ?';
		$sql_params[] = $site_id;
	}

	if (!$simple_perms) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	$host_list = db_fetch_assoc_prepared("SELECT h1.*, ht.name AS host_template_name
		FROM host AS h1
		LEFT JOIN host_template AS ht
		ON h1.host_template_id=ht.id
		INNER JOIN (
			SELECT DISTINCT id
			FROM (
				SELECT h.id
				FROM host AS h
				LEFT JOIN graph_local AS gl
				ON h.id=gl.host_id
				LEFT JOIN graph_templates_graph AS gtg
				ON gl.id=gtg.local_graph_id
				LEFT JOIN graph_templates AS gt
				ON gt.id=gl.graph_template_id
				LEFT JOIN host_template AS ht
				ON h.host_template_id=ht.id
				$sql_where
			) AS rs1
		) AS rs2
		ON rs2.id=h1.id
		$sql_order
		$sql_limit",
		$sql_params);

	$sql = "SELECT COUNT(DISTINCT id)
		FROM (
			SELECT h.id
			FROM host AS h
			LEFT JOIN graph_local AS gl
			ON h.id=gl.host_id
			LEFT JOIN graph_templates_graph AS gtg
			ON gl.id=gtg.local_graph_id
			LEFT JOIN graph_templates AS gt
			ON gt.id=gl.graph_template_id
			LEFT JOIN host_template AS ht
			ON h.host_template_id=ht.id
			$sql_where
		) AS rower";

	$total_rows = get_total_row_data($user_id, $sql, $sql_params, 'site_device');

	return is_array($host_list) ? $host_list : [];
}

/**
 * Returns the list of graph templates aligned with the to be able to differentiate
 * between Graph Templates based on a non-data query data input mode
 * and those related to data queries.
 *
 * @param string   $sql_where         Optional SQL WHERE clause to filter the results.
 * @param string   $sql_order         Optional SQL ORDER BY clause to sort the results. Default is 'name'.
 * @param string   $sql_limit         Optional SQL LIMIT clause to limit the number of results.
 * @param int|null &$total_rows       Reference to a variable to store the total number of rows.
 * @param int      $user_id           ID of the user to validate permissions.
 * @param int      $graph_template_id ID of the graph template to filter the results.
 * @param array    $sql_params        Values bound to the placeholders in $sql_where, in order.
 *
 * @return array An associative array of allowed graph templates, keyed by their IDs and names.
 */
function get_allowed_graph_templates_normalized(string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int|null &$total_rows = 0, int $user_id = 0, int $graph_template_id = 0, array $sql_params = []) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	$templates = array_rekey(get_allowed_graph_templates($sql_where, $sql_order, $sql_limit, $total_rows, $user_id, $graph_template_id, $sql_params), 'id', 'name');

	if (!cacti_sizeof($templates)) {
		return [];
	}

	[$template_in, $template_params] = db_in_params(array_keys($templates));

	if ($sql_where != '') {
		$sql_where = ' WHERE (' . $sql_where . ") AND gl.graph_template_id IN($template_in) AND (gl.snmp_query_graph_id=0 OR sqg.name IS NOT NULL) AND (gt.name IS NOT NULL)";
	} else {
		$sql_where = " WHERE gl.graph_template_id IN($template_in) AND (gl.snmp_query_graph_id=0 OR sqg.name IS NOT NULL) AND (gt.name IS NOT NULL)";
	}

	$sql_params = array_merge($sql_params, $template_params);

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	$templates = db_fetch_assoc_prepared("SELECT
		IF(snmp_query_graph_id=0, CONCAT('cg_',gl.graph_template_id), CONCAT('dq_', gl.snmp_query_graph_id)) AS id,
		IF(snmp_query_graph_id=0, gt.name, IF(gt.name = sqg.name, gt.name, CONCAT(gt.name, ' [', sqg.name, ']'))) AS name
		FROM graph_local AS gl
		LEFT JOIN graph_templates AS gt
		ON gt.id=gl.graph_template_id
		LEFT JOIN snmp_query_graph AS sqg
		ON gl.snmp_query_graph_id=sqg.id
		AND gl.graph_template_id=sqg.graph_template_id
		$sql_where
		GROUP BY id, name
		$sql_order
		$sql_limit",
		$sql_params);

	return is_array($templates) ? $templates : [];
}

/**
 * Returns true or false depending on if the user is valid for the system
 * users with an id of 0 or -1 are special cases.  All non-zero users should be found in the
 * user_auth table.
 *
 * @param int $user_id The ID of the user to validate.
 *
 * @return bool True if the user exists, false otherwise.
 */
function auth_valid_user(int $user_id) : bool {
	static $users = [];

	// perform a check if the user exists
	if ($user_id > 0) {
		if (isset($users[$user_id]) && $users[$user_id] == true) {
			return true;
		}

		if (isset($users[$user_id])) {
			return false;
		} else {
			$exists = db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ?', [$user_id]);

			if (empty($exists)) {
				cacti_log(sprintf('ERROR: Invalid Cacti User ID %d is being used in a permission that does not exist', $user_id), false, 'AUTH');

				cacti_debug_backtrace('Invalid User Account');

				$users[$user_id] = false;

				return false;
			}

			$users[$user_id] = true;
		}
	}

	return true;
}

/**
 * Purge one or more row Cache classes
 *
 * @param int    $user_id The ID of the user whose cache should be purged. If 0, purges cache for all users.
 * @param string $class   The class of cache to purge. Defaults to 'all'.
 */
function auth_row_cache_purge(int $user_id, string $class = 'all') : void {
	if ($user_id > 0) {
		if ($class === 'all') {
			db_execute_prepared('DELETE
				FROM user_auth_row_cache
				WHERE user_id = ?',
				[$user_id]);
		} else {
			db_execute_prepared('DELETE
				FROM user_auth_row_cache
				WHERE user_id = ?
				AND class = ?',
				[$user_id, $class]);
		}
	} else {
		if ($class === 'all') {
			db_execute('TRUNCATE user_auth_row_cache');
		} else {
			db_execute_prepared('DELETE
				FROM user_auth_row_cache
				WHERE class = ?',
				[$class]);
		}
	}
}

/**
 * Returns the total rows based upon a set of criteria
 *
 * This function will hash the $sql, and then search for the total
 * row counter based upon that criteria and if it finds a unexpired
 * match for that data, it will return the row count in the table
 * otherwise, it will execute the SQL and return the data.
 *
 * @param int    $user_id    The ID of the user.
 * @param string $sql        The SQL query to execute.
 * @param array  $sql_params Optional. The parameters for the SQL query. Default is an empty array.
 * @param string $class      Optional. The class name for caching purposes. Default is an empty string.
 * @param int    $timeout    Optional. The cache timeout in seconds. Default is 86400 (24 hours).
 *
 * @return int The total number of rows retrieved by the SQL query.
 */
function get_total_row_data(int $user_id, string $sql, array $sql_params = [], string $class = '', int $timeout = 86400) : int {
	$execute  = true;
	$now_time = time();

	if (cacti_sizeof($sql_params)) {
		$nsql = json_encode([$sql, $sql_params]);

		$hash = md5((string) $nsql);
	} else {
		$hash = md5($sql);
	}

	$row_data = db_fetch_row_prepared('SELECT total_rows, UNIX_TIMESTAMP(time) AS time
		FROM user_auth_row_cache
		WHERE user_id = ?
		AND class = ?
		AND hash = ?',
		[$user_id, $class, $hash]);

	$cached = false;

	if (cacti_sizeof($row_data)) {
		$cached    = true;
		$last_time = read_config_option('time_last_change_' . $class);

		if (!empty($last_time)) {
			if ($row_data['time'] >= $last_time) {
				return $row_data['total_rows'];
			}
		} elseif ($now_time - $row_data['time'] < $timeout) {
			return $row_data['total_rows'];
		}
	}

	if (cacti_sizeof($sql_params)) {
		$rows = db_fetch_cell_prepared($sql, $sql_params);
	} else {
		$rows = db_fetch_cell($sql);
	}

	if ($user_id > 0) {
		db_execute_prepared('REPLACE INTO user_auth_row_cache
			(user_id, class, hash, total_rows, time)
			VALUES (?, ?, ?, ?, FROM_UNIXTIME(?))',
			[$user_id, $class, $hash, $rows, $now_time]);
	}

	return $rows;
}

/**
 * Returns a list of hosts taking permissions into account if necessary
 *
 * @return array An array of strings, each containing the description and hostname of a device.
 */
function get_host_array() : array {
	$total_rows     = -1;
	$return_devices = [];

	$hosts = get_allowed_devices('', 'description', '', $total_rows);

	foreach ($hosts as $host) {
		$return_devices[] = strip_domain($host['description']) . ' (' . strip_domain($host['hostname']) . ')';
	}

	return $return_devices;
}

/**
 * Returns a list of hosts in a way that can be easily read through
 * a callback, in JSON.  The 'term' request variable will include an optional search term.
 * The 'noany'/'nonone' request vars, if present, override $include_any/$include_none
 * respectively (used by html_host_filter()'s ajax-backed select2-callback widget).
 *
 * @param bool   $include_any  Whether to include an "Any" option in the results.
 * @param bool   $include_none Whether to include a "None" option in the results.
 * @param string $sql_where    Additional SQL WHERE clause to filter the hosts.
 * @param array  $sql_params   Values bound to the placeholders in $sql_where, in order.
 *
 * @return array List of allowed AJAX hosts.
 */
function get_allowed_ajax_hosts(bool $include_any = true, bool $include_none = true, string $sql_where = '', array $sql_params = []) : array {
	$user_id = $_SESSION['sess_user_id'];

	if (!auth_valid_user($user_id)) {
		return [];
	}

	// html_host_filter()'s select2-callback widget forwards the caller's $noany/$nonone
	// choice as request vars, since it's not the same page context that originally
	// rendered the filter form; only override the defaults when explicitly present.
	if (isrv('noany')) {
		$include_any = !gfrv('noany', FILTER_VALIDATE_BOOLEAN);
	}

	if (isrv('nonone')) {
		$include_none = !gfrv('nonone', FILTER_VALIDATE_BOOLEAN);
	}

	$return = [];

	$term = gfrv('term', FILTER_CALLBACK, ['options' => 'sanitize_search_string']);

	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(hostname LIKE ? OR description LIKE ? OR notes LIKE ?)';
		$sql_params = array_merge($sql_params, ["%$term%", "%$term%", "%$term%"]);
	}

	if (grv('term') == '') {
		if ($include_any) {
			$return[] = ['label' => __('Any'), 'value' => 'Any', 'id' => '-1'];
		}

		if ($include_none) {
			$return[] = ['label' => __('None'), 'value' => 'None', 'id' => '0'];
		}
	}

	$total_rows = -1;

	$hosts = get_allowed_devices($sql_where, 'description', read_config_option('autocomplete_rows'), $total_rows, 0, 0, $sql_params);

	if (cacti_sizeof($hosts)) {
		foreach ($hosts as $host) {
			$return[] = ['label' => htmle(strip_domain($host['description'])), 'value' => htmle($host['description']), 'id' => $host['id']];
		}
	}

	print json_encode($return);

	return $return;
}

/**
 * Returns a list of graph_template in a way that can be easily
 * read through a callback, in JSON.  The 'term' request variable will include an optional search term.
 *
 * @param bool   $include_any  Whether to include an "Any" option in the results.
 * @param bool   $include_none Whether to include a "None" option in the results.
 * @param string $sql_where    Additional SQL WHERE clause conditions.
 * @param array  $sql_params   Values bound to the placeholders in $sql_where, in order.
 *
 * @return array Outputs a JSON-encoded array of graph templates.
 */
function get_allowed_ajax_graph_templates(bool $include_any = true, bool $include_none = true, string $sql_where = '', array $sql_params = []) : array {
	$user_id = $_SESSION['sess_user_id'];

	if (!auth_valid_user($user_id)) {
		return [];
	}

	$return = [];

	$term = gfrv('term', FILTER_CALLBACK, ['options' => 'sanitize_search_string']);

	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'name LIKE ?';
		$sql_params[] = "%$term%";
	}

	if (grv('term') == '') {
		if ($include_any) {
			$return[] = ['label' => __('Any'), 'value' => 'Any', 'id' => '-1'];
		}

		if ($include_none) {
			$return[] = ['label' => __('None'), 'value' => 'None', 'id' => '0'];
		}
	}

	$total_rows = -1;

	$templates = get_allowed_graph_templates($sql_where, 'gt.name', read_config_option('autocomplete_rows'), $total_rows, 0, 0, $sql_params);

	if (cacti_sizeof($templates)) {
		foreach ($templates as $template) {
			$return[] = ['label' => htmle($template['name']), 'value' => htmle($template['name']), 'id' => $template['id']];
		}
	}

	print json_encode($return);

	return $return;
}

/**
 * Returns a list of graph items in a way that can be easily
 * read through a callback, in JSON.  The 'term' request variable will include an optional search term.
 *
 * @param bool   $include_none Whether to include a "None" option in the results. Default is true.
 * @param string $sql_where    Additional SQL WHERE conditions to filter the graph items. Default is an empty string.
 * @param array  $sql_params   Values bound to the placeholders in $sql_where, in order.
 *
 * @return array An array of allowed graph items formatted for AJAX response.
 */
function get_allowed_ajax_graph_items(bool $include_none = true, string $sql_where = '', array $sql_params = []) : array {
	$user_id = $_SESSION['sess_user_id'];

	if (!auth_valid_user($user_id)) {
		return [];
	}

	$return    = [];

	$term = gfrv('term', FILTER_CALLBACK, ['options' => 'sanitize_search_string']);

	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(name_cache LIKE ? OR data_source_name LIKE ?)';
		$sql_params = array_merge($sql_params, ["%$term%", "%$term%"]);
	}

	if (grv('term') == '') {
		if ($include_none) {
			$return[] = ['label' => __('None'), 'value' => 'None', 'id' => '0'];
		}
	}

	$graph_items = get_allowed_graph_items($sql_where, 'name_cache', read_config_option('autocomplete_rows'), 0, $sql_params);

	if (cacti_sizeof($graph_items)) {
		foreach ($graph_items as $gi) {
			$return[] = ['label' => htmle($gi['name']), 'value' => htmle($gi['name']), 'id' => $gi['id']];
		}
	}

	print json_encode($return);

	return $return;
}

/**
 * Returns a list of allowed graphs in a way that can be easily
 * read through a callback, in JSON.  The 'term' request variable will include an optional search term.
 *
 * @param string $sql_where  Optional SQL where clause to filter the graphs.
 * @param array  $sql_params Values bound to the placeholders in $sql_where, in order.
 *
 * @return array Outputs a JSON-encoded array of allowed graphs.
 */
function get_allowed_ajax_graphs(string $sql_where = '', array $sql_params = []) : array {
	$user_id = $_SESSION['sess_user_id'];

	if (!auth_valid_user($user_id)) {
		return [];
	}

	$return = [];

	$term = gfrv('term', FILTER_CALLBACK, ['options' => 'sanitize_search_string']);

	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'title_cache LIKE ?';
		$sql_params[] = "%$term%";
	}

	$total_rows = -1;

	$graphs = get_allowed_graphs($sql_where, 'gtg.title_cache', read_config_option('autocomplete_rows'), $total_rows, 0, 0, $sql_params);

	if (cacti_sizeof($graphs)) {
		foreach ($graphs as $graph) {
			$return[] = ['label' => htmle($graph['title_cache']), 'value' => htmle($graph['title_cache']), 'id' => $graph['local_graph_id']];
		}
	}

	print json_encode($return);

	return $return;
}

/**
 * Returns a array of allowed graph items in a way that can be easily use in a table or list.
 *
 * @param string     $sql_where  SQL WHERE clause to filter the graph items.
 * @param string     $sql_order  SQL ORDER BY clause to sort the graph items. Default is 'name'.
 * @param int|string $sql_limit  SQL LIMIT clause to limit the number of graph items. Default is 20.
 * @param int        $user_id    The ID of the user to check permissions for. Default is 0.
 * @param array      $sql_params Values bound to the placeholders in $sql_where, in order.
 *
 * @return array An array of allowed graph items, each containing 'id' and 'name'.
 */
function get_allowed_graph_items(string $sql_where, string $sql_order = 'name', int|string $sql_limit = 20, int $user_id = 0, array $sql_params = []) : array {
	if (!auth_valid_user($user_id)) {
		return [];
	}

	$return = [];

	if ($user_id == 0 && isset($_SESSION[SESS_USER_ID])) {
		$user_id = $_SESSION[SESS_USER_ID];
	}

	if ($sql_where !== '') {
		$sql_where = 'WHERE (' . $sql_where . ')';
	}

	// the limit has to count permitted items only, so the query applies the device policy
	if (!get_simple_device_perms($user_id)) {
		$devices = 'SELECT h.id
			FROM host AS h
			LEFT JOIN graph_local AS gl
			ON h.id=gl.host_id
			LEFT JOIN graph_templates AS gt
			ON gt.id=gl.graph_template_id
			LEFT JOIN host_template AS ht
			ON h.host_template_id=ht.id
			' . get_allowed_devices_where($user_id);

		// items without a device are open to a user who may view any device
		$sql_where .= ($sql_where !== '' ? ' AND ' : 'WHERE ') . "(dl.host_id IN ($devices) OR (dl.host_id = 0 AND EXISTS ($devices)))";
	} else {
		// a user who may view every device is still not shown these
		$visible = "h.deleted = ''";

		if (read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
			$visible .= " AND (h.disabled = '' OR h.disabled IS NULL)";
		}

		$sql_where .= ($sql_where !== '' ? ' AND ' : 'WHERE ') . "(dl.host_id = 0 OR ($visible))";
	}

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = 'LIMIT ' . $sql_limit;
	} else {
		$sql_limit = '';
	}

	if ($sql_order !== '') {
		$sql_order = "ORDER BY $sql_order";
	}

	$items = db_fetch_assoc_prepared("SELECT
		CONCAT_WS('', dtd.name_cache,' (', dtr.data_source_name, ')') as name, dtr.id, dl.host_id
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id=dl.id
		INNER JOIN data_template_rrd AS dtr
		ON dtr.local_data_id=dl.id
		LEFT JOIN host AS h
		ON dl.host_id=h.id
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	if (cacti_sizeof($items)) {
		foreach ($items as $i) {
			if (is_device_allowed($i['host_id'], $user_id)) {
				$return[] = ['id' => $i['id'], 'name' => $i['name']];
			}
		}
	}

	return $return;
}

/**
 * Returns the login username for the user attempting to login
 *
 * @return string The sanitized username based on the authentication method or an empty string if not available.
 */
function auth_get_username() : string {
	$auth_method = read_config_option('auth_method');

	if ($auth_method == AUTH_METHOD_BASIC) {
		$username = get_basic_auth_username();

		// Get the Web Basic Auth username and set action so we login right away
		srv('action', 'login');
	} elseif (gnrv('action') == 'login') {
		$username = gnrv('login_username');
	} else {
		$username = '';
	}

	// a list posted in place of the text is not a user name
	return is_string($username) ? sanitize_search_string($username) : '';
}

/**
 * Checks the lockout status of a user and unlocks if necessary
 *
 * @param string $username The username of the account to check.
 * @param int    $realm    The realm associated with the user account.
 */
function auth_checkclear_lockout(string $username, int $realm) : void {
	// Unlock the user account if timing permits
	$secPassLockFailed = read_config_option('secpass_lockfailed');

	if ($secPassLockFailed > 0) {
		$max = intval($secPassLockFailed);

		if ($max > 0) {
			$user = db_fetch_row_prepared("SELECT id, username, lastfail, failed_attempts, `locked`, password
				FROM user_auth
				WHERE username = ?
				AND realm = ?
				AND enabled = 'on'",
				[$username, $realm]);

			if (cacti_sizeof($user)) {
				$unlock = intval(read_config_option('secpass_unlocktime'));

				if ($unlock > 1440) {
					$unlock = 1440;
				}

				$secs_unlock = $unlock * 60;
				$secs_fail   = time() - $user['lastfail'];

				cacti_log('DEBUG: User \'' . $username . '\' secs_fail = ' . $secs_fail . ', secs_unlock = ' . $secs_unlock, false, 'AUTH', POLLER_VERBOSITY_DEBUG);

				if ($unlock > 0 && ($secs_fail > $secs_unlock)) {
					db_execute_prepared("UPDATE user_auth
						SET lastfail = 0, failed_attempts = 0, `locked` = ''
						WHERE username = ?
						AND realm = ?
						AND enabled = 'on'",
						[$username, $realm]);
				}
			}
		}
	}
}

/**
 * Checks to see if the user is locked out of their account
 * if there is an error, the globals error and error_msg will be set to notify the caller
 * that a lockout is present and not to proceed with login.
 *
 * @param string $username The username of the account to check.
 * @param int    $realm    The realm of the account to check.
 *
 * @return bool Returns true if the account is locked, false otherwise.
 */
function auth_process_lockout_check(string $username, int $realm) : bool {
	global $error, $error_msg;

	// Mark failed login attempts
	$secPassLockFailed = read_config_option('secpass_lockfailed');

	if ($secPassLockFailed > 0) {
		$max = intval($secPassLockFailed);

		if ($max > 0) {
			$user = db_fetch_row_prepared("SELECT id, username, lastfail, failed_attempts, `locked`, password
				FROM user_auth
				WHERE username = ?
				AND realm = ?
				AND enabled = 'on'",
				[$username, $realm]);

			if (cacti_sizeof($user)) {
				if ($user['locked'] == 'on') {
					$error     = true;
					$error_msg = __('Your account has been locked.  Please contact your Administrator.');

					return true;
				}
			}
		}
	}

	return false;
}

/**
 * Emit a stable, machine-parseable authentication-failure line for external tools
 * (e.g. fail2ban) alongside the existing human-readable AUTH log entries.  The
 * grammar is fixed so a fail2ban failregex can key on it reliably across releases:
 *
 *   AUTH FAILURE user="<user>" realm="<realm>" ip="<ip>" reason="<reason>"
 *
 * The IP comes from get_client_addr(), which is already validated and honours the
 * trusted-proxy configuration.  The username is attacker-influenced, so quotes and
 * control characters are stripped to keep the grammar intact and prevent a crafted
 * username from forging log lines or extra fields (see auth_log_value()).
 *
 * @param string $username Username supplied by the client.
 * @param string $realm    Realm token: local|ldap|domain.
 * @param string $reason   Reason token: bad_password|no_such_user|2fa|rate_limited.
 */
function auth_log_failure(string $username, string $realm, string $reason) : void {
	cacti_log(
		sprintf(
			'AUTH FAILURE user="%s" realm="%s" ip="%s" reason="%s"',
			auth_log_value($username), auth_log_value($realm), get_client_addr(), auth_log_value($reason)
		),
		false,
		'AUTH'
	);
}

/**
 * Make a client-supplied value safe to place inside a quoted log field:
 * remove control characters, both kinds of quote and backslashes, so the
 * value can neither end its field nor start a new line, and cut it to
 * $limit characters.
 *
 * @param string $value The value, for example an account name as typed.
 * @param int    $limit The most characters to keep.
 *
 * @return string The value as it may be logged.
 */
function auth_log_value(string $value, int $limit = 100) : string {
	return mb_substr((string) preg_replace('/[\x00-\x1f\x7f"\'\\\\]/', '', $value), 0, $limit);
}

/**
 * Map a numeric authentication realm to the token used in auth_log_failure().
 *
 * @param int $realm The numeric realm id.
 *
 * @return string local|ldap|domain
 */
function auth_realm_token(int $realm) : string {
	if ($realm <= 1) {
		return 'local';
	}

	return $realm === 2 ? 'ldap' : 'domain';
}

/**
 * Reduce a client address to the unit that sign-in throttling counts.
 *
 * An IPv4 address, including one written as IPv4-mapped IPv6, counts on its
 * own. An IPv6 address counts as its /64 network, the smallest block usually
 * assigned to one subscriber, so a client cannot leave the limit behind by
 * changing its interface identifier. Anything else is returned unchanged.
 *
 * @param string $address The resolved client address.
 *
 * @return string The address or network that the limits apply to.
 */
function auth_throttle_address(string $address) : string {
	$packed = filter_var($address, FILTER_VALIDATE_IP) ? inet_pton($address) : false;

	if ($packed === false) {
		return $address;
	}

	if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
		$packed = substr($packed, 12);
	}

	if (strlen($packed) === 4) {
		return (string) inet_ntop($packed);
	}

	return (string) inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
}

/**
 * The form in which sign-in throttling compares account names.
 *
 * It is the sort key the database computes for the name under the collation
 * of user_auth.username (WEIGHT_STRING), so every spelling that the database
 * would match to the same user_auth row, differing in case, accents, ß and
 * ss, or ignorable characters, gives the same key. No account is looked up.
 * When the database cannot answer, a fixed transliteration that folds case
 * and accents is used instead.
 *
 * @param string $account The account name as entered.
 *
 * @return string The key; "w" and a hexadecimal sort key, or "t" and the folded name.
 */
function auth_throttle_account_key(string $account) : string {
	global $database_default;

	static $columns = [];

	$database = (string) $database_default;

	try {
		if (!array_key_exists($database, $columns)) {
			$column = db_fetch_row_prepared("SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation
				FROM information_schema.COLUMNS
				WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME = 'user_auth'
				AND COLUMN_NAME = 'username'", [], false);

			// Both names are spliced into SQL below, so accept identifier characters only.
			$valid = is_array($column)
				&& preg_match('/^[a-z0-9_]+$/D', (string) ($column['charset'] ?? ''))   === 1
				&& preg_match('/^[a-z0-9_]+$/D', (string) ($column['collation'] ?? '')) === 1;

			$columns[$database] = $valid ? $column : null;
		}

		$column = $columns[$database];

		if ($column !== null) {
			// Trailing spaces are dropped first: PAD SPACE collations ignore them anyway.
			$weight = db_fetch_cell_prepared('SELECT HEX(WEIGHT_STRING(CONVERT(? USING ' . $column['charset'] . ') COLLATE ' . $column['collation'] . '))', [rtrim($account, ' ')], '', false);

			if (is_string($weight)) {
				return 'w' . $weight;
			}
		}
	} catch (\Throwable) {
		// The fixed form below still gives every request the same answer.
	}

	return 't' . transliterator_transliterate('NFKD; [:Nonspacing Mark:] Remove; Lower(); NFC', trim($account));
}

/**
 * The limiter state store for sign-in throttling: the rate_limiter_state
 * table on the connection every other db_* call uses. On a remote data
 * collector that is the collector's own database whenever the main server
 * cannot be reached. Row keys are derived with a secret taken from the
 * installation's own key (cacti_secret_key()), so they stay the same from
 * request to request and from node to node.
 *
 * @return \Cacti\RateLimiter\Storage|null Null when there is no database connection.
 */
function auth_throttle_storage() : ?\Cacti\RateLimiter\Storage {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	$connection = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;

	if (!$connection instanceof PDO) {
		return null;
	}

	return new \Cacti\RateLimiter\DatabaseStorage($connection, hash_hmac('sha256', 'Cacti sign-in throttling keys', cacti_secret_key(), true));
}

/**
 * Whether a typed account name can be accepted at all: it must not start or
 * end with whitespace or contain control characters. No account has such a
 * name, and refusing them leaves one spelling per account for the
 * throttling counts.
 *
 * @param string $username The account name as typed.
 *
 * @return bool
 */
function auth_username_well_formed(string $username) : bool {
	return preg_match('/^[\s\p{Z}]|[\s\p{Z}]$|[\x00-\x1f\x7f]/u', $username) === 0;
}

/**
 * The identity that the per-account throttling counts are kept for.
 *
 * Once the account record is known, as at the second factor, it is the
 * user_auth id, so two accounts whose names compare alike never share a
 * count. Before that it is the typed name in the form the realm's backend
 * resolves it in: for the local realm the user_auth collation (see
 * auth_throttle_account_key()); for directory realms the name trimmed and
 * with runs of whitespace collapsed to one space, then compared the same way
 * (the directory realm's users are kept in user_auth too).
 *
 * @param string   $account The account name as typed.
 * @param string   $realm   Realm token: local, ldap or domain.
 * @param int|null $userId  The user_auth id, when the account is already resolved.
 *
 * @return string
 */
function auth_throttle_identity(string $account, string $realm, ?int $userId = null) : string {
	if ($userId !== null) {
		return 'id:' . $userId;
	}

	if ($realm === 'local') {
		return auth_throttle_account_key($account);
	}

	return 'd' . auth_throttle_account_key((string) preg_replace('/\s+/u', ' ', trim($account)));
}

/**
 * Build the limiters for one kind of authentication attempt from the
 * Sign-in Throttling settings, each a sliding window over the Throttling
 * Interval:
 *
 * - address: every attempt from one client address;
 * - account: attempts for one identity (see auth_throttle_identity()) from
 *   one client address;
 * - user (second factor and identity confirmation only): attempts for one
 *   account from any address. Only a session that has already passed the
 *   password step can make one, so no one else can use this count against
 *   the account.
 *
 * A limit of 0 disables that count.
 *
 * @param string                     $action   login, 2fa, confirm or reset; each has its own counts.
 * @param string                     $address  The resolved client address.
 * @param string                     $identity The identity, from auth_throttle_identity().
 * @param \Cacti\RateLimiter\Storage $storage  Where the counts are kept.
 *
 * @return array<string, ?\Cacti\RateLimiter\Limiter> Keyed by count; null when disabled.
 */
function auth_throttle_limiters(string $action, string $address, string $identity, \Cacti\RateLimiter\Storage $storage) : array {
	$window = (int) read_config_option('auth_throttle_interval') ?: 600;
	$unit   = auth_throttle_address($address);
	$counts = [
		'address' => [$unit, 'auth_throttle_address_limit'],
		'account' => [$unit . "\0" . $identity, 'auth_throttle_account_limit'],
	];

	if ($action === '2fa' || $action === 'confirm') {
		$counts['user'] = [$identity, 'auth_throttle_2fa_limit'];
	}

	$limiters = [];

	foreach ($counts as $count => [$key, $setting]) {
		$max = (int) read_config_option($setting);

		$limiters[$count] = $max > 0
			? (new \Cacti\RateLimiter\LimiterFactory(new \Cacti\RateLimiter\LimiterConfig('auth_' . $action . '_' . $count, \Cacti\RateLimiter\Policy::SlidingWindow, $max, $window), $storage))->forKey($key)
			: null;
	}

	return $limiters;
}

/**
 * Log, once per request, that sign-in throttling could not do its work.
 *
 * @param \Throwable $problem What went wrong.
 * @param string     $outcome What that means for the request.
 *
 * @return void
 */
function auth_throttle_unavailable(\Throwable $problem, string $outcome) : void {
	static $reported = false;

	if (!$reported) {
		$reported = true;

		cacti_log('ERROR: Sign-in throttling is unavailable, ' . $outcome . ': ' . $problem->getMessage(), false, 'AUTH');
	}
}

/**
 * Count one authentication attempt before any credential is checked.
 *
 * The account counts are charged on every attempt; the shared address count
 * only when the account counts allow it. When any is over its limit the
 * attempt is throttled: the caller must refuse it with its usual
 * generic failure response, without checking credentials. This function
 * logs the throttled attempt, including the fail2ban line with reason
 * "rate_limited".
 *
 * An attempt whose count cannot be updated because other requests hold the
 * record (a lock wait timeout, or a deadlock that outlasts the retries), or
 * whose count would outgrow its column, is throttled too: it was not
 * counted, and letting it through would let a flood of parallel attempts
 * bypass the limit.
 *
 * Throttling fails open whenever it cannot run at all: its table is missing,
 * for example before the database upgrade has run; the database refuses or
 * loses the write (read-only, full, disconnected); there is no database
 * connection; or the limiter or its settings cannot be loaded. Then the
 * attempt proceeds and the problem is logged once for the request. The
 * account lockout still applies.
 *
 * @param string                          $action  login, 2fa, confirm or reset.
 * @param string                          $account The account name the attempt is for.
 * @param string                          $realm   Realm token for the log: local, ldap or domain.
 * @param \Cacti\RateLimiter\Storage|null $storage Where the counts are kept; the database by default.
 * @param int|null                        $userId  The user_auth id, when the account is already resolved.
 *
 * @return \Cacti\RateLimiter\Decision|null The refusal when throttled, otherwise null.
 */
function auth_throttle_attempt(string $action, string $account, string $realm, ?\Cacti\RateLimiter\Storage $storage = null, ?int $userId = null) : ?\Cacti\RateLimiter\Decision {
	$address = (string) get_client_addr();

	$reason = 'Too many';

	try {
		$storage ??= auth_throttle_storage();

		if ($storage === null) {
			return null;
		}

		$limiters = array_filter(auth_throttle_limiters($action, $address, auth_throttle_identity($account, $realm, $userId), $storage));
		$shared   = $limiters['address'] ?? null;
		unset($limiters['address']);

		// Ask the per-account counts first. The address count is shared by
		// everyone behind one NAT or proxy, so an attempt those counts already
		// refuse must not use it up.
		$decision = $limiters !== [] ? (new \Cacti\RateLimiter\CompoundLimiter(...array_values($limiters)))->attempt() : null;

		if ($shared !== null && ($decision === null || $decision->allowed())) {
			$decision = $shared->attempt();
		}
	} catch (\Cacti\RateLimiter\Exception\StorageContentionException) {
		// The count is held by other requests for the same key. Letting this
		// attempt through uncounted would let parallel attempts bypass the limit.
		$reason   = 'Busy record for';
		// Ask the client to come back once the record's lock bound has passed.
		$decision = new \Cacti\RateLimiter\Decision(false, 0, \Cacti\RateLimiter\Time::toDateTime(microtime(true) + 2), null);
	} catch (\Throwable $e) {
		auth_throttle_unavailable($e, 'the attempt was not counted');

		return null;
	}

	if ($decision === null || $decision->allowed()) {
		return null;
	}

	cacti_log(sprintf("LOGIN FAILED: %s %s attempts from IP address '%s' for user '%s', throttled for %d seconds.", $reason, $action, $address, auth_log_value($account), $decision->retryAfterSeconds()), false, 'AUTH');

	auth_log_failure($account, $realm, 'rate_limited');

	return $decision;
}

/**
 * Forget the counts tied to an account after a successful attempt, so that
 * someone who mistyped a few times and then succeeded starts again from
 * zero. The per-address count is kept.
 *
 * @param string                          $action  login, 2fa, confirm or reset.
 * @param string                          $account The account name that succeeded.
 * @param string                          $realm   Realm token: local, ldap or domain.
 * @param \Cacti\RateLimiter\Storage|null $storage Where the counts are kept; the database by default.
 * @param int|null                        $userId  The user_auth id, when the account is already resolved.
 *
 * @return void
 */
function auth_throttle_clear(string $action, string $account, string $realm, ?\Cacti\RateLimiter\Storage $storage = null, ?int $userId = null) : void {
	try {
		$storage ??= auth_throttle_storage();

		if ($storage === null) {
			return;
		}

		$limiters = auth_throttle_limiters($action, (string) get_client_addr(), auth_throttle_identity($account, $realm, $userId), $storage);

		unset($limiters['address']);

		foreach (array_filter($limiters) as $limiter) {
			$limiter->clear();
		}
	} catch (\Throwable $e) {
		auth_throttle_unavailable($e, 'a count was not cleared');
	}
}

/**
 * The realm a password sign-in actually authenticates against.
 *
 * With local authentication every attempt is local (0). With LDAP or Login
 * Providers the dropdown offers Local (0, or the legacy 1) and the Login
 * Providers that take a password (1000 and up, as listed by
 * get_auth_realms()). Any other value is not offered, so the attempt is
 * refused.
 *
 * @param int $authMethod The configured authentication method.
 * @param int $dropdown   The realm the sign-in form submitted.
 *
 * @return int|null The realm, or null for a value the method does not offer.
 */
function auth_login_realm(int $authMethod, int $dropdown) : ?int {
	if ($authMethod === AUTH_METHOD_CACTI || $dropdown <= 1) {
		return 0;
	}

	return $dropdown >= 1000 && array_key_exists($dropdown, get_auth_realms(true)) ? $dropdown : null;
}

/**
 * Record a failed password sign-in: the user_log row, the log lines (the
 * AUTH FAILURE line for fail2ban fires here, once per attempt, for every
 * realm; auth_process_lockout() deliberately does not emit its own). The
 * account's throttling count was charged before the credential check.
 *
 * @param string $username The account name as typed.
 * @param int    $dropdown The realm the sign-in form submitted, which names the realm in the log.
 * @param int    $realm    The realm the attempt authenticated against.
 *
 * @return void
 */
function auth_login_record_failure(string $username, int $dropdown, int $realm) : void {
	$id = db_fetch_cell_prepared('SELECT id
		FROM user_auth
		WHERE username = ?
		AND realm = ?',
		[$username, $realm]
	);

	$realm_name = match (true) {
		$dropdown <= 1  => 'Local',
		$dropdown === 2 => 'LDAP',
		default         => 'Domains LDAP',
	};

	// BAD username/password builtin and LDAP
	db_execute_prepared('INSERT IGNORE INTO user_log
		(username, user_id, result, ip, time)
		VALUES (?, ?, 0, ?, NOW())',
		[$username, !empty($id) ? $id : 0, get_client_addr()]
	);

	cacti_log('LOGIN FAILED: ' . $realm_name . " login failed for user '" . $username . "' from IP address '" . get_client_addr() . "'.", false, 'AUTH');

	auth_log_failure($username, auth_realm_token($realm), !empty($id) ? 'bad_password' : 'no_such_user');
}

/**
 * Refuse a sign-in for an account over its count of failed attempts, without
 * handing the password to any provider, in the way a wrong password is
 * refused: the same message, the same records (auth_login_record_failure())
 * and a password hash check of the same cost: like the local provider, only
 * for a non-empty password, against an enabled account's stored hash,
 * otherwise cacti_password_decoy_hash(). The result is discarded, so the work
 * is the same whether or not the password matches.
 *
 * @param string $username The account name as typed.
 * @param string $password The password as typed.
 * @param int    $dropdown The realm the sign-in form submitted.
 * @param int    $realm    The realm the attempt authenticates against.
 *
 * @return void
 */
function auth_login_withhold(string $username, string $password, int $dropdown, int $realm) : void {
	global $error, $error_msg;

	if (trim($password) != '') {
		// Check what the local provider checks for a wrong password, and discard
		// the result: an enabled account's stored hash, otherwise the decoy at
		// the cost new hashes use. The work an older stored hash lacks is filled
		// in as for a wrong password, and also when the password matches: the
		// attempt is refused either way and must not answer sooner for a match.
		$stored = (string) db_fetch_cell_prepared("SELECT IF(enabled = 'on', password, '') AS password FROM user_auth WHERE username = ? AND realm = ?", [$username, $realm], 'password', false);

		$hash = $stored !== '' ? $stored : cacti_password_decoy_hash();

		foreach (cacti_password_login_forms($password) as $form) {
			compat_password_verify($form, $hash);
			cacti_password_fill_login_work($form, $hash);
		}
	}

	$error     = true;
	$error_msg = __('Access Denied!  Login Failed.');

	auth_login_record_failure($username, $dropdown, $realm);
}

/**
 * The count of failed attempts, from one client address, for one user_auth
 * account, under the per-account limit; null when that limit is disabled.
 *
 * The counts taken before the credential check are keyed on the name as
 * typed, and a backend may resolve several spellings to one account, so
 * failures are also counted against the account they resolved to.
 *
 * @param string                     $action  login.
 * @param int                        $userId  The user_auth id of the account.
 * @param \Cacti\RateLimiter\Storage $storage Where the counts are kept.
 *
 * @return \Cacti\RateLimiter\Limiter|null The limiter, or null when the per-account limit is disabled.
 */
function auth_throttle_resolved_limiter(string $action, int $userId, \Cacti\RateLimiter\Storage $storage) : ?\Cacti\RateLimiter\Limiter {
	$max = (int) read_config_option('auth_throttle_account_limit');

	if ($max < 1) {
		return null;
	}

	$config = new \Cacti\RateLimiter\LimiterConfig('auth_' . $action . '_resolved', \Cacti\RateLimiter\Policy::SlidingWindow, $max, (int) read_config_option('auth_throttle_interval') ?: 600);

	return (new \Cacti\RateLimiter\LimiterFactory($config, $storage))->forKey(auth_throttle_address((string) get_client_addr()) . "\0id:" . $userId);
}

/**
 * Charge one attempt to the account a name resolves to in $realm, before its
 * credentials are checked. The charge is taken under the storage lock, so
 * parallel attempts cannot all pass while the count is nearly full. A
 * successful sign-in clears the count (auth_throttle_resolved_clear()). A
 * refused attempt is not recorded, so refusals never push the count further
 * ahead than one window past the last attempt that was let through. When the count is full the attempt must be
 * refused; a record held by other requests counts as full, storage that
 * cannot be used does not.
 *
 * @param string                          $action   login.
 * @param string                          $username The account name as typed.
 * @param int                             $realm    The realm the attempt authenticates against.
 * @param \Cacti\RateLimiter\Storage|null $storage  Where the counts are kept; the database by default.
 *
 * @return array{refused: bool, id: ?int} Whether to refuse, and the account charged or refused.
 */
function auth_throttle_resolved_charge(string $action, string $username, int $realm, ?\Cacti\RateLimiter\Storage $storage = null) : array {
	$id = null;

	try {
		$storage ??= auth_throttle_storage();
		$found     = $storage === null ? false : db_fetch_cell_prepared('SELECT id FROM user_auth WHERE username = ? AND realm = ?', [$username, $realm]);
		$id        = empty($found) ? null : (int) $found;
		$limiter   = $id === null ? null : auth_throttle_resolved_limiter($action, $id, $storage);

		if ($limiter === null) {
			return ['refused' => false, 'id' => null];
		}

		if ($limiter->attempt()->allowed()) {
			return ['refused' => false, 'id' => $id];
		}
	} catch (\Cacti\RateLimiter\Exception\StorageContentionException) {
		// The count cannot be charged now; refuse rather than let the attempt through uncounted.
	} catch (\Throwable $e) {
		auth_throttle_unavailable($e, 'an account count was not charged');

		return ['refused' => false, 'id' => null];
	}

	cacti_log(sprintf("LOGIN FAILED: Too many failed %s attempts from IP address '%s' for user '%s', refused before the credential check.", $action, (string) get_client_addr(), auth_log_value($username)), false, 'AUTH');

	return ['refused' => true, 'id' => $id];
}

/**
 * Forget the failures charged to an account after it signed in from this
 * address, as the per-name count is forgotten, so both start again from zero.
 *
 * @param string                          $action  login.
 * @param int                             $userId  The user_auth id of the account that signed in.
 * @param \Cacti\RateLimiter\Storage|null $storage Where the counts are kept; the database by default.
 *
 * @return void
 */
function auth_throttle_resolved_clear(string $action, int $userId, ?\Cacti\RateLimiter\Storage $storage = null) : void {
	try {
		$storage ??= auth_throttle_storage();

		if ($storage !== null) {
			auth_throttle_resolved_limiter($action, $userId, $storage)?->clear();
		}
	} catch (\Throwable $e) {
		auth_throttle_unavailable($e, 'a count was not cleared');
	}
}

/**
 * Remove expired sign-in throttling counts. Called by poller maintenance.
 *
 * @param \Cacti\RateLimiter\Storage|null $storage Where the counts are kept; the database by default.
 *
 * @return int The number of counts removed.
 */
function auth_throttle_purge(?\Cacti\RateLimiter\Storage $storage = null) : int {
	try {
		$storage ??= auth_throttle_storage();

		return $storage?->purgeExpired(microtime(true)) ?? 0;
	} catch (\Throwable $e) {
		cacti_log('WARNING: Expired sign-in throttling counts were not removed: ' . $e->getMessage(), false, 'MAINT');

		return 0;
	}
}

/**
 * Called when a user login attempt fails to increment or lockout the user
 * if there is an error, the globals error and error_msg will be set to notify the caller
 * that a lockout is present and not to proceed with login.
 *
 * @param string $username The username of the user attempting to log in.
 * @param int    $realm    The authentication realm.
 */
function auth_process_lockout(string $username, int $realm) : void {
	global $error, $error_msg;

	// Mark failed login attempts
	$secPassLockFailed = read_config_option('secpass_lockfailed');

	if ($secPassLockFailed > 0) {
		$max = intval($secPassLockFailed);

		if ($max > 0) {
			$user = db_fetch_row_prepared('SELECT id, username, enabled, lastfail, failed_attempts, `locked`, password
				FROM user_auth
				WHERE username = ?
				AND realm = ?',
				[$username, $realm]);

			if (is_array($user) && cacti_sizeof($user)) {
				if ($user['enabled'] == '') {
					cacti_log(sprintf("LOGIN FAILED: Login failed for user '%s' from IP address '%s'. User account disabled.", $username, get_client_addr()), false, 'AUTH');

					$error     = true;
					$error_msg = __('Access Denied!  Login Disabled.');
				}

				// Increment the counter in the database rather than reading it,
				// adding one in PHP and writing it back. Concurrent failed logins
				// would otherwise each read the same value and write the same +1,
				// undercounting and letting an attacker exceed secpass_lockfailed
				// before the account locks.
				db_execute_prepared("UPDATE user_auth
					SET lastfail = ?, failed_attempts = failed_attempts + 1
					WHERE username = ?
					AND realm = ?
					AND enabled = 'on'",
					[time(), $username, $realm]);

				$failed = (int) db_fetch_cell_prepared('SELECT failed_attempts
					FROM user_auth
					WHERE username = ?
					AND realm = ?',
					[$username, $realm]);

				cacti_log(sprintf('LOGIN FAILED: User \'%s\' failed authentication, incrementing lockout (%d of %d)',$username, $failed, $max), false, 'AUTH', POLLER_VERBOSITY_LOW);

				if ($failed >= $max) {
					db_execute_prepared("UPDATE user_auth
						SET `locked` = 'on'
						WHERE username = ?
						AND realm = ?
						AND enabled = 'on'",
						[$username, $realm]);

					$user['locked'] = 'on';
				}

				if ($user['locked'] == 'on') {
					cacti_log(sprintf("LOGIN FAILED: Login failed for user '%s' from IP address '%s'. Account is locked out.", $username, get_client_addr()), false, 'AUTH');

					$error     = true;
					$error_msg = __('Your account has been locked.  Please contact your Administrator.');
				} else {
					cacti_log(sprintf("LOGIN FAILED: Login failed for user '%s' from IP address '%s'.", $username, get_client_addr()), false, 'AUTH');

					// error
					$error     = true;
					$error_msg = __('Access Denied!  Login Failed.');
				}
			} else {
				cacti_log(sprintf("LOGIN FAILED: Login failed to find user '%s' from IP address '%s'.", $username, get_client_addr()), false, 'AUTH');

				$error     = true;
				$error_msg = __('Access Denied!  Login Failed.');
			}
		}
	}
}

/**
 * Login a basic auth account or generate an error
 * if there is an error, the globals error and error_msg will be set to notify the caller
 * that a lockout is present and not to proceed with login.  This function will also
 * exit and return html to the display to notify the user of critical errors.
 *
 * @param string $username The username provided by the web server for authentication.
 *
 * @return array The user data from the database if authentication is successful.
 */
function basic_auth_login_process(string $username) : array {
	global $error, $error_msg;

	if (empty($username)) {
		cacti_log('ERROR: No username passed with Web Basic Authentication enabled. From IP Address ' . get_client_addr(), false, 'AUTH');
		auth_display_custom_error_message(__('Web Basic Authentication configured, but no username was passed from the web server. Please make sure you have authentication enabled on the web server.'));

		exit;
	}

	// Locate user in database
	$user = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE username = ?
		AND realm = 2',
		[$username]);

	if (!is_array($user) && get_template_account($username) == 0 && get_guest_account() === 0) {
		$error     = true;
		$error_msg = __esc('%s authenticated by Web Server, but both Template and Guest Users are not defined in Cacti.', $username);

		cacti_log(sprintf("LOGIN FAILED: User '%s' from IP address %s authenticated by Web Server, but both Template and Guest Users are not defined in Cacti. Exiting.", $username, get_client_addr()), false, 'AUTH');

		auth_display_custom_error_message($error_msg);

		exit;
	}

	return is_array($user) ? $user : [];
}

/**
 * Tells whether an LDAP DN search failed because the directory rejected the
 * search account (Specific Searching DN and password), or because that
 * account is not configured. The user's own password is not checked by the
 * search, so these failures are configuration errors rather than login attempts.
 *
 * @param mixed $response The response from Ldap::Search().
 *
 * @return bool True when the search account was rejected or is not configured.
 */
function auth_ldap_search_account_failed(mixed $response) : bool {
	if (!is_array($response) || !isset($response['error_num'])) {
		return false;
	}

	return in_array((int) $response['error_num'], [1, 16], true);
}

/**
 * Records a rejected or missing LDAP search account as a critical error and
 * notifies the primary administrator, at most once an hour.
 *
 * @param string $source     The authentication source, for example the Login Provider name.
 * @param string $error_text The directory error text.
 *
 * @return string The message to show the user.
 */
function auth_ldap_search_account_rejected(string $source, string $error_text) : string {
	cacti_log(sprintf('CRITICAL: The LDAP search account for %s was rejected or is not configured, so no LDAP user can log in: %s', $source, $error_text), false, 'AUTH');

	// Notify once an hour by default rather than on every login attempt.
	if (debounce_run_notification('ldap_search_account', 3600)) {
		admin_email(__('Cacti LDAP Search Account Error'),
			__('The LDAP directory rejected the search account (Distinguished Name and password) configured for %s, or it is not configured.  No LDAP user can log in until it is corrected.  Directory response: %s', html_escape($source), html_escape($error_text)));
	}

	return __('Access Denied!  Login is unavailable because of a directory configuration error.  Please contact support.');
}

/**
 * Tells whether an LDAP DN search failed because of the directory server or
 * Cacti's LDAP configuration rather than the username being looked up.  The
 * search binds with an administrator stored credential (or anonymously), so
 * the person logging in controls only the username.  These failures are an
 * operations problem that every user hits the same way, not a brute force
 * signal, and must not count toward the account lockout.
 *
 * DN search error_num values, from Ldap::Search() and Ldap::Connect():
 *
 *   #   LdapError constant      Cause                                    Class
 *   --  ----------------------  ---------------------------------------  ---------------
 *   0   Success                 DN found                                 none
 *   1   Failure                 Search account bind rejected             search account
 *   2   UndefinedUsername       The typed username is empty              per-username
 *   3   ProtocolErrorVersion    Unable to set the protocol version       directory
 *   4   ProtocolErrorReferral   Unable to set the referrals option       directory
 *   5   ProtocolErrorTls        Unable to start TLS                      directory
 *   6   MissingLdapObject       Unable to create the connection object   directory
 *   7   ProtocolErrorGeneral    Protocol error on bind                   directory
 *   8   InsufficientAccess      Search account lacks access              directory
 *   9   ConnectionUnavailable   Unable to connect to the server          directory
 *   10  ConnectionTimeout       Connection timeout                       directory
 *   11  ProtocolErrorBind       General bind error                       directory
 *   12  SearchFoundNoGroup      Group DN not found (not from a search)   directory
 *   13  SearchFoundMultiUser    More than one matching user              per-username
 *   14  SearchFoundNoUser       Unable to find users DN (Getcn() only)   per-username
 *   15  SearchFoundNoUserDN     Search ran and found no entry            per-username
 *   16  UndefinedDnOrPassword   Search DN and password not configured    search account
 *   17  EmptyPassword           Empty password (not from a search)       per-username
 *   18  SearchFailed            Search could not run: invalid base or    directory
 *                               filter, denied access, server error
 *   99  Disabled                PHP LDAP not enabled                     directory
 *
 * Search account codes are handled by auth_ldap_search_account_failed().  A
 * Login Provider with no LDAP server configured is also a directory error;
 * LdapLoginProvider reports it without running a search.
 *
 * @param mixed $response The response from Ldap::Search().
 *
 * @return bool True when the directory or its configuration failed.
 */
function auth_ldap_directory_failed(mixed $response) : bool {
	if (!is_array($response) || !isset($response['error_num'])) {
		return false;
	}

	return in_array((int) $response['error_num'], [3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 18, 99], true);
}

/**
 * Records an unreachable or misconfigured LDAP directory as a critical error
 * and notifies the primary administrator, at most once an hour by default.
 *
 * @param string $source     The authentication source, for example the Login Provider name.
 * @param string $error_text The directory error text.
 *
 * @return string The message to show the user.
 */
function auth_ldap_directory_error(string $source, string $error_text) : string {
	cacti_log(sprintf('CRITICAL: The LDAP directory for %s is unreachable or misconfigured, so no LDAP user can log in: %s', $source, $error_text), false, 'AUTH');

	if (debounce_run_notification('ldap_directory_error', 3600)) {
		admin_email(__('Cacti LDAP Directory Error'),
			__('Cacti could not search the LDAP directory configured for %s because the directory server is unreachable or the LDAP configuration is wrong.  No LDAP user can log in until it is corrected.  Directory response: %s', html_escape($source), html_escape($error_text)));
	}

	return __('Access Denied!  Login is unavailable because of a directory configuration error.  Please contact support.');
}

/**
 * Login through a Login Provider (LDAP, Active Directory, SAML2, or OpenID).
 *
 * SAML2 and OpenID are redirect-only flows and cannot authenticate from a
 * posted username/password, so a realm resolving to one of those types is
 * rejected here; those providers are driven from login_sso.php instead.
 *
 * @param string $username The username of the user attempting to log in.
 *
 * @return array The user information if the login was successful, otherwise an empty array.
 */
function login_providers_login_process(string $username) : array {
	global $realm, $error, $error_msg;

	$realm    = gfrv('realm');
	$password = gnrv('login_password');

	if ($username == '') {
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log('LOGIN FAILED: Empty Provider Username provided, from IP address ' . get_client_addr(), false, 'AUTH');

		return [];
	}

	/**
	 * get_auth_realms() builds the realm dropdown, so a realm it does not list was
	 * never on offer and must not reach the branches below. The check runs before
	 * the lockout bookkeeping so a forged realm cannot scatter an account's failure
	 * counters across realms that do not exist.
	 */
	if (!array_key_exists($realm, get_auth_realms(true))) {
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log(sprintf("LOGIN FAILED: Unknown Login Realm '%s' provided for user '%s' from IP address %s", $realm, $username, get_client_addr()), false, 'AUTH');

		return [];
	}

	auth_checkclear_lockout($username, $realm);

	if (auth_process_lockout_check($username, $realm)) {
		return [];
	}

	if ($realm < 1000 || $password == '') {
		/**
		 * Realms below 1000 are the local and legacy realms, so there is no
		 * login_providers row to authenticate against. Without this arm the call
		 * returned an empty user with $error still false, which auth_login.php
		 * treats as an authenticated user with no account yet and provisions from
		 * the template.
		 */
		$error     = true;
		$error_msg = $password == '' ? __('Access Denied!  No password provided by user.') : __('Access Denied!  Login Failed.');

		cacti_log(sprintf("LOGIN FAILED: Login Realm '%s' is not a credential-based Login Provider for user '%s' from IP address %s", $realm, $username, get_client_addr()), false, 'AUTH');

		auth_process_lockout($username, $realm);

		return [];
	}

	$provider = LoginProviderFactory::fromRealm((int) $realm);

	if (!$provider instanceof CredentialLoginProviderInterface) {
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log(sprintf("LOGIN FAILED: Login Realm '%s' is not a credential-based Login Provider for user '%s' from IP address %s", $realm, $username, get_client_addr()), false, 'AUTH');

		return [];
	}

	$result = $provider->authenticate($username, $password);

	if (!$result->success) {
		$error     = true;
		$error_msg = $result->error !== '' ? $result->error : __('Access Denied!  Login Failed.');

		cacti_log(sprintf("LOGIN FAILED: Provider '%s' Error for user '%s' from IP address %s", $provider->getName(), $username, get_client_addr()), false, 'AUTH');

		// Only an actual wrong username/password counts toward the lockout
		// counter - an LDAP outage or a group-membership denial is not
		// evidence of a credential-guessing attempt against this account.
		if ($result->isCredentialFailure) {
			auth_process_lockout($username, $realm);
		}

		return [];
	}

	cacti_log(sprintf("LOGIN: User '%s' Authenticated via Provider '%s' from IP address %s", $result->username, $provider->getName(), get_client_addr()), false, 'AUTH');

	$user = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE username = ?
		AND realm = ?',
		[$result->username, $realm]);

	$user = is_array($user) ? $user : [];

	$templateUserId = $provider->getTemplateUserId();

	if (!cacti_sizeof($user) && $templateUserId > 0 && $result->username != '') {
		$template = db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE id = ?',
			[$templateUserId]);

		$template = is_array($template) ? $template : [];

		if (!cacti_sizeof($template)) {
			$error     = true;
			$error_msg = __('Access Denied!  Template user id %s does not exist.  Please contact your Administrator.', $templateUserId);

			cacti_log("LOGIN FAILED: Template user id '" . $templateUserId . "' does not exist.", false, 'AUTH');

			return [];
		}

		cacti_log("NOTE: User '" . $result->username . "' does not exist, copying template user", false, 'AUTH');

		user_copy($template['username'], $result->username, 0, $realm, false, [
			'full_name'     => $result->claims['full_name'] ?? '',
			'email_address' => $result->claims['email'] ?? '',
		]);

		$user = db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE username = ?
			AND realm = ?',
			[$result->username, $realm]);

		$user = is_array($user) ? $user : [];
	}

	if (!cacti_sizeof($user)) {
		$error     = true;
		$error_msg = __('Access Denied!  Provider template is not configured.  Please contact your Administrator.');

		cacti_log("LOGIN FAILED: user '" . $result->username . "' authenticated but the provider has no template and no existing account.", false, 'AUTH');

		return [];
	}

	// Reconcile automatic User Group assignments so group changes in the
	// directory/IdP take effect on this login.
	if (method_exists($provider, 'applyAutoAssignments')) {
		$provider->applyAutoAssignments((int) $user['id'], $result->username, $result->claims['groups'] ?? []);
	}

	return $user;
}

/**
 * Validate a given password for various password rules
 *
 * @param string $password The password to be checked.
 *
 * @return string Returns 'ok' if the password meets all criteria, otherwise returns an error message.
 */
function secpass_check_pass(string $password) : string {
	$minlen = read_config_option('secpass_minlen');

	if (strlen($password) < $minlen) {
		return __('Password must be at least %d characters!', $minlen);
	}

	if (read_config_option('secpass_reqnum') == 'on' &&
		str_replace(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], '', $password) == $password
	) {
		return __('Your password must contain at least 1 numerical character!');
	}

	if (read_config_option('secpass_reqmixcase') == 'on' && cacti_strtolower($password) == $password) {
		return __('Your password must contain a mix of lower case and upper case characters!');
	}

	if (read_config_option('secpass_reqspec') == 'on' &&
		str_replace(['~', '`', '!', '@', '#', '$', '%', '^', '&', '*', '(', ')', '-', '_', '+', '=', '[', '{', ']', '}', ';', ':', '<', ',', '.', '>', '?', '|', '/', '\\'], '', $password) == $password
	) {
		return __('Your password must contain at least 1 special character!');
	}

	if (read_config_option('secpass_pwnedcheck') == 'on') {
		$sha1    = cacti_strtoupper(sha1($password));
		$suffix  = substr($sha1,5);
		$options = [
			CURLOPT_RETURNTRANSFER => true,   // return web page
			CURLOPT_HEADER	        => false,  // don't return headers
			CURLOPT_FOLLOWLOCATION => true,   // follow redirects
			CURLOPT_MAXREDIRS      => 10,     // stop after 10 redirects
			CURLOPT_ENCODING       => '',     // handle compressed
			CURLOPT_USERAGENT      => 'test', // name of client
			CURLOPT_AUTOREFERER    => true,   // set referrer on redirect
			CURLOPT_CONNECTTIMEOUT => 120,    // time-out on connect
			CURLOPT_TIMEOUT	       => 120,    // time-out on response
		];

		$ch = curl_init('https://api.pwnedpasswords.com/range/' . substr($sha1,0,5));
		curl_setopt_array($ch, $options);

		$content  = curl_exec($ch);

		$lines = is_string($content) ? explode("\r\n", $content) : [];
		$count = 0;

		foreach ($lines as $line) {
			$result = explode(':', $line);

			if ($result[0] == $suffix) {
				$count = $result[1];
			}
		}

		if ($count >= read_config_option('secpass_pwnedcount')) {
			return __('This password appears to be a well known password, please use a different one');
		}
	}

	return 'ok';
}

/**
 * Checks for password reuse for local accounts
 *
 * @param int    $id       The user ID.
 * @param string $password The password to check.
 *
 * @return bool Returns true if the password is not in the history, false otherwise.
 */
function secpass_check_history(int $id, string $password) : bool {
	$history = intval(read_config_option('secpass_history'));

	if ($history > 0) {
		$user = db_fetch_row_prepared("SELECT password, password_history
			FROM user_auth
			WHERE id = ?
			AND realm = 0
			AND enabled = 'on'",
			[$id]);

		if (!cacti_sizeof($user)) {
			return true;
		}

		// Only the password as typed counts. A user whose stored password had been
		// cut (cacti_password_login_forms()) may then set the whole one.
		if (compat_password_verify($password, $user['password'])) {
			return false;
		}

		$passes = explode('|', is_string($user['password_history']) ? $user['password_history'] : '');

		// Double check this in case the password history setting was changed
		while (cacti_count($passes) > $history) {
			array_shift($passes);
		}

		if (!empty($passes)) {
			foreach ($passes as $hash) {
				if (compat_password_verify($password, $hash)) {
					return false;
				}
			}
		}
	}

	return true;
}

/**
 * Checks that Cacti ras_public_key is present.  If not
 * it will insert the information into the Cacti database.
 */
function rsa_check_keypair() : void {
	$public_key = read_config_option('rsa_public_key');

	if (!$public_key) {
		$private     = RSA::createKey(2048);
		$public      = $private->getPublicKey();
		$fingerprint = $public->getFingerprint();

		db_execute_prepared("INSERT INTO settings
			(`name`, `value`) VALUES ('rsa_public_key', ?), ('rsa_private_key', ?), ('rsa_fingerprint', ?)",
			[$public, $private, $fingerprint]);
	}
}

/**
 * Returns the raw per-installation symmetric key used by
 * cacti_encrypt_secret()/cacti_decrypt_secret(), generating and persisting
 * a new one on first use. Modeled on plugin_servcheck's
 * servcheck_encrypt_credential() key handling, but Cacti-wide (a `settings`
 * row, not a per-user setting) since callers like Login Providers store
 * secrets that are shared server-wide configuration, not owned by a user.
 *
 * @return string The raw (binary) 256-bit key.
 *
 * @throws \RuntimeException If the persisted key is present but corrupt
 *                           (not valid base64, or not exactly 32 bytes
 *                           once decoded). Silently substituting a fresh,
 *                           unpersisted key here would make every existing
 *                           ciphertext permanently undecryptable and every
 *                           newly encrypted value unreadable on the very
 *                           next request, without any indication why.
 */
function cacti_secret_key() : string {
	$key = read_config_option('secret_encryption_key');

	if (empty($key)) {
		$key = base64_encode(random_bytes(32));

		// INSERT IGNORE: if a concurrent request already generated and stored
		// a key, keep that one rather than clobbering it with a second,
		// mutually-incompatible key that would strand the loser's ciphertext.
		db_execute_prepared('INSERT IGNORE INTO settings (`name`, `value`) VALUES (?, ?)', ['secret_encryption_key', $key]);

		$key = (string) read_config_option('secret_encryption_key', true);
	}

	$decoded = base64_decode($key, true);

	if ($decoded === false || strlen($decoded) !== 32) {
		throw new \RuntimeException('The secret_encryption_key setting is missing or corrupt; encrypted secrets cannot be read or written until it is restored.');
	}

	return $decoded;
}

/**
 * Encrypts an arbitrary secret (e.g. a pasted SAML private key) for storage,
 * using Cacti's per-installation AES-256-GCM key. Modeled on plugin_servcheck's
 * servcheck_encrypt_credential(): a fresh random IV per call, prefixed onto
 * the ciphertext and base64-encoded as a single stored string. GCM's
 * authentication tag is stored alongside so decryption can detect a
 * tampered/corrupted database value instead of silently accepting it.
 *
 * @param string $plaintext The secret to encrypt.
 *
 * @return string The base64-encoded IV + tag + ciphertext, or '' for an empty input.
 *
 * @throws \RuntimeException If the per-installation key is missing/corrupt; see cacti_secret_key().
 */
function cacti_encrypt_secret(string $plaintext) : string {
	return cacti_encrypt_secret_with_key($plaintext, cacti_secret_key());
}

/**
 * Decrypts a secret produced by cacti_encrypt_secret(). Degrades to false
 * (rather than throwing) when the per-installation key itself is
 * missing/corrupt, since a read failure must not crash the whole page -
 * callers already treat false as "cannot use this secret".
 *
 * @param string $ciphertext The base64-encoded IV + tag + ciphertext.
 *
 * @return string|false The decrypted secret, '' for an empty input, or false
 *                      if the stored data or the encryption key is invalid.
 */
function cacti_decrypt_secret(string $ciphertext) : string|false {
	try {
		$key = cacti_secret_key();
	} catch (\RuntimeException $e) {
		cacti_log('ERROR: ' . $e->getMessage(), false, 'AUTH');

		return false;
	}

	return cacti_decrypt_secret_with_key($ciphertext, $key);
}

/**
 * Core encryption logic behind cacti_encrypt_secret(), split out so it can
 * be exercised against an explicit key (e.g. in unit tests) without the
 * `settings` table key-persistence cacti_secret_key() requires.
 *
 * @param string $plaintext The secret to encrypt.
 * @param string $key       The raw (binary) 256-bit AES key.
 *
 * @return string The base64-encoded IV + tag + ciphertext, or '' for an empty input.
 */
function cacti_encrypt_secret_with_key(string $plaintext, string $key) : string {
	if ($plaintext === '') {
		return '';
	}

	$iv  = openssl_random_pseudo_bytes(openssl_cipher_iv_length(CACTI_SECRET_CIPHER));
	$tag = '';

	$encrypted = openssl_encrypt($plaintext, CACTI_SECRET_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', CACTI_SECRET_TAG_LENGTH);

	if ($encrypted === false) {
		throw new \RuntimeException('Failed to encrypt secret.');
	}

	return base64_encode($iv . $tag . $encrypted);
}

/**
 * Core decryption logic behind cacti_decrypt_secret(); see
 * cacti_encrypt_secret_with_key(). openssl_decrypt() itself returns false
 * whenever the GCM tag fails to verify, so a tampered/corrupted database
 * value is rejected rather than being silently accepted as valid plaintext.
 *
 * @param string $ciphertext The base64-encoded IV + tag + ciphertext.
 * @param string $key        The raw (binary) 256-bit AES key.
 *
 * @return string|false The decrypted secret, '' for an empty input, or false
 *                      if the stored data is malformed, tampered, or cannot be decrypted.
 */
function cacti_decrypt_secret_with_key(string $ciphertext, string $key) : string|false {
	if ($ciphertext === '') {
		return '';
	}

	$raw = base64_decode($ciphertext, true);

	$iv_length  = openssl_cipher_iv_length(CACTI_SECRET_CIPHER);
	$tag_length = CACTI_SECRET_TAG_LENGTH;

	if ($raw === false || strlen($raw) <= $iv_length + $tag_length) {
		return false;
	}

	$iv         = substr($raw, 0, $iv_length);
	$tag        = substr($raw, $iv_length, $tag_length);
	$ciphertext = substr($raw, $iv_length + $tag_length);

	return openssl_decrypt($ciphertext, CACTI_SECRET_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '');
}

/** @return array{0: string, 1: string} Grant and removal statements for a fixed association kind. */
function auth_permission_association_queries(int $permission_type, bool $group) : array {
	if ($permission_type === 0) {
		if ($group) {
			return ['REPLACE INTO user_auth_group_members (group_id, user_id) VALUES (?, ?)', 'DELETE FROM user_auth_group_members WHERE group_id = ? AND user_id = ?'];
		}

		return ['REPLACE INTO user_auth_group_members (user_id, group_id) VALUES (?, ?)', 'DELETE FROM user_auth_group_members WHERE user_id = ? AND group_id = ?'];
	}

	if ($group) {
		return ['REPLACE INTO user_auth_group_perms (group_id, item_id, type) VALUES (?, ?, ?)', 'DELETE FROM user_auth_group_perms WHERE group_id = ? AND item_id = ? AND type = ?'];
	}

	return ['REPLACE INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, ?)', 'DELETE FROM user_auth_perms WHERE user_id = ? AND item_id = ? AND type = ?'];
}

/**
 * Apply checked permission or membership associations, then expire affected caches.
 * A zero permission type selects membership rows; the page supplies all types.
 */
function auth_update_permission_associations(int $permission_type, bool $group = false) : void {
	$queries = auth_permission_association_queries($permission_type, $group);
	$query   = $queries[gnrv('drp_action') == '1' ? 0 : 1];

	foreach ($_POST as $var => $val) {
		if (!preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			continue;
		}
		input_validate_input_number($matches[1], 'chk[1]');
		$params = [gnrv('id'), $matches[1]];

		if ($permission_type !== 0) {
			$params[] = $permission_type;
		}
		db_execute_prepared($query, $params);

		if ($group && $permission_type === 0) {
			// Removed members are no longer found by reset_group_perms().
			reset_user_perms((int) $matches[1]);
		}
	}

	if (!$group) {
		reset_user_perms(gfrv('id'));
	} else {
		reset_group_perms(gfrv('id'));
	}
}

/**
 * Expires persistent authentication tokens and cached permission rows for all
 * group members and sets a flag so logged-in members reload their permissions
 * from the database.
 *
 * @param int $group_id The ID of the group whose users' permissions need to be reset.
 */
function reset_group_perms(int $group_id) : void {
	reset_tree_visible_branches();

	$users = array_rekey(db_fetch_assoc_prepared('SELECT user_id
		FROM user_auth_group_members
		WHERE group_id = ?',
		[$group_id]), 'user_id', 'user_id');

	if (cacti_sizeof($users)) {
		$user_ids     = array_values($users);
		$placeholders = implode(',', array_fill(0, count($user_ids), '?'));

		db_execute_prepared("DELETE FROM user_auth_cache
			WHERE user_id IN ($placeholders)",
			$user_ids);

		db_execute_prepared("DELETE FROM user_auth_row_cache
			WHERE user_id IN ($placeholders)", $user_ids);

		db_execute_prepared("UPDATE user_auth
			SET reset_perms=FLOOR(RAND() * 4294967295) + 1
			WHERE id IN ($placeholders)",
			$user_ids);
	}
}

/**
 * Expires persistent authentication tokens and cached permission rows and sets
 * a flag for all users logged in as this user that their permissions need to
 * be reloaded from the database.
 *
 * @param int $user_id The ID of the user whose permissions are to be reset.
 */
function reset_user_perms(int $user_id) : void {
	reset_tree_visible_branches();

	db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', [$user_id]);

	db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ?', [$user_id]);

	db_execute_prepared('UPDATE user_auth
		SET reset_perms=FLOOR(RAND() * 4294967295) + 1
		WHERE id = ?',
		[$user_id]);

	// the command line has no session to refresh
	if (isset($_SESSION[SESS_USER_ID]) && $user_id == $_SESSION[SESS_USER_ID]) {
		kill_session_var(SESS_USER_REALMS);
		kill_session_var(OPTIONS_USER);
		kill_session_var(OPTIONS_WEB);
		kill_session_var(SESS_AUTH_NAMES);
	}
}

/**
 * Checks to see if the admin has changed users permissions
 *
 * @param int $user_id The ID of the user whose permissions are being checked.
 *
 * @return bool Returns true if the user's permissions are valid, false otherwise.
 */
function is_user_perms_valid(int $user_id) : bool {
	global $config;

	static $valid = null;
	static $key   = null;

	if ($valid === null && cacti_version_compare($config['cacti_db_version'], '1.0.0', '>=')) {
		$key = db_fetch_cell_prepared('SELECT reset_perms
			FROM user_auth
			WHERE id = ?',
			[$user_id]);
	}

	if (isset($_SESSION[SESS_USER_PERMS_KEY])) {
		if ($key != $_SESSION[SESS_USER_PERMS_KEY]) {
			$valid = false;
		} else {
			$valid = true;
		}
	} else {
		$valid = true;
	}

	$_SESSION[SESS_USER_PERMS_KEY] = $key;

	return $valid;
}

/**
 * cacti_password_algorithm - the algorithm and options for new local passwords
 *
 * Always bcrypt at cost 12, so every PHP build can verify a stored hash, which
 * matters when a remote data collector verifies against the same user_auth
 * rows.  The cost is pinned rather than inherited from PHP's default so that a
 * PHP upgrade does not silently change it, and so the login decoy can match
 * the cost a real verification pays.
 *
 * @return array{0: string|int, 1: array<string, int>} The password_hash()
 *                                                     algorithm and options
 */
function cacti_password_algorithm() : array {
	return [PASSWORD_BCRYPT, ['cost' => 12]];
}

/**
 * cacti_password_decoy_for - builds a hash that no password matches
 *
 * The hash carries the given bcrypt cost with a random salt and digest, so
 * verifying against it costs the same as verifying a real hash written with
 * that cost.  It is assembled rather than produced by password_hash(), which
 * costs as much as a verification and would make the decoy path slower than
 * the real one.
 *
 * @param string|int         $algo    The algorithm from cacti_password_algorithm()
 * @param array<string, int> $options The options from cacti_password_algorithm()
 *
 * @return string The decoy hash
 */
function cacti_password_decoy_for(string|int $algo, array $options) : string {
	$alphabet = './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
	$body     = '';

	// 22 salt characters followed by 31 digest characters
	for ($i = 0; $i < 53; $i++) {
		$body .= $alphabet[random_int(0, 63)];
	}

	return sprintf('$2y$%02d$%s', $options['cost'], $body);
}

/**
 * cacti_password_decoy_hash - the decoy for login paths with no stored hash
 *
 * An unknown username is verified against this so its response time matches
 * a known one.  It tracks cacti_password_algorithm(), so it never drifts from
 * the cost of freshly written hashes.
 *
 * @return string The decoy hash, constant for the life of the process
 */
function cacti_password_decoy_hash() : string {
	static $decoy = null;

	if ($decoy === null) {
		[$algo, $options] = cacti_password_algorithm();

		$decoy = cacti_password_decoy_for($algo, $options);
	}

	return $decoy;
}

/**
 * compat_password_verify - verifies a password against a stored hash
 *
 * Accepts any password_hash() format (bcrypt, or Argon2 hashes written elsewhere) and the unsalted
 * md5 and sha256 hex digests that very old releases stored.  The legacy
 * digests are compared with hash_equals() so the comparison does not leak
 * how much of the digest matched.  compat_password_needs_rehash() reports
 * every legacy digest, so a successful login replaces it.
 *
 * @param string $password The password to verify.
 * @param string $hash     The hash to verify against.
 *
 * @return bool Returns true if the password matches the hash, false otherwise.
 */
function compat_password_verify(string $password, string $hash) : bool {
	if ($hash === '') {
		return false;
	}

	if (password_verify($password, $hash)) {
		return true;
	}

	if (strlen($hash) === 32 && ctype_xdigit($hash) && function_exists('md5')) {
		return hash_equals($hash, md5($password));
	}

	if (strlen($hash) === 64 && ctype_xdigit($hash)) {
		return hash_equals($hash, hash('sha256', $password));
	}

	return false;
}

/**
 * Verify a local login, doing at least the current bcrypt work on failure.
 *
 * Existing bcrypt hashes can have a lower cost until their next successful
 * login. Fill the missing work with decoys at each intervening cost:
 * 2^stored + 2^stored + ... + 2^(current-1) equals 2^current.
 * This bounds the number of extra verifications by the cost difference.
 * Other hash formats retain their verifier and receive the current decoy
 * work on failure. Hashes costlier than the current policy are not reduced.
 *
 * @param string $password The submitted password.
 * @param string $hash     The stored hash or the unknown-user decoy.
 *
 * @return bool Whether the stored hash matches.
 */
function cacti_password_verify_login(string $password, string $hash) : bool {
	return cacti_password_matching_form($password, $hash) !== null;
}

/**
 * The form of a typed password that a stored hash covers. A hash that is
 * replaced at sign-in must be made from this form: whatever else was typed
 * has not been checked against anything.
 *
 * @param string $password The submitted password.
 * @param string $hash     The stored hash or the unknown-user decoy.
 *
 * @return string|null The matching form, or null when the password is wrong.
 */
function cacti_password_matching_form(string $password, string $hash) : ?string {
	foreach (cacti_password_login_forms($password) as $form) {
		if (compat_password_verify($form, $hash)) {
			return $form;
		}

		cacti_password_fill_login_work($form, $hash);
	}

	return null;
}

/**
 * The forms in which a typed password may have been stored.
 *
 * The password forms of 1.3 development versions let the browser drop every
 * character after the 25th without a message, so the stored hash of a longer
 * password can cover only its start. Such a user still types the whole
 * password, and may go on doing so until the next password change.
 *
 * The number of forms depends on the typed password alone, so the work of a
 * failed sign-in does not tell whether the account exists.
 *
 * @param string $password The submitted password.
 *
 * @return string[] The password as typed and, when it is longer, its first 25 characters.
 */
function cacti_password_login_forms(string $password) : array {
	// a browser counts maxlength in UTF-16 code units, which are two bytes each
	$units = mb_convert_encoding($password, 'UTF-16LE', 'UTF-8');

	if (strlen($units) <= 50) {
		return [$password];
	}

	return [$password, mb_convert_encoding(mb_strcut($units, 0, 50, 'UTF-16LE'), 'UTF-8', 'UTF-16LE')];
}

/**
 * Do the bcrypt work that verifying against $hash leaves short of the
 * current cost, as described at cacti_password_verify_login().
 *
 * A caller that discards the verification result calls this whether or not
 * the password matched, so that the work does not depend on the match.
 *
 * @param string $password The submitted password.
 * @param string $hash     The stored hash or the unknown-user decoy.
 *
 * @return void
 */
function cacti_password_fill_login_work(string $password, string $hash) : void {
	[$algo, $options] = cacti_password_algorithm();
	$info             = password_get_info($hash);

	if ($info['algo'] === PASSWORD_BCRYPT) {
		for ($cost = $info['options']['cost']; $cost < $options['cost']; $cost++) {
			password_verify($password, cacti_password_decoy_for($algo, ['cost' => $cost]));
		}
	} else {
		password_verify($password, cacti_password_decoy_hash());
	}
}

/**
 * compat_password_hash - hashes a new or changed password
 *
 * The default algorithm, which every Cacti caller requests, uses
 * cacti_password_algorithm(): bcrypt at cost 12.
 * PASSWORD_BCRYPT has the same value as PASSWORD_DEFAULT, so it is treated
 * the same.  Passing options selects exactly the requested algorithm.
 *
 * @param string     $password The password to be hashed.
 * @param string|int $algo     The algorithm to use for hashing. Refer to the `password_hash` documentation for supported algorithms.
 * @param array      $options  Optional. An associative array of options. Refer to the `password_hash` documentation for supported options.
 *
 * @return string The hashed password.
 */
function compat_password_hash(string $password, string|int $algo, array $options = []) : string {
	if ($algo === PASSWORD_DEFAULT && cacti_sizeof($options) == 0) {
		[$algo, $options] = cacti_password_algorithm();
	}

	// Check if options array has anything, only pass when required
	return (cacti_sizeof($options) > 0) ?
		password_hash($password, $algo, $options) :
		password_hash($password, $algo);
}

/**
 * compat_password_needs_rehash - whether a stored hash should be replaced
 *
 * For the default algorithm the stored hash is compared with
 * cacti_password_algorithm(), so a legacy md5 or sha256 digest, a bcrypt hash
 * below cost 12, or a hash of another algorithm is reported and
 * replaced on the next successful login.
 *
 * @param string     $password The hashed password to check.
 * @param string|int $algo     algorithm to use (PASSWORD_DEFAULT)
 * @param array      $options  (optional) An associative array of options.
 *
 * @return bool Returns true if the password needs to be rehashed, false otherwise.
 */
function compat_password_needs_rehash(string $password, string|int $algo, array $options = []) : bool {
	if ($algo === PASSWORD_DEFAULT && cacti_sizeof($options) == 0) {
		[$algo, $options] = cacti_password_algorithm();
	}

	// Check if options array has anything, only pass when required
	return (cacti_sizeof($options) > 0) ?
		password_needs_rehash($password, $algo, $options) :
		password_needs_rehash($password, $algo);
}

/**
 * Verify that the user account has some access to cacti
 *
 * @param array $user The user data array containing user information.
 *
 * @return bool True if the user has access, false otherwise.
 */
function auth_user_has_access(array $user) : bool {
	// See if they have access to any realms
	$has_access = db_fetch_cell_prepared('SELECT EXISTS(
		SELECT 1
		FROM user_auth_realm
		WHERE user_id = ?)',
		[$user['id']]);

	if ($has_access) {
		return true;
	}

	// See if an enabled group grants any realm; a disabled group grants nothing
	$has_access = db_fetch_cell_prepared("SELECT EXISTS(
		SELECT 1
		FROM user_auth_group_members AS uagm
		INNER JOIN user_auth_group AS uag
		ON uag.id = uagm.group_id
		INNER JOIN user_auth_group_realm AS uagr
		ON uagr.group_id = uagm.group_id
		WHERE uagm.user_id = ?
		AND uag.enabled = 'on')",
		[$user['id']]);

	if ($has_access) {
		return true;
	}

	// See if they have general graph access as a guest account
	if (read_config_option('guest_user') <= 0) {
		return false;
	}

	$groups = db_fetch_assoc_prepared("SELECT uag.show_tree, uag.show_list, uag.show_preview
		FROM user_auth_group_members AS uagm
		INNER JOIN user_auth_group AS uag
		ON uag.id = uagm.group_id
		WHERE uagm.user_id = ?
		AND uag.enabled = 'on'",
		[$user['id']]);

	if (!is_array($groups)) {
		$groups = [];
	}

	// Decide each view the way is_view_allowed() does. Group rights are stored
	// as 1 (defer), 2 (grant) and 3 (restrict), plus the legacy 'on'. A group
	// restriction wins, then a group grant, then the account's own checkbox.
	foreach (['show_tree', 'show_list', 'show_preview'] as $view) {
		$values = array_map('strval', array_column($groups, $view));

		if (in_array('3', $values, true)) {
			continue;
		}

		if (in_array('on', $values, true) || in_array('2', $values, true) || $user[$view] == 'on') {
			return true;
		}
	}

	return false;
}

/**
 * Displays a custom error message to the browser that looks like the pre-defined error messages
 *
 * @param string $message The error message to be displayed.
 */
function auth_display_custom_error_message(string $message) : void {
	$auth_method = read_config_option('auth_method');

	if ($auth_method == AUTH_METHOD_BASIC) {
		// Documented as text or HTML: keep its formatting, never active content.
		$custom_message = \Cacti\HtmlSanitizer\FragmentPolicy::LoginFailureMessage->render((string) read_config_option('basic_auth_fail_message'));
	} else {
		$custom_message = '';
	}

	// kill the session
	cacti_cookie_logout();

	// print error
	print '<!DOCTYPE html>';
	print '<html' . get_html_document_attributes() . '>';
	print '<head>';

	html_common_header(__('Cacti Login Failure'));

	print '</head>';
	print '<body><center>';
	// basic_auth_fail_message is set by an administrator and documented as text or HTML, so it is not escaped.
	print '<div class="ui-state-error ui-corner-all" style="width:50%;margin-left:auto;margin-right:auto;margin-top:200px;padding:20px"><p>' . htmle($message) . '</p><p>' . $custom_message . '</p></div>';

	if ($auth_method != AUTH_METHOD_BASIC) {
		print '<div class="ui-corner-all" style="width:50%;margin:auto;padding:20px"><a href="index.php">' . __('Login Again') . '</a></div><script type="text/javascript" ' . CactiSecureHeaders::getNonceAttribute() . '>$(function() { $("a").button(); });</script>';
	}

	print '</center></body></html>';
}

/**
 * Overrides a freshly authenticated user's login_opts with the highest
 * (MAX) login_opts configured across their enabled groups, when any group sets
 * one. A disabled group grants nothing, so its login option is ignored too.
 * Shared by every login path (password and SSO) so a group-derived landing
 * page preference applies consistently regardless of how the user signed in.
 *
 * @param array $user The user_auth row (must include 'id' and 'login_opts').
 *
 * @return array The same row, with 'login_opts' overridden if applicable.
 */
function auth_apply_group_login_opts(array $user) : array {
	if (db_table_exists('user_auth_group')) {
		$group_options = db_fetch_cell_prepared("SELECT MAX(uag.login_opts)
			FROM user_auth_group AS uag
			INNER JOIN user_auth_group_members AS uagm
			ON uag.id = uagm.group_id
			WHERE uagm.user_id = ?
			AND uag.enabled = 'on'
			AND uag.login_opts != 4",
			[$user['id']]
		);

		if (!empty($group_options)) {
			$user['login_opts'] = $group_options;
		}
	}

	return $user;
}

/**
 * Provide default page re-direction when a user first logs in.
 *
 * @param string $login_opts The login options for the user. If not provided, it will be fetched from the database.
 */
function auth_login_redirect(string $login_opts = '') : void {
	if ($login_opts == '') {
		$login_opts = db_fetch_cell_prepared('SELECT login_opts
			FROM user_auth
			WHERE id = ?',
			[$_SESSION[SESS_USER_ID]]);
	}

	$newtheme = false;

	if (user_setting_exists('selected_theme', $_SESSION[SESS_USER_ID]) && read_config_option('selected_theme') != read_user_setting('selected_theme')) {
		unset($_SESSION['selected_theme']);
		$newtheme = true;
	}

	// Decide what to do with an authenticated user
	switch ($login_opts) {
		case '1': // referer
			/**
			 * because we use plugins, we can't redirect back to graph_view.php if they don't
			 * have console access
			 */
			if (isset($_SERVER['REDIRECT_URL'])) {
				$referer = sanitize_uri($_SERVER['REDIRECT_URL']);

				if (isset($_SERVER['REDIRECT_QUERY_STRING'])) {
					$referer .= '?' . $_SERVER['REDIRECT_QUERY_STRING'];
				}

				cacti_log(sprintf("DEBUG: Referer from REDIRECT_URL with Value: '%s', Effective: '%s'", $_SERVER['REDIRECT_URL'], $referer), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
			} elseif (isset($_SERVER['HTTP_REFERER'])) {
				$referer = $_SERVER['HTTP_REFERER'];

				if (auth_basename($referer) == 'logout.php') {
					$referer = CACTI_PATH_URL . 'index.php';
				} elseif (!str_contains($referer, CACTI_PATH_URL)) {
					if (!is_realm_allowed(8)) {
						$referer = CACTI_PATH_URL . 'graph_view.php' . ($newtheme ? '?newtheme=1' : '');
					} else {
						$referer = CACTI_PATH_URL . 'index.php' . ($newtheme ? '?newtheme=1' : '');
					}
				}

				cacti_log(sprintf("DEBUG: Referer from HTTP_REFERER with Value: '%s', Effective: '%s'", $_SERVER['HTTP_REFERER'], $referer), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
			} elseif (isset($_SERVER['REQUEST_URI'])) {
				$referer = sanitize_uri($_SERVER['REQUEST_URI']);

				if (auth_basename($referer) == 'logout.php') {
					$referer = CACTI_PATH_URL . 'index.php';
				}

				cacti_log(sprintf("DEBUG: Referer from REQUEST_URI with Value: '%s', Effective: '%s'", $_SERVER['REQUEST_URI'], $referer), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
			} else {
				$referer = CACTI_PATH_URL . 'index.php';

				cacti_log(sprintf("DEBUG: Referer Short Circuit to '%s'", 'index.php'), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
			}

			$referer .= ($newtheme ? (!str_contains($referer, '?') ? '?' : '&') . 'newtheme=1' : '');

			// Strip out the login from the referer if present
			$referer  = str_replace('?action=login', '', $referer);

			// Never emit an attacker-controlled Location. The HTTP_REFERER branch
			// only checked str_contains(CACTI_PATH_URL), which an absolute URL such
			// as https://evil.example/cacti/index.php satisfies. validate_redirect_url()
			// rejects an off-host target and returns a safe local path instead.
			$referer  = validate_redirect_url($referer);

			if (api_user_realm_auth(auth_basename($referer))) {
				header('Location: ' . $referer);
			} elseif (!is_realm_allowed(8)) {
				cacti_log(sprintf("DEBUG: Referer Overridden Due to Permissions to '%s'", 'graph_view.php'), false, 'AUTH', POLLER_VERBOSITY_DEBUG);

				header('Location: graph_view.php');
			} else {
				cacti_log(sprintf("DEBUG: Referer Overridden Due to Permissions to '%s'", 'index.php'), false, 'AUTH', POLLER_VERBOSITY_DEBUG);

				header('Location: index.php');
			}

			break;
		case '2': // default console page
			if (!is_realm_allowed(8)) {
				header('Location: ' . CACTI_PATH_URL . 'graph_view.php' . ($newtheme ? '?newtheme=1' : ''));
			} else {
				header('Location: ' . CACTI_PATH_URL . 'index.php' . ($newtheme ? '?newtheme=1' : ''));
			}

			break;
		case '3': // default graph page
			header('Location: ' . CACTI_PATH_URL . 'graph_view.php' . ($newtheme ? '?newtheme=1' : ''));

			break;
		default:
			api_plugin_hook_function('login_options_navigate', $login_opts);
	}

	exit;
}

/**
 * Provides a URL-knowledgeable basename function
 *
 * @param string $referer The referer URL or file path to extract the base name from.
 *
 * @return string The base name of the referer URL or file path.
 */
function auth_basename(string $referer) : string {
	$parts = explode('?', $referer);

	return basename($parts[0]);
}

/**
 * Creates a new user account from a template account
 * if there is an error that would block login, the function set's the globals
 * error and error_msg to inform the caller not to proceed with the login.
 * in special cases, such as basic auth, the function will print out a custom
 * error message and exit.
 *
 * @param string $username The username to use for the copy
 * @param int    $realm    The login realm to use for the copy
 *
 * @return array The copied new user account details
 */
function auth_login_create_user_from_template(string $username, int $realm) : array {
	global $error, $error_msg;

	cacti_log("NOTE: User '" . $username . "' does not exist, copying template user", false, 'AUTH');

	$user = [];

	$user_template = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE id = ?',
		[get_template_account($username)]);

	// check that template user exists
	if (is_array($user_template) && !empty($user_template)) {
		if ($realm == 3) { // This is an ldap login
			// get user CN
			$cn_full_name = read_config_option('cn_full_name');
			$cn_email     = read_config_option('cn_email');

			if ($cn_full_name != '' || $cn_email != '') {
				$ldap_cn_search_response = cacti_ldap_search_cn($username, [$cn_full_name, $cn_email]);

				if (isset($ldap_cn_search_response['cn'])) {
					$data_override = [];

					if (array_key_exists($cn_full_name, $ldap_cn_search_response['cn'])) {
						$data_override['full_name'] = $ldap_cn_search_response['cn'][$cn_full_name];
					} else {
						$data_override['full_name'] = '';
					}

					if (array_key_exists($cn_email, $ldap_cn_search_response['cn'])) {
						$data_override['email_address'] = $ldap_cn_search_response['cn'][$cn_email];
					} else {
						$data_override['email_address'] = '';
					}

					user_copy($user_template['username'], $username, $user_template['realm'], $realm, false, $data_override);
				} else {
					$ldap_response = ($ldap_cn_search_response[0] ?? '(no response given)');
					$ldap_code     = ($ldap_cn_search_response['error_num'] ?? '(no code given)');
					cacti_log('LOGIN: Email Address and Full Name fields not found, reason: ' . $ldap_response . 'code: ' . $ldap_code, false, 'AUTH');
					user_copy($user_template['username'], $username, $user_template['realm'], $realm);
				}
			} else {
				user_copy($user_template['username'], $username, $user_template['realm'], $realm);
			}
		} else {
			user_copy($user_template['username'], $username, $user_template['realm'], $realm);
		}

		// requery newly created user
		$user = db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE username = ?
			AND realm = ?',
			[$username, $realm]);
	} else {
		// error
		$error     = true;
		$error_msg = __('Access Denied!  Template user id %s does not exist.  Please contact your Administrator.', read_config_option('user_template'));

		cacti_log("LOGIN FAILED: Template user id '" . read_config_option('user_template') . "' does not exist.", false, 'AUTH');

		if (read_config_option('auth_method') == AUTH_METHOD_BASIC) {
			auth_display_custom_error_message($error_msg);

			exit;
		}
	}

	return is_array($user) ? $user : [];
}

/**
 * Refuses the deprecated No Authentication mode instead of recovering from it
 * automatically. When auth_method is None this fails closed with an error, so an
 * unauthenticated request can no longer be auto-granted a session (GHSA-69vw).
 *
 * @param int $auth_method The current authentication method.
 *
 * @return bool Always returns false when authentication is configured; does not return when auth_method is None.
 */
function check_reset_no_authentication(int $auth_method) : bool {
	global $error, $error_msg;

	if ($auth_method == AUTH_METHOD_NONE) {
		// GHSA-69vw-qxxv-p8w2: this recovery path formerly auto-migrated the
		// deprecated No Authentication mode to Local auth - wiping the admin
		// password, flipping auth_method, and handing the triggering, still
		// unauthenticated, request a full admin session. On a legacy
		// auth_method=0 instance (written by upgrades from <= 0.8.7) the first
		// visitor therefore became admin and locked the real admin out. Fail
		// closed: never mutate credentials or establish a session from an
		// unauthenticated request; an administrator must set a supported
		// auth_method value in the settings table before login can proceed.
		$error     = true;
		$error_msg = __('Authentication is set to None, which is no longer supported. A system administrator must set a supported \'auth_method\' value in the Cacti settings table before login can proceed.');

		cacti_log('LOGIN FAILED: auth_method is set to None (0); refusing to auto-provision an administrative session from IP address ' . get_client_addr(), false, 'AUTH');

		auth_display_custom_error_message($error_msg);

		exit;
	}

	return false;
}

/**
 * Disables two-factor authentication (2FA) for a specified user.
 *
 * @param int $user_id The ID of the user for whom 2FA should be disabled.
 *
 * @return string JSON-encoded result with status and text message.
 */
function disable_2fa(int $user_id) : string {
	$current_user = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE id = ?',
		[$user_id]
	);

	$result = ['status' => 500, 'text' => __('Unknown error')];

	if (!cacti_sizeof($current_user)) {
		$result['status'] = 404;
		$result['text']   = __('ERROR: Unable to find user');
	} else {
		db_execute_prepared('UPDATE user_auth SET tfa_enabled = \'\', tfa_secret = \'\' WHERE id = ?', [$user_id]);

		$current_user = db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE id = ?',
			[$user_id]
		);

		if (cacti_sizeof($current_user) && $current_user['tfa_enabled'] != '') {
			$result['status'] = '501';
			$result['text']   = __('2FA failed to be disabled');
		} else {
			$result['status'] = 200;
			$result['text']   = __('2FA is now disabled');
		}
	}

	return json_encode($result) ?: '';
}

/**
 * Enables 2FA (Two-Factor Authentication) for a user.
 *
 * @param int $user_id The ID of the user for whom 2FA is being enabled.
 *
 * @return string JSON-encoded result containing the status and message of the operation.
 */
function enable_2fa(int $user_id) : string {
	$current_user = db_fetch_row_prepared(
		'SELECT *
		FROM user_auth
		WHERE id = ?',
		[$user_id]
	);

	$result = ['status' => 500, 'text' => __('Unknown error')];

	if (!cacti_sizeof($current_user)) {
		$result['status'] = 404;
		$result['text']   = __('ERROR: Unable to find user');
	} else {
		$g      = new \Sonata\GoogleAuthenticator\GoogleAuthenticator();
		$secret = $g->generateSecret();
		db_execute_prepared('UPDATE user_auth SET tfa_secret = ? WHERE id = ?', [$secret, $user_id]);

		$current_user = db_fetch_row_prepared(
			'SELECT *
			FROM user_auth
			WHERE id = ?',
			[$user_id]
		);

		if (!cacti_sizeof($current_user)
			|| !isset($current_user['tfa_secret'])
			|| !isset($current_user['username'])
			|| $current_user['tfa_secret'] != $secret) {
			$result['status'] = '501';
			$result['text']   = __('2FA secret failed to be generated/updated');
		} else {
			$result['status'] = 200;
			$result['text']   = __('2FA secret has needs verification');
			// Colons separate the issuer in an OTP label, including those in ports and IPv6 hosts.
			$result['link']   = \Sonata\GoogleAuthenticator\GoogleQrUrl::generate(str_replace(':', '_', $current_user['username'] . '@' . $_SERVER['HTTP_HOST']), $current_user['tfa_secret'], 'Cacti');
		}
	}

	return json_encode($result) ?: '';
}

/**
 * Verifies the 2FA code for a given user and updates the user's 2FA status if the code is valid.
 *
 * @param int    $user_id The ID of the user to verify.
 * @param string $code    The 2FA code to verify.
 *
 * @return string JSON encoded array containing the status and message of the verification process.
 */
function verify_2fa(int $user_id, string $code) : string {
	$current_user = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE id = ?',
		[$user_id]
	);

	$result = ['status' => 500, 'text' => __('Unknown error')];

	if (!is_array($current_user) || $current_user === []) {
		$result['status'] = 404;
		$result['text']   = __('ERROR: Unable to find user');
	} else {
		$username = $current_user['username'];
		$realm    = (int) $current_user['realm'];

		auth_checkclear_lockout($username, $realm);

		if (auth_process_lockout_check($username, $realm)) {
			return json_encode(['status' => 429, 'text' => __('Your account has been locked.  Please contact your Administrator.')]) ?: '';
		}

		// Enrolment codes share the second factor's Sign-in Throttling counts.
		$throttle = auth_throttle_attempt('2fa', $username, auth_realm_token($realm), userId: $user_id);

		if ($throttle !== null) {
			if (!headers_sent()) {
				header('Retry-After: ' . $throttle->retryAfterSeconds());
			}

			return json_encode(['status' => 429, 'text' => __('ERROR: Code was not verified, please try again')]) ?: '';
		}

		$g       = new \Sonata\GoogleAuthenticator\GoogleAuthenticator();
		// a code counts only for an account with an enrolled secret
		$isValid = $current_user['tfa_secret'] != '' && $g->checkCode($current_user['tfa_secret'], $code);

		if (!$isValid) {
			auth_process_lockout($username, $realm);

			$result['status'] = 301;
			$result['text']   = __('ERROR: Code was not verified, please try again');
		} else {
			auth_throttle_clear('2fa', $username, auth_realm_token($realm), userId: $user_id);

			db_execute_prepared('UPDATE user_auth SET tfa_enabled = ? WHERE id = ?', ['on', $user_id]);

			$result['status'] = 200;
			$result['text']   = __('2FA has been enabled and verified');
		}
	}

	return json_encode($result) ?: '';
}

/**
 * Checks if two-factor authentication (2FA) is enabled for a given user.
 *
 * @param int $user_id The ID of the user to check for 2FA status.
 *
 * @return bool Returns true if 2FA is enabled for the user, false otherwise.
 */
function is_2fa_enabled(int $user_id) : bool {
	if (read_config_option('secpass_2fa_enabled') == 'on') {
		$current_user = db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE id = ?',
			[$user_id]
		);

		// the same test as auth_2fa.php, or the two would redirect to each other
		return !empty($current_user['tfa_enabled']);
	} else {
		return false;
	}
}

/** remote_agent_fcrdns_confirmed - forward-confirm a reverse DNS (PTR) result.
 *
 * Given the PTR-resolved name for a client address and the address' forward
 * (A/AAAA) records, return true only when one forward record resolves back to
 * the same address. This wraps the forward-confirmation loop that previously
 * lived inline in remote_agent.php so the matching logic has a single home.
 *
 * @param string $client_addr     the source address being authorized
 * @param array  $forward_records dns_get_record() output for the PTR name
 *
 * @return bool true when forward confirmation matches the source address */
function remote_agent_fcrdns_confirmed(string $client_addr, array $forward_records) : bool {
	$client_binary = filter_var($client_addr, FILTER_VALIDATE_IP) !== false ? inet_pton($client_addr) : false;

	if ($client_binary === false) {
		return false;
	}

	foreach ($forward_records as $record) {
		$ip = $record['ip'] ?? $record['ipv6'] ?? '';

		if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false && inet_pton($ip) === $client_binary) {
			return true;
		}
	}

	return false;
}

/**
 * Validate an effective user delegated by a trusted Remote Agent peer.
 *
 * @param mixed         $value  Candidate user identifier from the request
 * @param callable|null $lookup Optional lookup seam returning a user row
 *
 * @return int|false Enabled user identifier, or false when delegation is invalid
 */
function remote_agent_validate_effective_user(mixed $value, ?callable $lookup = null) : int|false {
	if (is_int($value)) {
		$user_id = $value;
	} elseif (is_string($value) && ctype_digit($value)) {
		$user_id = (int) $value;
	} else {
		return false;
	}

	if ($user_id < 1) {
		return false;
	}

	$lookup ??= static fn (int $id) : array => db_fetch_row_prepared(
		'SELECT id, enabled
		FROM user_auth
		WHERE id = ?',
		[$id]
	);
	$user = $lookup($user_id);

	if (!is_array($user) || (int) ($user['id'] ?? 0) !== $user_id || ($user['enabled'] ?? '') !== 'on') {
		return false;
	}

	return $user_id;
}

/**
 * Checks whether a user may modify a specific resource row.
 *
 * Endpoints that accept a resource id from the request must confirm that the
 * acting user owns the row, or holds the Users/Groups administration realm
 * (1), before changing it. The check is deliberately strict: an unknown
 * resource type, a missing row or a user that is neither the owner nor an
 * administrator all return false.
 *
 * @param int    $user_id       The acting user, normally $_SESSION[SESS_USER_ID]
 * @param int    $resource_id   The id of the row being acted on
 * @param string $resource_type The kind of resource, currently only 'graph_tree'
 *
 * @return bool True when the user may modify the resource
 */
function cacti_authorize_resource(int $user_id, int $resource_id, string $resource_type) : bool {
	if ($user_id <= 0 || $resource_id <= 0 || $resource_type !== 'graph_tree') {
		return false;
	}

	$owner = db_fetch_cell_prepared('SELECT user_id
		FROM graph_tree
		WHERE id = ?',
		[$resource_id]);

	return $owner !== false && $owner !== null && ((int) $owner === $user_id || is_realm_allowed(1, $user_id));
}
