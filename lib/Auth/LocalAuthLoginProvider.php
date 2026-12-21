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

declare(strict_types = 1);

namespace Cacti\Auth;

/**
 * Local (Cacti built-in) Login Provider.
 *
 * Unlike the login_providers-table providers, Local auth is not a row an
 * admin can add, disable, or delete - it is always available as the
 * fallback realm, so isEnabled() is always true and getId()/getType() are
 * fixed constants rather than coming from a database row.
 *
 * Carries the full local password verification and enforcement previously
 * split across secpass_login_process()/local_auth_login_process() in
 * lib/auth.php: constant-time verification against username enumeration,
 * atomic lockout counting (via auth_process_lockout()), forced-password-change
 * enforcement, and rehash-on-login. secpass_check_pass() (the password
 * complexity ruleset) stays a shared lib/auth.php function since
 * auth_changepassword.php, auth_resetpassword.php, and user_admin.php all
 * call it outside of any login flow.
 */
final class LocalAuthLoginProvider implements CredentialLoginProviderInterface {
	public function getType() : int {
		return AUTH_METHOD_CACTI;
	}

	public function getId() : int {
		return 0;
	}

	public function getName() : string {
		return __('Local');
	}

	public function isEnabled() : bool {
		return true;
	}

	public function allowsAuthCookies() : bool {
		return true;
	}

	public function getTemplateUserId() : int {
		// Local accounts are never auto-provisioned from a template; the
		// user_auth row must already exist under AUTH_METHOD_CACTI.
		return 0;
	}

	public function authenticate(string $username, string $password) : LoginResult {
		global $error, $error_msg;

		// Lets a plugin fully take over local login (e.g. an external MFA
		// step); when it does, Cacti falls through to template provisioning
		// exactly as if no local account had been found.
		if (api_plugin_hook_function('login_process', false)) {
			return LoginResult::failure('');
		}

		$user = $this->verifyCredential($username, $password);

		if (!cacti_sizeof($user)) {
			return LoginResult::failure($error_msg);
		}

		$this->rehashIfNeeded($username, $password, (string) ($user['password'] ?? ''));

		// Re-fetch the full row: verifyCredential() only selects the columns
		// its own checks need.
		$user = db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE username = ?
			AND realm = 0',
			[$username]);

		$user = is_array($user) ? $user : [];

		return cacti_sizeof($user) ? LoginResult::authenticated($username, [], $user) : LoginResult::failure('');
	}

	/**
	 * Verifies the credential and enforces the account-disabled, lockout, and
	 * forced-password-change rules. Ported from the retired
	 * secpass_login_process().
	 *
	 * @param string $username The submitted account name.
	 * @param string $password The submitted password. On success it is reduced
	 *                         to the form that the stored hash covers, so that
	 *                         nothing later uses text that was not checked.
	 *
	 * @return array The partial user_auth row on success, or [] on any failure.
	 */
	private function verifyCredential(string $username, string &$password) : array {
		global $error, $error_msg;

		if ($username == '') {
			$error     = true;
			$error_msg = __('Access Denied!  Login Failed.');

			cacti_log(sprintf('LOGIN FAILED: Empty Local Username provided, from IP Address %s', get_client_addr()), false, 'AUTH');

			return [];
		}

		auth_checkclear_lockout($username, 0);

		if (auth_process_lockout_check($username, 0)) {
			return [];
		}

		if (db_column_exists('user_auth', 'lastfail')) {
			$user = db_fetch_row_prepared('SELECT id, username, lastfail, failed_attempts, `locked`, enabled, password
				FROM user_auth
				WHERE username = ?
				AND realm = 0',
				[$username]);
		} else {
			$user = db_fetch_row_prepared('SELECT id, username, password, enabled
				FROM user_auth
				WHERE username = ?
				AND realm = 0',
				[$username]);
		}

		$user = is_array($user) ? $user : [];

		// A disabled account takes the unknown-user branch below: the same generic
		// failure and the same throw-away hash cost, so it is not distinguishable
		// from an unknown username by message or timing. Only the log says why.
		if (cacti_sizeof($user) && $user['enabled'] == 'on') {
			if (trim($password) == '') {
				// error
				$error     = true;
				// An unknown or disabled username with an empty password gets the
				// generic message, so this one must too. Only the log says why.
				$error_msg = __('Access Denied!  Login Failed.');

				cacti_log(sprintf('LOGIN FAILED: No password provided for user %s from IP Address %s', $username, get_client_addr()), false, 'AUTH');

				$valid_pass = false;
			} else {
				$matched    = cacti_password_matching_form($password, $user['password']);
				$valid_pass = $matched !== null;
				$password   = $matched ?? $password;
			}

			cacti_log('DEBUG: User \'' . $username . '\' valid password = ' . $valid_pass, false, 'AUTH', POLLER_VERBOSITY_DEBUG);

			if (!$valid_pass) {
				auth_process_lockout($username, 0);

				if (!$error) {
					$error     = true;
					// Same msgid as the unknown-user path so the message, translated
					// or not, does not reveal whether the username exists.
					$error_msg = __('Access Denied!  Login Failed.');

					cacti_log(sprintf('LOGIN FAILED: Local Login Failed for user %s from IP Address %s', $username, get_client_addr()), false, 'AUTH');
				}

				return [];
			}
		} else {
			// Run a throw-away verification against a decoy hash so an unknown
			// username costs the same as a known one. Without this, the valid-user path
			// runs the password hash (tens of ms) while the unknown-user path returns
			// immediately, and the response-time delta lets an attacker enumerate valid
			// usernames. The decoy carries the algorithm and cost that new hashes use,
			// so it cannot drift from them the way a fixed literal did. The verify
			// result is discarded; the decoy is tied to no account.
			//
			// Gate the dummy verify on the same non-empty condition the known-user
			// path uses: that branch skips the verification when the password
			// is empty, so the dummy verify must skip it too. Otherwise an empty
			// password would expose a reversed timing distinction (known user fast,
			// unknown user slow) and still leak username validity.
			if (trim($password) != '') {
				cacti_password_verify_login((string) $password, cacti_password_decoy_hash());
			}

			// error
			$error     = true;
			$error_msg = __('Access Denied!  Login Failed.');

			if (cacti_sizeof($user)) {
				cacti_log(sprintf('LOGIN FAILED: Local Login Failed for user %s from IP Address %s, account disabled.', $username, get_client_addr()), false, 'AUTH');
			} else {
				cacti_log(sprintf('LOGIN FAILED: Invalid user %s specified from IP Address %s', $username, get_client_addr()), false, 'AUTH');
			}

			return [];
		}

		// Sign in applies the inactive account policy too, or an expired account
		// could restart its clock before the next maintenance run disables it.
		if (!secpass_login_expiry_check((int) $user['id'], time())) {
			$error     = true;
			$error_msg = __('Access Denied!  Your account was disabled because it has not been used.  Contact your Cacti administrator.');

			return [];
		}

		if (!$this->enforcePasswordPolicy($username, $password)) {
			$error     = true;
			$error_msg = __('Access Denied!  Your password does not meet the password requirements and you are not allowed to change it.  Contact your Cacti administrator.');

			cacti_log(sprintf('LOGIN FAILED: Password of user %s does not meet the password requirements and the user may not change it, from IP Address %s', $username, get_client_addr()), false, 'AUTH');

			return [];
		}

		return $user;
	}

	/**
	 * Requires a password change when the password no longer meets the
	 * configured complexity rules. secpass_login_expiry_check() records the
	 * last-login timestamp before this runs.
	 * The sign-in completes with the change pending, so the user has the
	 * session that the change password form needs.
	 *
	 * @return bool False when the account may not change its password and must be refused.
	 */
	private function enforcePasswordPolicy(string $username, string $password) : bool {
		if (read_config_option('secpass_forceold') == 'on') {
			$message = secpass_check_pass($password);

			if ($message != 'ok') {
				db_execute_prepared("UPDATE user_auth
					SET must_change_password = 'on'
					WHERE username = ?
					AND realm = 0
					AND enabled = 'on'",
					[$username]);

				$user = db_fetch_row_prepared('SELECT id, password_change
					FROM user_auth
					WHERE username = ?
					AND realm = 0',
					[$username]);

				if (($user['password_change'] ?? '') != 'on') {
					// an account that is refused here keeps no stored sign-in
					db_execute_prepared('DELETE FROM user_auth_cache
						WHERE user_id = ?',
						[$user['id'] ?? 0]);

					return false;
				}

				$forced_msg = __('Your Cacti administrator has forced complex passwords for logins and your current Cacti password does not match the new requirements.  Therefore, you must change your password now.');

				raise_message('forced_password', $forced_msg, MESSAGE_LEVEL_INFO);
			}
		}

		return true;
	}

	/**
	 * Rehashes the stored password if the algorithm/cost has moved on since
	 * it was set. Ported from local_auth_login_process(); no longer
	 * re-verifies the password independently before rehashing it (the
	 * caller only reaches here after verifyCredential() already succeeded,
	 * with the password reduced to the form that it verified).
	 */
	private function rehashIfNeeded(string $username, string $password, string $storedPass) : void {
		if ($storedPass != '' && compat_password_needs_rehash($storedPass, PASSWORD_DEFAULT)) {
			$rehashed = compat_password_hash($password, PASSWORD_DEFAULT);

			db_check_password_length();

			db_execute_prepared('UPDATE user_auth
				SET password = ?
				WHERE username = ?
				AND realm = 0',
				[$rehashed, $username]);
		}
	}
}
