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

use phpseclib4\Crypt\RSA;

/**
 * Clears a users security token. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function clear_auth_cookie() {
	global $config;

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
			if ($realm_id == -1) {
				// Assume local realm for tokens without a realm_id
				$user_id = db_fetch_cell_prepared('SELECT id
					FROM user_auth
					WHERE username = ?
					AND realm = 0',
					array($user_id));
			} else {
				$user_id = db_fetch_cell_prepared('SELECT id
					FROM user_auth
					WHERE username = ?
					AND realm = ?',
					array($user_id, $realm_id));
			}
		}

		if ($user_id > 0) {
			$secret = hash('sha512', $token, false);

			db_execute_prepared('DELETE FROM user_auth_cache
				WHERE user_id = ?
				AND token = ?',
				array($user_id, $secret));
		}

		/* Revoke the server-side credential before clearing browser state. */
		cacti_cookie_session_logout();
	}
}

/**
 * Sets a users security token. Used as part of Cacti's lib functionality.
 *
 * @param array $user User is the user_auth row for the user.
 *
 * @return bool True if token set worked, otherwise false.
 */
function set_auth_cookie($user) {
	global $config;

	if (db_table_exists('user_auth_cache')) {
		clear_auth_cookie();

		try {
			$nssecret = bin2hex(random_bytes(32));
		} catch (Exception $e) {
			cacti_log('FATAL: CSPRNG failed. Cannot generate secure authentication token.', false, 'AUTH');

			return false;
		}

		$secret = hash('sha512', $nssecret, false);

		db_execute_prepared('INSERT INTO user_auth_cache
			(user_id, hostname, last_update, token)
			VALUES
			(?, ?, NOW(), ?);',
			array($user['id'], get_client_addr(), $secret));

		cacti_cookie_session_set($user['id'], $user['realm'], $nssecret);
	}
}

/**
 * Clears a users security token. Used as part of Cacti's lib functionality.
 *
 * @return int The user of the session cookie, otherwise false.
 */
function check_auth_cookie() {
	if (isset($_COOKIE['cacti_remembers']) &&
		is_string($_COOKIE['cacti_remembers']) &&
		read_config_option('auth_cache_enabled') == 'on' &&
		db_table_exists('user_auth_cache')) {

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

		// Legacy support which leaked usernames
		if (!is_numeric($user_id)) {
			if ($realm_id == -1) {
				// Assume local realm for tokens without a realm_id
				$user_id = db_fetch_cell_prepared('SELECT id
					FROM user_auth
					WHERE username = ?
					AND realm = 0',
					array($user_id));
			} else {
				$user_id = db_fetch_cell_prepared('SELECT id
					FROM user_auth
					WHERE username = ?
					AND realm = ?',
					array($user_id, $realm_id));
			}
		}

		if ($user_id > 0 && $user_id != get_guest_account()) {
			if ($realm_id == -1) {
				$user_info = db_fetch_row_prepared('SELECT id, realm, username, enabled, locked
					FROM user_auth
					WHERE id = ?
					AND realm = 0',
					array($user_id));
			} else {
				$user_info = db_fetch_row_prepared('SELECT id, realm, username, enabled, locked
					FROM user_auth
					WHERE id = ?
					AND realm = ?',
					array($user_id, $realm_id));
			}

			/* a disabled account must not be able to authenticate from a cookie
			   it was issued before it was disabled */
			if (cacti_sizeof($user_info) && $user_info['enabled'] != 'on') {
				db_execute_prepared('DELETE FROM user_auth_cache
					WHERE user_id = ?',
					array($user_info['id']));

				return false;
			}

			if (cacti_sizeof($user_info)) {
				$secret = hash('sha512', $token, false);

				// GHSA-xq26-f282-f998: reject remember-me tokens past the 90-day retention window instead of trusting the cron purge alone.
				$found  = db_fetch_cell_prepared('SELECT user_id
					FROM user_auth_cache
					WHERE user_id = ?
					AND token = ?
					AND hostname = ?
					AND last_update >= DATE_SUB(NOW(), INTERVAL 90 DAY)',
					array($user_info['id'], $secret, get_client_addr())
				);

				if (empty($found)) {
					return false;
				} else {
					/* lockout check before logging or rotating the cookie.  An administrator
					   can lock an account while the automatic lockout is off */
					if (auth_process_lockout_check($user_info['username'], $user_info['realm']) || $user_info['locked'] == 'on') {
						db_execute_prepared('DELETE FROM user_auth_cache
							WHERE user_id = ?',
							array($user_info['id']));

						return false;
					}

					/* a remember-me sign in counts as activity for the inactive account
					   policy, and an account past the limit is disabled instead */
					if (read_config_option('secpass_expireaccount') > 0 && !secpass_login_expiry_check($user_info['id'], time())) {
						return false;
					}

					cacti_log("LOGIN: User '" . $user_info['username'] . "' with ID '" . $user_info['id'] . "' Authenticated via Authentication Cookie", false, 'AUTH');

					db_execute_prepared('INSERT IGNORE INTO user_log
						(username, user_id, result, ip, time)
						VALUES
						(?, ?, 2, ?, NOW())',
						array($user_info['username'], $user_info['id'], get_client_addr())
					);

					set_auth_cookie($user_info);

					return $user_info['id'];
				}
			}
		}
	}

	return false;
}

/**
 * Given a username or user_id test if this is a template account Template accounts could be
 * accounts used for the administrative email, for both the guest and template accounts, or a user
 * that is specified by a plugin as a template account.
 *
 * @param int|string $user_id User_id is either the user_id or a username.
 *
 * @return bool True if template account, false otherwise.
 */
function is_template_account($user_id) {
	if (!is_numeric($user_id)) {
		$user_id = db_fetch_cell_prepared('SELECT id FROM user_auth WHERE username = ?', array($user_id));
	}

	if (empty($user_id)) {
		return false;
	}

	if (read_config_option('admin_user') == $user_id) {
		return true;
	} elseif (read_config_option('guest_user') == $user_id) {
		return true;
	} elseif (read_config_option('user_template') == $user_id) {
		return true;
	} else {
		$domain_template = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM user_domains
			WHERE user_id = ?',
			array($user_id));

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
 * Checks whether the inactive account policy has to leave an account enabled. Account 1, the
 * Primary Admin, the guest account and every account used as a user template are exempt, so the
 * policy can neither lock out the administrator nor break guest access or new user creation. The
 * guest and template settings may hold either an id or a username, as get_guest_account() and
 * get_template_account() accept. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The id of the account.
 *
 * @return bool True if the account is exempt, otherwise false.
 */
function secpass_expire_exempt($user_id) {
	$user_id = intval($user_id);

	/* account 1 is the original admin account and stays exempt whoever the Primary Admin is */
	if ($user_id <= 1) {
		return true;
	}

	if (intval(read_config_option('admin_user')) == $user_id) {
		return true;
	}

	foreach (array('guest_user', 'user_template') as $setting) {
		$value = read_config_option($setting);

		if ($value != '' && $value != '0') {
			$account = db_fetch_cell_prepared('SELECT id
				FROM user_auth
				WHERE username = ?
				OR id = ?',
				array($value, $value));

			if (intval($account) == $user_id) {
				return true;
			}
		}
	}

	/* Domain templates and accounts a plugin reports as a template */
	return is_template_account($user_id);
}

/**
 * Returns the enabled local accounts that hold User Management rights, either directly or through
 * an enabled user group. Accounts of other realms are not counted, as they cannot sign in once
 * Cacti uses local authentication again. Used as part of Cacti's lib functionality.
 *
 * @return array Whether each account, by id, is locked.
 */
function secpass_user_admin_ids() {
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

	$admins = array();

	foreach ((cacti_sizeof($accounts) ? $accounts : array()) as $account) {
		$admins[intval($account['id'])] = $account['locked'] == 'on';
	}

	return $admins;
}

/**
 * Disables the enabled local accounts that have not signed in for the given number of days.
 * Exempt accounts are skipped, and when no unlocked local account with User Management rights
 * would stay enabled, the newest of them being disabled stays enabled, preferring an unlocked
 * one. An account that has
 * never signed in (lastlogin -1) is left alone; poller maintenance stamps it first so it
 * gets a full period. Each disabled account is logged. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $days    The number of days an account may go without signing in.
 * @param int $now     The current time as a Unix timestamp.
 * @param int $user_id Check only this account, or 0 to check every account.
 *
 * @return array The ids of the accounts that were disabled.
 */
function secpass_expire_inactive_accounts($days, $now, $user_id = 0) {
	$params    = array(intval($now) - intval($days) * 86400);
	$sql_where = '';

	if ($user_id > 0) {
		$sql_where = 'AND id = ?';
		$params[]  = intval($user_id);
	}

	/* most recently active first, so the account kept for User Management is the newest one */
	$candidates = db_fetch_assoc_prepared("SELECT id, username, lastlogin
		FROM user_auth
		WHERE realm = 0
		AND enabled = 'on'
		AND lastlogin >= 0
		AND lastlogin < ?
		$sql_where
		ORDER BY lastlogin DESC, id",
		$params);

	$expire = array();

	foreach ((cacti_sizeof($candidates) ? $candidates : array()) as $candidate) {
		if (!secpass_expire_exempt($candidate['id'])) {
			$expire[intval($candidate['id'])] = $candidate;
		}
	}

	if (!cacti_sizeof($expire)) {
		return array();
	}

	$admins = secpass_user_admin_ids();

	/* a locked account cannot manage users until its lock clears, so it does not count as the
	   one left; when no unlocked one is left, one of those being disabled is kept, a locked
	   one only if none is unlocked, as a lock clears and a disable does not */
	$unlocked = array_keys(array_filter($admins, function ($locked) {
		return !$locked;
	}));

	if (cacti_sizeof($admins) && !cacti_sizeof(array_diff($unlocked, array_keys($expire)))) {
		/* the newest unlocked administrator, or the newest one if all of them are locked */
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

	$disabled = array();

	foreach ($expire as $id => $candidate) {
		/* a sign in since the accounts were read moves lastlogin, and then the account stays enabled */
		db_execute_prepared("UPDATE user_auth
			SET enabled = ''
			WHERE id = ?
			AND enabled = 'on'
			AND lastlogin = ?",
			array($id, $candidate['lastlogin']));

		if (db_affected_rows() > 0) {
			$disabled[] = $id;

			// Revoke remember-me tokens and open sessions as user_disable() does
			db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', array($id));
			db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ?', array($id));
			db_execute_prepared('DELETE FROM sessions WHERE user_id = ?', array($id));

			reset_user_perms($id);

			cacti_log(sprintf('NOTE: User %s disabled for inactivity after %d days without signing in', $candidate['username'], floor(($now - $candidate['lastlogin']) / 86400)), false, 'AUTH');
		}
	}

	return $disabled;
}

/**
 * Applies the inactive account policy to an account that has just proved its password or a
 * remember-me token, and restarts its period. A local account past the limit is disabled, as
 * the next maintenance run would do. The account is read again afterwards, and the sign in is
 * refused unless it is still enabled, whatever disabled it since its credential was checked.
 * Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The id of the account signing in.
 * @param int $now     The current time as a Unix timestamp.
 *
 * @return bool False if the account is not enabled and must not sign in, otherwise true.
 */
function secpass_login_expiry_check($user_id, $now) {
	secpass_expire_inactive_accounts(read_config_option('secpass_expireaccount'), $now, $user_id);

	db_execute_prepared("UPDATE user_auth
		SET lastlogin = ?
		WHERE id = ?
		AND realm = 0
		AND enabled = 'on'",
		array($now, $user_id));

	return db_fetch_cell_prepared('SELECT enabled FROM user_auth WHERE id = ?', array($user_id)) == 'on';
}

/**
 * If basic auth is used, return the valid username.
 *
 * @return string The new username, or false if one was not passed.
 */
function get_basic_auth_username() {
	global $config;

	/* Only trust Remote-User / PHP_AUTH_USER headers when Basic Auth is the
	 * configured auth method (auth_method == 2).  Accepting these headers
	 * unconditionally allows any proxy or client to spoof arbitrary usernames.
	 * GHSA-9ffc-rr2g-c8hh */
	if (read_config_option('auth_method') != 2) {
		return false;
	}

	/* REMOTE_USER and REDIRECT_REMOTE_USER are set by the web server's own
	 * authentication module, so they take precedence. PHP fills PHP_AUTH_USER
	 * by decoding the Authorization header itself; a site whose web server
	 * sets REMOTE_USER can turn it off in include/config.php. */
	if (isset($_SERVER['REMOTE_USER']) && $_SERVER['REMOTE_USER'] !== '') {
		$username = str_replace("\\", "\\\\", $_SERVER['REMOTE_USER']);
	} elseif (isset($_SERVER['REDIRECT_REMOTE_USER']) && $_SERVER['REDIRECT_REMOTE_USER'] !== '') {
		$username = str_replace("\\", "\\\\", $_SERVER['REDIRECT_REMOTE_USER']);
	} elseif (isset($_SERVER['PHP_AUTH_USER']) && $_SERVER['PHP_AUTH_USER'] !== '' && ($config['auth_basic_allow_php_auth_user'] ?? true) !== false) {
		$username = str_replace("\\", "\\\\", $_SERVER['PHP_AUTH_USER']);
	/* The HTTP_-prefixed variants are populated from client request headers
	 * (Remote-User:, PHP-Auth-User:, Redirect-Remote-User:) and are forgeable.
	 * Trust only the server-set PHP_AUTH_USER / REMOTE_USER / REDIRECT_REMOTE_USER
	 * that the web server provides after enforcing Basic Auth. GHSA-qrm4-7q3w-qc3v */
	} else {
		$username = false;
	}

	if ($username !== false) {
		if (strpos($username, '@') !== false) {
			$upart = explode('@', $username);
			$username = $upart[0];
		}

		/* Handle mapping basic accounts to shortform accounts.
		 * Format of map file is CSV: basic,shortform */
		$mapfile = read_config_option('path_basic_mapfile');
		if ($mapfile != '' && file_exists($mapfile) && is_readable($mapfile)) {
			$records = file($mapfile);
			$found   = false;

			if (cacti_sizeof($records)) {
				foreach($records as $r) {
					if (trim($r) === '') {
						continue;
					}

					$parts = str_getcsv($r, ',', '"', '');

					if (cacti_sizeof($parts) < 2) {
						continue;
					}

					[$basic, $shortform] = $parts;

					if (trim($basic) == $username) {
						$username = trim($shortform);
						$found    = true;

						break;
					}
				}
			}

			/* this runs on every request now, so only log when signing in */
			if (!$found && !isset($_SESSION['sess_user_id'])) {
				cacti_log("WARNING: Username $username not found in basic mapfile.", false, 'AUTH');
			}
		}
	}

	return $username;
}

/**
 * Hold an existing Web Basic session to the identity the web server presents on this request.
 * The identity is verified when the session is created; this repeats the check on later
 * requests and ends the session when the identity is missing, differs from the one the session
 * was created for, or its account is disabled or locked. Used as part of Cacti's lib
 * functionality.
 *
 * @param string|bool $username The identity from get_basic_auth_username(), or false.
 * @param array|bool $current_user The realm 2 account of that identity, empty if there is none.
 *
 * @return bool True if the session was kept, false if there is none or it was ended.
 */
function auth_basic_session_recheck($username, $current_user) {
	if (!isset($_SESSION['sess_user_id'])) {
		return false;
	}

	$user_id = (int) $_SESSION['sess_user_id'];
	$valid   = false;

	/* Several upstream names can sanitize to one account name, so the session
	 * is also held to the unsanitized name recorded when it was created. */
	if ($username !== false && isset($_SESSION['sess_basic_auth_user']) && $_SESSION['sess_basic_auth_user'] === $username) {
		if (cacti_sizeof($current_user)) {
			$valid = $current_user['enabled'] == 'on' && $current_user['locked'] != 'on' && $user_id === (int) $current_user['id'];
		} else {
			/* auth_login.php signs an identity without a realm 2 account in as the guest account */
			$guest_user_id = (int) get_guest_account();
			$valid         = $guest_user_id > 0 && $user_id === $guest_user_id;
		}
	}

	if (!$valid) {
		cacti_log('NOTE: Web Basic session for user id ' . $user_id . ' ended, it no longer matches the identity passed by the web server', false, 'AUTH');

		cacti_session_destroy();
		cacti_session_start(true);
	}

	return $valid;
}

/**
 * Validate a Web Basic Single Logout (SLO) URL. The URL is sent to the browser as a
 * redirect, so only absolute http and https URLs are accepted. Used as part of Cacti's
 * lib functionality.
 *
 * @param mixed $url The URL to validate.
 *
 * @return string|false The trimmed URL, an empty string when no URL is set, or false when
 *   the URL is not valid.
 */
function auth_basic_logout_url_validate($url) {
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
 * Return the Single Logout (SLO) URL to redirect to when a Web Basic user logs out. Used
 * as part of Cacti's lib functionality.
 *
 * @return string The validated SLO URL, or an empty string when Web Basic logout is not
 *   enabled or the URL is not set or not valid.
 */
function auth_basic_logout_url() {
	if (read_config_option('auth_method') != 2 || read_config_option('basic_auth_logout') != 'on') {
		return '';
	}

	$url = auth_basic_logout_url_validate(read_config_option('basic_auth_logout_url'));

	return $url === false ? '' : $url;
}

/**
 * Check that a Web Basic Single Logout (SLO) request came from Cacti. An SLO also ends
 * the identity provider session, so it requires either a POST, whose token csrf-magic
 * has verified, or the token carried by the Logout link in the user menu. Used as part
 * of Cacti's lib functionality.
 *
 * @return bool True when the request carries a valid token.
 */
function auth_basic_logout_request_valid() {
	if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
		return csrf_check(false);
	}

	$token = get_nfilter_request_var('__csrf_magic');

	return is_string($token) && $token !== '' && csrf_check_tokens($token);
}

/**
 * Copies user account. Used as part of Cacti's lib functionality.
 *
 * @param string $template_user Username of the user account that should be used as the template.
 * @param string $new_user New username of the account to be created/overwritten.
 * @param int $template_realm New realm of the account.
 * @param int $new_realm New realm of the account to be created, overwrite not affected, but is
 *   used for lookup.
 * @param bool $overwrite Allow overwrite of existing user, preserves username, fullname, password
 *   and realm.
 * @param array $data_override Array of user_auth field and values to override on the new user.
 *
 * @return int|bool The new users id, or false on no copy.
 */
function user_copy($template_user, $new_user, $template_realm = 0, $new_realm = 0, $overwrite = false, $data_override = array()) {
	global $database_last_error;

	/* ================= input validation ================= */
	input_validate_input_number($template_realm);
	input_validate_input_number($new_realm);
	/* ==================================================== */

	if (trim((string) $new_user) === '') {
		return false;
	}

	/* Check get template users array */
	$user_auth = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE username = ?
		AND realm = ?',
		array($template_user, $template_realm));

	if (!cacti_sizeof($user_auth)) {
		return false;
	}

	$template_id = $user_auth['id'];

	/* the lockout, login and password history belong to each account, not to its template */
	$account_state = array(
		'locked'           => '',
		'failed_attempts'  => 0,
		'lastfail'         => 0,
		'lastlogin'        => -1,
		'lastchange'       => -1,
		'password_history' => '-1',
	);

	/* Create update/insert for new/existing user */
	$user_exist = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE username = ?
		AND realm = ?',
		array($new_user, $new_realm));

	if (cacti_sizeof($user_exist)) {
		if ($overwrite) {
			/* Overwrite existing user */
			$user_auth['id']            = $user_exist['id'];
			$user_auth['username']      = $user_exist['username'];
			$user_auth['password']      = $user_exist['password'];
			$user_auth['realm']         = $user_exist['realm'];
			$user_auth['full_name']     = $user_exist['full_name'];
			$user_auth['email_address'] = $user_exist['email_address'];
 			$user_auth['must_change_password'] = $user_exist['must_change_password'];
			$user_auth['enabled']       = $user_exist['enabled'];

			foreach ($account_state as $field => $default) {
				$user_auth[$field] = $user_exist[$field] ?? $default;
			}
		} else {
			/* User already exists, duplicate users are bad */
			raise_message(19);

			return false;
		}
	} else {
		/* new user */
		try {
			$random_password = bin2hex(random_bytes(16));
		} catch (Exception $e) {
			cacti_log('FATAL: CSPRNG failed. Cannot generate secure placeholder password for user copy.', false, 'AUTH');

			return false;
		}

		$user_auth['id']            = 0;
		$user_auth['username']      = $new_user;
		$user_auth['enabled']       = 'on';
		$user_auth['password']      = compat_password_hash($random_password, PASSWORD_DEFAULT);
		$user_auth['email_address'] = '';
 		$user_auth['realm']         = $new_realm;

		$user_auth['must_change_password'] = 'on';

		foreach ($account_state as $field => $default) {
			$user_auth[$field] = $default;
		}
	}

	/* Update data_override fields */
	if (is_array($data_override)) {
		foreach ($data_override as $field => $value) {
			if (isset($user_auth[$field]) && $field != 'id' && $field != 'username') {
				$user_auth[$field] = $value;
			}
		}
	}

	/* Save the user */
	$database_last_error = '';

	$new_id = sql_save($user_auth, 'user_auth');

	/* false, or '0' when the save assigned no id */
	if (empty($new_id)) {
		return false;
	}

	/* sql_save() returns the id of an existing user also when the statement failed.  The error
	 * of an attempt that was retried stays recorded, but the retry then reports changed rows.
	 */
	if (!empty($database_last_error) && db_affected_rows() < 1) {
		return false;
	}

	/* a user copied onto itself, as Batch Copy allows, already has the template's rights,
	   and removing them below would leave it with none to read back */
	if (cacti_sizeof($user_exist) && $user_exist['id'] == $template_id) {
		return $new_id;
	}

	/* Create/Update permissions and settings */
	if (cacti_sizeof($user_exist) && $overwrite) {
		db_execute_prepared('DELETE FROM user_auth_perms WHERE user_id = ?', array($user_exist['id']));
		db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id = ?', array($user_exist['id']));
		/* the destination's Logout Everywhere mark still applies to its own sessions */
		db_execute_prepared('DELETE FROM settings_user WHERE user_id = ? AND name != ?', array($user_exist['id'], 'logout_everywhere'));
		db_execute_prepared('DELETE FROM settings_tree WHERE user_id = ?', array($user_exist['id']));

		/* an overwritten user ends up in the template's groups only */
		db_execute_prepared('DELETE FROM user_auth_group_members WHERE user_id = ?', array($user_exist['id']));
	}

	$user_auth_perms = db_fetch_assoc_prepared('SELECT *
		FROM user_auth_perms
		WHERE user_id = ?',
		array($template_id));

	if (cacti_sizeof($user_auth_perms)) {
		foreach ($user_auth_perms as $row) {
			$row['user_id'] = $new_id;
			sql_save($row, 'user_auth_perms', array('user_id', 'item_id', 'type'), false);
		}
	}

	$user_auth_realm = db_fetch_assoc_prepared('SELECT *
		FROM user_auth_realm
		WHERE user_id = ?',
		array($template_id));

	if (cacti_sizeof($user_auth_realm)) {
		foreach ($user_auth_realm as $row) {
			$row['user_id'] = $new_id;
			sql_save($row, 'user_auth_realm', array('realm_id', 'user_id'), false);
		}
	}

	/* the template's Logout Everywhere mark belongs to the template's sessions only */
	$settings_user = db_fetch_assoc_prepared('SELECT *
		FROM settings_user
		WHERE user_id = ?
		AND name != ?',
		array($template_id, 'logout_everywhere'));

	if (cacti_sizeof($settings_user)) {
		foreach ($settings_user as $row) {
			$row['user_id'] = $new_id;
			sql_save($row, 'settings_user', array('user_id', 'name'), false);
		}
	}

	$settings_tree = db_fetch_assoc_prepared('SELECT *
		FROM settings_tree
		WHERE user_id = ?',
		array($template_id));

	if (cacti_sizeof($settings_tree)) {
		foreach ($settings_tree as $row) {
			$row['user_id'] = $new_id;
			sql_save($row, 'settings_tree', array('user_id', 'graph_tree_item_id'), false);
		}
	}

	/* apply group permissions for the user */
	$groups = db_fetch_assoc_prepared('SELECT group_id
		FROM user_auth_group_members
		WHERE user_id = ?',
		array($template_id));

	if (cacti_sizeof($groups)) {
		foreach($groups as $g) {
			$sql[] = '(' . $new_id . ', ' . $g['group_id'] . ')';
		}

		db_execute('INSERT IGNORE INTO user_auth_group_members
			(user_id, group_id) VALUES ' . implode(',', $sql));
	}

	/* the sessions of an overwritten user load the copied permissions */
	if (cacti_sizeof($user_exist) && $overwrite) {
		reset_user_perms($new_id);
	}

	api_plugin_hook_function('copy_user', array('template_id' => $template_id, 'new_id' => $new_id));

	return $new_id;
}


/**
 * Remove a user account. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id Id os the user account to remove.
 *
 * @return void No value is returned.
 */
function user_remove($user_id) {
	/* ================= input validation ================= */
	input_validate_input_number($user_id);
	/* ==================================================== */

	/* the template and guest accounts are in use by the login process */
	if (is_template_account($user_id) || (int) $user_id === (int) get_guest_account()) {
		raise_message(21);

		return;
	}

	db_execute_prepared('DELETE FROM user_auth WHERE id = ?', array($user_id));
	db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM user_auth_perms WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM user_auth_group_members WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM settings_user WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM settings_tree WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM sessions WHERE user_id = ?', array($user_id));

	api_plugin_hook_function('user_remove', $user_id);
}

/**
 * Disable a user account. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id Id of the user account to disable.
 *
 * @return void No value is returned.
 */
function user_disable($user_id) {
	/* ================= input validation ================= */
	input_validate_input_number($user_id);
	/* ==================================================== */

	db_execute_prepared("UPDATE user_auth SET enabled = '' WHERE id = ?", array($user_id));
	db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM sessions WHERE user_id = ?', array($user_id));

	reset_user_perms($user_id);
}

/**
 * Enable a user account. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id Id of the user account to enable.
 *
 * @return void No value is returned.
 */
function user_enable($user_id) {
	/* ================= input validation ================= */
	input_validate_input_number($user_id);
	/* ==================================================== */

	/* re-enabling a disabled account starts a new inactivity period, or the
	   inactive account policy disables it again on the next maintenance run */
	db_execute_prepared("UPDATE user_auth SET lastlogin = ? WHERE id = ? AND enabled != 'on'", array(time(), $user_id));
	db_execute_prepared("UPDATE user_auth SET enabled = 'on' WHERE id = ?", array($user_id));

	reset_user_perms($user_id);
}

/**
 * Return a list of system user authentication realms. Used as part of Cacti's lib functionality.
 *
 * @param bool $login If true, we also set the local login realm.
 *
 * @return array Of login realms.
 */
function get_auth_realms($login = false) {
	if (read_config_option('auth_method') == 4) {
		$drealms = db_fetch_assoc('SELECT domain_id, domain_name
			FROM user_domains
			WHERE enabled="on"
			ORDER BY domain_name');

		if (cacti_sizeof($drealms)) {
			if ($login) {
				$new_realms['0'] = array(
					'name'     => __('Local'),
					'selected' => false
				);

				foreach($drealms as $realm) {
					$new_realms[1000+$realm['domain_id']] = array(
						'name'     => $realm['domain_name'],
						'selected' => false
					);
				}

				$default_realm = db_fetch_cell('SELECT domain_id
					FROM user_domains
					WHERE defdomain=1
					AND enabled="on"');

				if (!empty($default_realm)) {
					$new_realms[1000+$default_realm]['selected'] = true;
				} else {
					$new_realms['0']['selected'] = true;
				}
			} else {
				$new_realms['0'] = __('Local');
				foreach($drealms as $realm) {
					$new_realms[1000+$realm['domain_id']] = $realm['domain_name'];
				}
			}

			return $new_realms;
		}

		/* with no enabled domain a local account can still sign in */
		if ($login) {
			return array('0' => array('name' => __('Local'), 'selected' => true));
		}

		return array('0' => __('Local'));
	} elseif ($login) {
		return array(
			'0' => array('name' => __('Local')),
			'3' => array('name' => __('LDAP'))
		);
	} else {
		return array(
			'0' => __('Local'),
			'3' => __('LDAP'),
			'2' => __('Web Basic'),
		);
	}
}

/**
 * Verify that a posted login realm belongs to an enabled LDAP domain.
 *
 * @param int $realm The posted login realm, 1000 plus the domain id.
 *
 * @return bool True when the realm belongs to an enabled domain.
 */
function auth_login_is_valid_domain_realm($realm) {
	/* only plain digits: no floats, exponents, signs, hex or whitespace */
	if (!is_int($realm) && (!is_string($realm) || !ctype_digit($realm))) {
		return false;
	}

	$realm = filter_var($realm, FILTER_VALIDATE_INT);

	if ($realm === false || $realm <= 1000) {
		return false;
	}

	$valid_realms = get_auth_realms(true);

	return is_array($valid_realms) && array_key_exists($realm, $valid_realms);
}

/**
 * Determines whether the current user is allowed to view a certain graph. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $local_graph_id The ID of the graph to check permissions for.
 * @param int $user_id The ID of the user to check permissions for.
 * @param bool $hide_disabled False to ignore the "Hide Disabled Devices" setting of the user,
 *   which is a display choice, for the management of the graph.
 *
 * @return bool Whether the current user is allowed the view the specified graph or not.
 */
function is_graph_allowed($local_graph_id, $user_id = 0, $hide_disabled = true) {
	$rows  = 0;

	get_allowed_graphs('', '', '', $rows, $user_id, $local_graph_id, $hide_disabled);

	return ($rows > 0);
}

/**
 * Ends a Graph management request for a Graph the current user may not use, or one that would
 * move a Graph to a Device they may not use, and returns them to the Graph list. Used by
 * graphs.php and graphs_items.php.
 *
 * @param int $local_graph_id The Graph to change, or 0 for a new Graph.
 * @param int $host_id        The Device the Graph is to use, or 0 when it does not change.
 *
 * @return void Returns only when the user may make the change.
 */
function graph_management_require_allowed($local_graph_id, $host_id = 0) {
	$allowed      = true;
	$current_host = 0;

	if ($local_graph_id > 0) {
		$allowed      = is_graph_allowed($local_graph_id, 0, false);
		$current_host = db_fetch_cell_prepared('SELECT host_id FROM graph_local WHERE id = ?', array($local_graph_id));
	}

	if ($allowed && $host_id > 0 && $host_id != $current_host) {
		$allowed = is_device_allowed($host_id, 0, false);
	}

	if (!$allowed) {
		raise_message('permission_denied');

		/* the full page, which the console's AJAX loader also takes its content from */
		header('Location: graphs.php');
		exit;
	}
}

/**
 * A helper function to checking Tree permissions. Used as part of Cacti's lib functionality.
 *
 * @param array $objects A set of tree objects.
 * @param int $policy The policy to check.
 *
 * @return bool True if there is access else false.
 */
function auth_check_perms($objects, $policy) {
	$objectSize = cacti_sizeof($objects);

	/* policy == allow AND matches = DENY */
	if ($objectSize && $policy == 1) {
		return false;
	/* policy == deny AND matches = ALLOW */
	} elseif ($objectSize && $policy == 2) {
		return true;
	/* policy == allow AND no matches = ALLOW */
	} elseif (!$objectSize && $policy == 1) {
		return true;
	/* policy == deny AND no matches = DENY */
	} elseif (!$objectSize && $policy == 2) {
		return false;
	}
}

/**
 * A helper function to extend Cacti roles with additional realms or to add a new role. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $role_name The role to extend or add.
 * @param array $files The filenames to add to the role.
 *
 * @return void No value is returned.
 */
function auth_augment_roles($role_name, $files) {
	global $user_auth_roles, $user_auth_realm_filenames;

	foreach($files as $file) {
		if (isset($user_auth_realm_filenames[$file])) {
			if (!isset($user_auth_roles[$role_name]) || array_search($user_auth_realm_filenames[$file], $user_auth_roles[$role_name], true) === false) {
				$user_auth_roles[$role_name][] = $user_auth_realm_filenames[$file];
			}
		} else {
			if (isset($_SESSION['sess_auth_names'][$file])) {
				$realm_id = $_SESSION['sess_auth_names'][$file];
			} else {
				$realm_id = db_fetch_cell_prepared('SELECT id+100 AS realm
					FROM plugin_realms
					WHERE file = ?
					OR file LIKE ?
					OR file LIKE ?
					OR file LIKE ?',
					array(
						$file,
						$file . ',%',
						'%,' . $file . ',%',
						'%,' . $file
					)
				);

				if ($realm_id > 0) {
					$_SESSION['sess_auth_names'][$file] = $realm_id;
				}
			}

			if (!empty($realm_id)) {
				if (!isset($user_auth_roles[$role_name])) {
					$user_auth_roles[$role_name][] = $realm_id;
				} elseif (array_search($realm_id, $user_auth_roles[$role_name]) === false) {
					$user_auth_roles[$role_name][] = $realm_id;
				}
			}
		}
	}
}

/**
 * A helper function to extend Cacti roles with additional realms or to add a new role. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $role_name The role to extend or add.
 * @param string $auth_name The name that must be mapped.
 *
 * @return void No value is returned.
 */
function auth_augment_roles_byname($role_name, $auth_name) {
	global $user_auth_roles, $user_auth_realm_filenames;

	if (isset($_SESSION['sess_auth_names'][$auth_name])) {
		$realm_id = $_SESSION['sess_auth_names'][$auth_name];
	} else {
		$realm_id = db_fetch_cell_prepared('SELECT id+100 AS realm
			FROM plugin_realms
			WHERE display = ?',
			array($auth_name));

		if ($realm_id > 0) {
			$_SESSION['sess_auth_names'][$auth_name] = $realm_id;
		}
	}

	if (!empty($realm_id)) {
		if (!isset($user_auth_roles[$role_name])) {
			$user_auth_roles[$role_name][] = $realm_id;
		} elseif (array_search($realm_id, $user_auth_roles[$role_name]) === false) {
			$user_auth_roles[$role_name][] = $realm_id;
		}
	}
}

/**
 * Determines whether the current user is allowed to view a certain graph tree. Used as part of
 * Cacti's lib functionality.
 *
 * This is the permission only, and tree management relies on it for trees that are not published.
 * Code that shows a tree must also check that it is enabled, as get_allowed_trees() does.
 *
 * @param int $tree_id The ID of the graph tree to check permissions for.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 *
 * @return bool Whether the current user is allowed the view the specified graph tree or not.
 */
function is_tree_allowed($tree_id, $user_id = 0) {
	$user_id = (int) $user_id;

	if ($user_id === -1 || read_config_option('auth_method') == 0) {
		return true;
	}

	$session_user = (int) ($_SESSION['sess_user_id'] ?? 0);

	if ($user_id === 0) {
		$user_id = $session_user;
	}

	if ($user_id === 0) {
		return false;
	}

	/* the session remembers answers for the signed-in user only */
	if ($user_id === $session_user) {
		if (!isset($_SESSION['sess_tree_perms'][$tree_id])) {
			$_SESSION['sess_tree_perms'][$tree_id] = auth_tree_permitted($tree_id, $user_id);
		}

		return $_SESSION['sess_tree_perms'][$tree_id];
	}

	return auth_tree_permitted($tree_id, $user_id);
}

/**
 * Evaluates the tree policies of a user and of the user's groups for one tree.
 *
 * @param int $tree_id The ID of the graph tree to check permissions for.
 * @param int $user_id The ID of the user to check permissions for.
 *
 * @return bool True if the user or one of the user's groups grants the tree, false otherwise.
 */
function auth_tree_permitted($tree_id, $user_id) {
	$policy = db_fetch_cell_prepared('SELECT policy_trees
		FROM user_auth
		WHERE id = ?',
		array($user_id));

	$trees  = db_fetch_assoc_prepared('SELECT user_id
		FROM user_auth_perms
		WHERE user_id = ?
		AND type = 2
		AND item_id = ?',
		array($user_id, $tree_id));

	if (auth_check_perms($trees, $policy)) {
		return true;
	}

	/* each group decides with its own policy and its own exception for this tree */
	$groups = db_fetch_assoc_prepared("SELECT uag.policy_trees, COUNT(uagp.item_id) AS exceptions
		FROM user_auth_group AS uag
		INNER JOIN user_auth_group_members AS uagm
		ON uag.id = uagm.group_id
		LEFT JOIN user_auth_group_perms AS uagp
		ON uagp.group_id = uag.id
		AND uagp.type = 2
		AND uagp.item_id = ?
		WHERE uag.enabled = 'on'
		AND uagm.user_id = ?
		GROUP BY uag.id, uag.policy_trees",
		array($tree_id, $user_id));

	foreach ($groups as $g) {
		if (auth_check_perms($g['exceptions'] > 0 ? array($g) : array(), $g['policy_trees'])) {
			return true;
		}
	}

	return false;
}

/**
 * Determines whether the current user is allowed to view a certain device. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $device_id The ID of the device to check permissions for.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 * @param bool $hide_disabled False to ignore the "Hide Disabled Devices" setting of the user,
 *   which is a display choice, for the management of the device and its objects.
 *
 * @return bool Whether the current user is allowed the view the specified device or not.
 */
function is_device_allowed($device_id, $user_id = 0, $hide_disabled = true) {
	$total_rows = -2;
	get_allowed_devices('', '', '', $total_rows, $user_id, $device_id, $hide_disabled);
	return ($total_rows > 0);
}

/**
 * Returns what a page shows for a device: the column of the device, or
 * 'Restricted' when the current user may not view the device. A user who may
 * view every device sees the column as stored, also for a device that their
 * settings hide as disabled, and nothing for a device that does not exist.
 * Used as part of Cacti's lib functionality.
 *
 * @param int $device_id The ID of the device.
 * @param string $column A column expression of the host table. Never pass
 *   request data.
 *
 * @return mixed The column value, false for a missing device, or 'Restricted'.
 */
function get_allowed_device_description($device_id, $column = 'description') {
	if ($device_id > 0 && read_config_option('auth_method') != 0
		&& (!isset($_SESSION['sess_user_id']) || !get_simple_device_perms($_SESSION['sess_user_id']))
		&& !is_device_allowed($device_id)) {
		return __('Restricted');
	}

	return db_fetch_cell_prepared("SELECT $column FROM host WHERE id = ?", array($device_id));
}

/**
 * Determines whether the current user may choose a Data Source for a Graph Item. The Data
 * Source of a Device needs permission for that Device, as the Data Source choices of the Graph
 * Item form do, and one without a Device needs permission for any Device, as the Data Source
 * lookup of that form does. A reference that names no Data Source is refused, since it cannot
 * be checked; 0 is the value for none. The "Hide Disabled Devices" setting is a display choice
 * and does not apply. A user without Device restrictions may choose any value, as before. The
 * Data Sources page (data_source_authorized()) lets a user without a permitted Device edit a
 * Data Source that has no Device, while attaching one to a Graph needs a permitted Device, as
 * the lookup requires. Used by graphs.php and graphs_items.php.
 *
 * @param int $task_item_id The Data Source Item the Graph Item is to use, or 0 for none.
 *
 * @return bool True when the user may choose the Data Source.
 */
function is_graph_item_data_source_allowed($task_item_id) {
	$task_item_id = (int) $task_item_id;

	if ($task_item_id <= 0 || read_config_option('auth_method') == 0
		|| (isset($_SESSION['sess_user_id']) && get_simple_device_perms($_SESSION['sess_user_id']))) {
		return true;
	}

	$sources = db_fetch_assoc_prepared('SELECT dl.host_id
		FROM data_template_rrd AS dtr
		INNER JOIN data_local AS dl
		ON dl.id = dtr.local_data_id
		WHERE dtr.id = ?',
		array($task_item_id));

	/* a failed query, and a reference that names no Data Source, allow nothing */
	if (!is_array($sources) || !cacti_sizeof($sources)) {
		return false;
	}

	/* without a Device the user needs any Device, by the Devices the lists use and not by a cached count of them */
	if ($sources[0]['host_id'] == 0) {
		return cacti_sizeof(get_manageable_device_ids()) > 0;
	}

	return is_device_allowed($sources[0]['host_id'], 0, false);
}

/**
 * Returns the IDs of the Devices the current user may use in the management of Graphs and Data
 * Sources. The "Hide Disabled Devices" setting is a display choice and does not apply. A page
 * asks more than once, and the Devices of a user do not change within a request, so they are
 * read once. Used by is_graph_item_data_source_allowed() and get_manageable_devices_where(),
 * which leave out a user without Device restrictions first.
 *
 * @return array The Device IDs, as integers.
 */
function get_manageable_device_ids() {
	static $allowed = array();

	$user_id = isset($_SESSION['sess_user_id']) ? (int) $_SESSION['sess_user_id'] : 0;

	if (!isset($allowed[$user_id])) {
		$total_rows = -1;

		$allowed[$user_id] = array_map('intval', array_column(get_allowed_devices('', '', '', $total_rows, 0, 0, false), 'id'));
	}

	return $allowed[$user_id];
}

/**
 * Returns the SQL condition that keeps a list to the Devices the current user may use in the
 * management of Graphs and Data Sources, which are the Devices that their saves accept. The
 * "Hide Disabled Devices" setting is a display choice and does not apply. A user without Device
 * restrictions gets no condition, so their lists do not change. Used by graphs.php,
 * graphs_items.php, data_sources.php and lib/html_form_template.php.
 *
 * @param string $column    The column that holds the Device ID. Never pass request data.
 * @param bool   $no_device True to keep the rows that have no Device, which are open to a
 *                          user who may use a Device.
 *
 * @return string The condition, or an empty string when there is nothing to limit.
 */
function get_manageable_devices_where($column, $no_device = false) {
	if (read_config_option('auth_method') == 0
		|| (isset($_SESSION['sess_user_id']) && get_simple_device_perms($_SESSION['sess_user_id']))) {
		return '';
	}

	$device_ids = get_manageable_device_ids();

	if (!cacti_sizeof($device_ids)) {
		return '1 = 0';
	}

	if ($no_device) {
		$device_ids[] = 0;
	}

	return "$column IN (" . implode(', ', $device_ids) . ')';
}

/**
 * Determines whether the current user is allowed to view a certain graph template. Used as part
 * of Cacti's lib functionality.
 *
 * @param int $graph_template_id The ID of the graph template to check permissions for.
 * @param int $user If checking a user, specify the user_id otherwise for the current user leave
 *   blank.
 *
 * @return bool Whether the current user is allowed the view the specified graph template or not.
 */
function is_graph_template_allowed($graph_template_id, $user = 0) {
	$total_rows = -2;
	get_allowed_graph_templates('', '', '', $total_rows, $user, $graph_template_id);

	return ($total_rows > 0);
}

/**
 * Returns a true or false as to whether or not a specific view type is allowed View options
 * include 'show_tree', 'show_list', 'show_preview', 'graph_settings'. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $view The view to check for permissions on.
 *
 * @return bool True if allowed, else false.
 */
function is_view_allowed($view = 'show_tree') {
	$allowed_views = array('show_tree', 'show_list', 'show_preview', 'graph_settings');

	if (!in_array($view, $allowed_views, true)) {
		cacti_log("WARNING: Invalid view parameter '$view' in is_view_allowed()", false, 'AUTH');

		return false;
	}

	if (read_config_option('auth_method') != 0) {
		if (!isset($_SESSION['sess_user_id'])) {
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
					array($_SESSION['sess_user_id'])
				), $view, $view
			);

			if (isset($values[3])) {
				return false;
			} elseif (isset($values['on'])) {
				return true;
			} elseif (isset($values[2])) {
				return true;
			}
		}
		$value = db_fetch_cell_prepared("SELECT `$view`
			FROM user_auth
			WHERE id = ?",
			array($_SESSION['sess_user_id'])
		);

		return ($value == 'on');
	} else {
		return true;
	}
}

/**
 * Given a tree id and a branch id, check if it's empty. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $tree_id The Cacti Tree id.
 * @param int $parent The Cacti Tree branch id.
 * @param array $visited Branches already checked by this walk, so a stored parent cycle ends.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 *
 * @return bool True if empty, else false.
 */
function is_tree_branch_empty($tree_id, $parent = 0, &$visited = array(), $user_id = 0) {
	// a stored parent cycle would otherwise recurse forever
	if (isset($visited[$parent])) {
		return true;
	}

	$visited[$parent] = true;

	$graphs = array_rekey(
		db_fetch_assoc_prepared('SELECT local_graph_id
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND local_graph_id > 0
			AND parent = ?',
			array($tree_id, $parent)
		), 'local_graph_id', 'local_graph_id'
	);

	$simple_perms = get_simple_graph_perms($user_id != 0 ? $user_id : $_SESSION['sess_user_id']);
	$graph_rows   = 0;

	if (cacti_sizeof($graphs) && ($simple_perms || cacti_sizeof(get_allowed_graphs('gl.id IN(' . implode(',', $graphs) . ')', 'gtg.title_cache', '', $graph_rows, $user_id))) > 0) {
		return false;
	}

	$hosts = array_rekey(
		db_fetch_assoc_prepared('SELECT host_id
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND host_id > 0
			AND parent = ?',
			array($tree_id, $parent)
		), 'host_id', 'host_id'
	);

	$sites = array_rekey(
		db_fetch_assoc_prepared('SELECT site_id
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND site_id > 0
			AND parent = ?',
			array($tree_id, $parent)
		), 'site_id', 'site_id'
	);

	$total_rows = -1;

	if (!cacti_sizeof($sites)) {
		if (cacti_sizeof($hosts) && cacti_sizeof(get_allowed_devices('h.id IN(' . implode(',', $hosts) . ')', 'description', '', $total_rows, $user_id)) > 0) {
			return false;
		}
	} else {
		// a device can sit in the branch next to the sites
		$site_hosts = $hosts;

		foreach($sites as $site) {
			$site_hosts += array_rekey(
				db_fetch_assoc_prepared('SELECT id
					FROM host
					WHERE site_id = ?',
					array($site)
				), 'id', 'id'
			);
		}

		if (cacti_sizeof($site_hosts) && cacti_sizeof(get_allowed_devices('h.id IN(' . implode(',', $site_hosts) . ')', 'description', '', $total_rows, $user_id)) > 0) {
			return false;
		}
	}

	$branches = db_fetch_assoc_prepared('SELECT id, graph_tree_id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND local_graph_id = 0
		AND host_id = 0',
		array($tree_id, $parent));

	if (cacti_sizeof($branches)) {
		foreach($branches as $b) {
			if (!is_tree_branch_empty($b['graph_tree_id'], $b['id'], $visited, $user_id)) {
				return false;
			}
		}
	}

	return true;
}

/**
 * Checks whether the current user may see an item of a tree, by the rules the tree navigation
 * uses to list it: the tree is allowed, a device is an allowed device and a branch holds
 * something the user may view. Used as part of Cacti's lib functionality.
 *
 * @param int $item_id The id of the tree item.
 *
 * @return bool True if the user may see the item, otherwise false.
 */
function is_tree_item_allowed($item_id) {
	$item = db_fetch_row_prepared('SELECT graph_tree_id, parent, host_id, site_id
		FROM graph_tree_items
		WHERE id = ?',
		array($item_id));

	if (!cacti_sizeof($item)) {
		return false;
	}

	/* without authentication the navigation lists every item, empty branches too */
	if (read_config_option('auth_method') == 0) {
		return true;
	}

	if (!is_tree_allowed($item['graph_tree_id'])) {
		return false;
	}

	if ($item['host_id'] > 0) {
		return is_device_allowed($item['host_id']);
	}

	/* a site is listed under any branch the user sees */
	if ($item['site_id'] > 0) {
		return $item['parent'] == 0 || !is_tree_branch_empty($item['graph_tree_id'], $item['parent']);
	}

	return !is_tree_branch_empty($item['graph_tree_id'], $item_id);
}

/**
 * Clears the session caches of the current user's permissions and of the settings derived from
 * them, so the next lookup reads them again. The theme and language are included because a
 * User Group can supply them. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function auth_clear_session_caches() {
	kill_session_var('sess_user_realms');
	kill_session_var('sess_user_config_array');
	kill_session_var('sess_config_array');
	kill_session_var('sess_auth_names');
	kill_session_var('sess_tree_perms');
	kill_session_var('sess_simple_perms');
	kill_session_var('sess_simple_template_perms');
	kill_session_var('selected_theme');
	kill_session_var('sess_user_language');
}

/**
 * Given a realm and a user, check their permissions if the admin changed a users settings, setup
 * the case to redirect by clearing session variables so that when an admin makes a change, the
 * user does not have to login again to receive them. Used as part of Cacti's lib functionality.
 *
 * @param int $realm The realm to check.
 * @param int|bool $check_user The either false or the user id to check.
 *
 * @return bool True if allowed, otherwise false.
 */
function is_realm_allowed($realm, $check_user = false) {
	global $config;

	/* list all realms that this user has access to */
	if (read_config_option('auth_method') != 0) {
		/* if we are only checking another users permission, don't check cache */
		if ($check_user === false) {
			/* user is not set, no permissions */
			if (!isset($_SESSION['sess_user_id'])) {
				return false;
			}

			/* check to see if the admin invalidated a permission */
			if (!is_user_perms_valid($_SESSION['sess_user_id'])) {
				if (db_table_exists('user_auth_cache')) {
					$enabled = db_fetch_cell_prepared('SELECT enabled
						FROM user_auth
						WHERE id = ?',
						array($_SESSION['sess_user_id']));

					$disabled = ($enabled == '' && get_guest_account() !== $_SESSION['sess_user_id']);

					if ($disabled || auth_session_revoked($_SESSION['sess_user_id'])) {
						db_execute_prepared('DELETE FROM user_auth_cache
							WHERE user_id = ?',
							array($_SESSION['sess_user_id']));

						kill_session_var('sess_user_id');
						auth_clear_session_caches();

						/* a page load is sent on, an AJAX call tells the page; only a disabled account is told why */
						if (!is_page_ajax()) {
							header('Location: ' . $config['url_path'] . ($disabled ? 'logout.php?action=disabled' : 'index.php'));
						} elseif ($disabled) {
							print '<span style="display:none;">cactiLoginSuspend</span>';
						} else {
							print '<span style="display:none;">cactiRedirect</span>';
						}

						exit;
					} else {
						auth_clear_session_caches();
					}

					/* a page load renders with the permissions read again below */
					if (is_page_ajax()) {
						print '<span style="display:none;">cactiRedirect</span>';
						exit;
					}
				} else {
					auth_clear_session_caches();
				}
			}

			/* if the permission is already valid, the session variable will be set */
			if (isset($_SESSION['sess_user_realms'][$realm])) {
				return $_SESSION['sess_user_realms'][$realm];
			}

			$user_id = $_SESSION['sess_user_id'];
		} else {
			$user_id = $check_user;
		}

		/**
		 * check the permissions from the table, should only happen once per login
		 * of after a permission change by the administrator.
		 */
		if (read_config_option('auth_method') != 0) {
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
					array($user_id, $realm, $realm, $user_id));
			} else {
				$user_realm = db_fetch_cell_prepared('SELECT realm_id
					FROM user_auth_realm
					WHERE user_id = ?
					AND realm_id = ?',
					array($user_id, $realm));
			}

			if (!empty($user_realm)) {
				if ($check_user === false) {
					$_SESSION['sess_user_realms'][$realm] = true;
				} else {
					return true;
				}
			} else {
				if ($check_user === false) {
					$_SESSION['sess_user_realms'][$realm] = false;
				} else {
					return false;
				}
			}
		} else {
			if ($check_user === false) {
				$_SESSION['sess_user_realms'][$realm] = true;
			} else {
				return true;
			}
		}
	} else {
		if ($check_user === false) {
			$_SESSION['sess_user_realms'][$realm] = true;
		} else {
			return true;
		}
	}

	return $_SESSION['sess_user_realms'][$realm];
}

/**
 * Get the permitted tree branch data available to the user. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $tree_id The tree id to check.
 * @param int $parent_id The branch id, 0 is the root of the tree.
 * @param bool $editing Tells the function that the user is editing.
 * @param int $user_id The user id to check for permissions. if 0 then check the current user.
 *
 * @return array An array of Tree branch items that a re allowed (graphs, devices).
 */
function get_allowed_tree_level($tree_id, $parent_id, $editing = false, $user_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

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
		array($tree_id, $parent_id));

	if (!$editing) {
		$i = 0;
		if (cacti_sizeof($items)) {
			foreach($items as $item) {
				if ($item['host_id'] > 0) {
					if (!is_device_allowed($item['host_id'], $user_id)) {
						unset($items[$i]);
					}
				} elseif($item['local_graph_id'] > 0) {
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
 * A function that gathers items and statistics of those items that are permitted on the tree
 * specified. Used as part of Cacti's lib functionality.
 *
 * @param int $tree_id The tree id to check.
 * @param int $parent The branch id, 0 is the root of the tree.
 * @param string $sql_where The Tree SQL where when searching for specific content.
 * @param string $sql_order The SQL Order clause to use for the sorting of items.
 * @param string|int $sql_limit The number of items to return, or "offset,count". If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 *
 * @return array An array of Tree branch items that a re allowed (graphs, devices).
 */
function get_allowed_tree_content($tree_id, $parent = 0, $sql_where = '', $sql_order = '', $sql_limit = '', &$total_rows = 0, $user_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	/* the limit counts the items the user may see, so it is applied after the permission checks */
	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = array_map('intval', explode(',', $sql_limit));
	} else {
		$sql_limit = array();
	}

	if (!is_numeric($tree_id)) {
		return array();
	}

	if (!is_numeric($parent)) {
		return array();
	}

	/* the order applies to the items of a branch; the trees keep their sequence.
	 * Only branch columns with an optional direction are accepted, anything
	 * else keeps the branch position order. */
	if ($sql_order != '') {
		$order_columns = array(
			'gti.position', 'gti.title', 'gti.id', 'gti.host_id', 'gti.site_id',
			'gti.local_graph_id', 'gti.host_grouping_type', 'title', 'hostname', 'sitename'
		);

		$order_terms = array();

		foreach (explode(',', $sql_order) as $term) {
			if (preg_match('/^\s*([a-z_.]+)(?:\s+(asc|desc))?\s*$/i', $term, $parts) !== 1 || !in_array($parts[1], $order_columns, true)) {
				$order_terms = array();

				break;
			}

			$order_terms[] = $parts[1] . (isset($parts[2]) ? ' ' . strtoupper($parts[2]) : '');
		}

		$sql_order = cacti_sizeof($order_terms) ? 'ORDER BY ' . implode(', ', $order_terms) : '';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE gti.local_graph_id=0
			AND gti.parent=$parent
			AND gti.graph_tree_id=$tree_id
			AND (" . $sql_where . ')';
	} else {
		$sql_where = "WHERE gti.local_graph_id=0
			AND gti.parent=$parent
			AND gti.graph_tree_id=$tree_id";
	}

	$tree_rows  = 0;
	$total_rows = 0;

	$trees = array_rekey(
		get_allowed_trees(false, false, '', '', '', $tree_rows, $user_id),
		'id', 'name'
	);

	/* fail closed when the user has no allowed trees or asks for a tree outside that set */
	if (!cacti_sizeof($trees)) {
		return array();
	}

	if ($tree_id > 0) {
		if (!isset($trees[(int) $tree_id])) {
			return array();
		}

		$sql_where .= " AND gt.enabled = 'on' AND gt.id IN (" . implode(', ', array_keys($trees)) . ')';

		$hierarchy = db_fetch_assoc("SELECT gti.graph_tree_id AS tree_id, gti.id, gti.title, gti.host_id, gti.site_id,
			gti.local_graph_id, gti.host_grouping_type, h.description AS hostname, s.name AS sitename
			FROM graph_tree_items AS gti
			INNER JOIN graph_tree AS gt
			ON gt.id = gti.graph_tree_id
			LEFT JOIN host AS h
			ON h.id = gti.host_id
			LEFT JOIN sites AS s
			ON gti.site_id=s.id
			$sql_where
			" . ($sql_order != '' ? $sql_order : 'ORDER BY gti.position'));
	} else {
		$hierarchy = db_fetch_assoc_prepared("SELECT gt.id AS tree_id, '0' AS id, gt.name AS title, '0' AS host_id, '0' AS site_id,
			'0' AS local_graph_id, '1' AS host_grouping_type, '' AS hostname, '' AS sitename
			FROM graph_tree AS gt
			WHERE enabled='on'
			AND gt.id IN (" . implode(', ', array_fill(0, cacti_sizeof($trees), '?')) . ")
			ORDER BY gt.sequence",
			array_keys($trees));
	}

	if (read_config_option('auth_method') != 0) {
		$new_hierarchy = array();
		if (cacti_sizeof($hierarchy)) {
			foreach($hierarchy as $h) {
				if ($h['host_id'] > 0) {
					if (is_device_allowed($h['host_id'], $user_id)) {
						$new_hierarchy[] = $h;
					}
				} elseif ($h['id'] == 0) {
					$visited = array();

					if (!is_tree_branch_empty($h['tree_id'], $h['id'], $visited, $user_id)) {
						if (is_tree_allowed($h['tree_id'], $user_id)) {
							$new_hierarchy[] = $h;
						}
					}
				} elseif ($h['site_id'] > 0) {
					$new_hierarchy[] = $h;
				} else {
					$visited = array();

					if (!is_tree_branch_empty($h['tree_id'], $h['id'], $visited, $user_id)) {
						$new_hierarchy[] = $h;
					}
				}
			}
		}

		$hierarchy = $new_hierarchy;
	}

	$total_rows = cacti_sizeof($hierarchy);

	if (cacti_sizeof($sql_limit) > 1) {
		$hierarchy = array_slice($hierarchy, $sql_limit[0], $sql_limit[1]);
	} elseif (cacti_sizeof($sql_limit)) {
		$hierarchy = array_slice($hierarchy, 0, $sql_limit[0]);
	}

	return $hierarchy;
}

/**
 * Searches both the users and the users groups and returns a policy array to be used for
 * determining object permissions.
 *
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 *
 * @return array An array of policy objects comprising the users permissions.
 */
function get_policies($user_id) {
	/* get policies for all user groups */
	$policies = db_fetch_assoc_prepared("SELECT uag.id, 'group' AS type, uag.name,
		uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates, uag.policy_trees
		FROM user_auth_group AS uag
		INNER JOIN user_auth_group_members AS uagm
		ON uag.id = uagm.group_id
		WHERE uag.enabled = 'on'
		AND uagm.user_id = ?",
		array($user_id));

	/* get policies for the user */
	$policies[] = db_fetch_row_prepared("SELECT id, 'user' AS type, 'user' AS name,
		policy_graphs, policy_hosts, policy_graph_templates, policy_trees
		FROM user_auth
		WHERE id = ?",
		array($user_id));

	return $policies;
}

/**
 * Returns the graphs that are permitted at the branch/leaf id specified. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $tree_id The tree id to check.
 * @param int $leaf_id The branch id, 0 is the root of the tree.
 * @param string $sql_where The Tree SQL where when searching for specific content.
 * @param string $sql_order The SQL Order clause to use for the sorting of items.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 *
 * @return array Of tree header graphs to display.
 */
function get_allowed_tree_header_graphs($tree_id, $leaf_id = 0, $sql_where = '', $sql_order = 'gti.position', $sql_limit = '', &$total_rows = 0, $user_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	if (!is_numeric($tree_id)) {
		return array();
	}

	if (!is_numeric($leaf_id)) {
		return array();
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id === 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return array();
		}
	}

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($sql_where != '') {
		$sql_where = " AND ($sql_where)";
	}

	$sql_where = "WHERE (gti.graph_tree_id=$tree_id AND gti.parent=$leaf_id)" . $sql_where;

	if (read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	$graph_auth_method = read_config_option('graph_auth_method');

	/* get policies for all groups and user */
	$policies = get_policies($user_id);

	if ($auth_method != 0) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	$graphs = db_fetch_assoc("SELECT gti.id, gti.title, gtg.local_graph_id, h.description,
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
		$sql_limit");

	$sql = "SELECT COUNT(*)
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id=gtg.local_graph_id
		INNER JOIN graph_tree_items AS gti
		ON gti.local_graph_id=gl.id
		LEFT JOIN graph_templates AS gt
		ON gt.id=gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id=gl.host_id
		$sql_where";

	$total_rows = get_total_row_data($user_id, $sql, array(), 'graph');

	return $graphs;
}

/**
 * Returns the graphs that are permitted by the user. Used for table displays where users will
 * view the graphs that they are permitted to access.
 *
 * @param string $sql_where The SQL where when searching for specific content.
 * @param string $sql_order The SQL Order clause to use for the sorting of graphs.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 * @param int $graph_id If just searching for if a single graph is permitted, the id of that graph.
 * @param bool $hide_disabled False to include the graphs of disabled devices even when the
 *   user hides disabled devices.
 *
 * @return array Of allowed graphs.
 */
function get_allowed_graphs($sql_where = '', $sql_order = 'gtg.title_cache', $sql_limit = '', &$total_rows = 0, $user_id = 0, $graph_id = 0, $hide_disabled = true) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id === 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return array();
		}
	}

	if ($sql_limit != '') {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($graph_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : ' ') . " gl.id = " . (int) $graph_id;
	}

	if ($hide_disabled && read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) AND $sql_where";
	} else {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL)";
	}

	/* see if permissions are simple */
	$simple_perms = get_simple_graph_perms($user_id);

	/* in case we need to review get the graph_auth_method */
	$graph_auth_method = read_config_option('graph_auth_method');

	/* get policies for all groups and user */
	$policies = get_policies($user_id);

	if (!$simple_perms && $auth_method != 0) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	$graphs = db_fetch_assoc("SELECT gtg.local_graph_id, h.description, gt.name AS template_name,
		gtg.title_cache, gtg.width, gtg.height, gl.snmp_index, gl.snmp_query_id, gl.host_id, h.disabled,
		IF(gl.graph_template_id=0, 0, IF(gl.snmp_query_id=0, 2, 1)) AS graph_source
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id=gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id=gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id=gl.host_id
		$sql_where
		$sql_order
		$sql_limit");

	$sql = "SELECT COUNT(*)
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id=gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id=gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id=gl.host_id
		$sql_where";

	if ($graph_id == 0) {
		$total_rows = get_total_row_data($user_id, $sql, array(), 'graph');
	} else {
		$total_rows = db_fetch_cell($sql);
	}

	return $graphs;
}

/**
 * Returns the aggregate graphs that are permitted by the user. Used for table displays where
 * users will view the graphs that they are permitted to access.
 *
 * @param string $sql_where The SQL where when searching for specific content.
 * @param string $sql_order The SQL Order clause to use for the sorting of graphs.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 * @param int $graph_id If just searching for if a single graph is permitted, the id of that graph.
 *
 * @return array Of allowed graphs.
 */
function get_allowed_aggregate_graphs($sql_where = '', $sql_order = 'gtg.title_cache', $sql_limit = '', &$total_rows = 0, $user_id = 0, $graph_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id === 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return array();
		}
	}

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($graph_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : ' ') . " gl.id = " . (int) $graph_id;
	}

	if (read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) AND $sql_where";
	} else {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL)";
	}

	/* see if permissions are simple */
	$simple_perms = get_simple_graph_perms($user_id);

	/* in case we need to review get the graph_auth_method */
	$graph_auth_method = read_config_option('graph_auth_method');

	/* get policies for all groups and user */
	$policies = get_policies($user_id);

	if (!$simple_perms && $auth_method != 0) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	$graphs = db_fetch_assoc("SELECT gtg.local_graph_id, '' AS description, gt.name AS template_name,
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
		$sql_limit");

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

	$total_rows = get_total_row_data($user_id, $sql, array(), 'aggregate_graph');

	return $graphs;
}

/**
 * Returns a boolean true or false if the user was never restricted: the user, or one of the
 * user's enabled groups, has a Graph, Tree, Device and Graph Template policy of Allow with no
 * exceptions of those types. Policies combine as get_policies() and get_policy_where() combine
 * them, so one such policy grants every object under every graph permission method, and callers
 * may skip get_policy_where().
 *
 * @param int $user_id The user id to check for permissions for.
 *
 * @return bool True if fully simple permissions are in place, otherwise false.
 */
function get_fully_simple_perms($user_id) {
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
		array($user_id));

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
		array($user_id));

	return $group_simple > 0;
}

/**
 * Returns a boolean true or false if the user has full access to all devices in the system. This
 * function is used to shortcut complex queries that may take multiple seconds to return an
 * answer.
 *
 * @param int $user The user id to check for permissions for.
 *
 * @return bool True if simple permissions are in place, otherwise false.
 */
function get_simple_device_perms($user) {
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
		array($user));

	$perm_count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM user_auth_perms
		WHERE user_id = ?
		AND type = 3',
		array($user));

	if ($policy_hosts == 1 && $perm_count == 0) {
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
			array($user));

		if (cacti_sizeof($policies)) {
			foreach($policies as $p) {
				if ($p['policy_hosts'] == 1 && $p['exceptions'] == 0) {
					return true;
				}
			}
		}

		return false;
	}
}

/**
 * Returns a boolean true or false if the user has full access to all graphs in the system. This
 * function is used to shortcut complex queries that may take multiple seconds to return an
 * answer.
 *
 * @param int $user_id The user id to check for permissions for.
 *
 * @return bool True if simple permissions are in place, otherwise false.
 */
function get_simple_graph_perms($user_id) {
	// cache per user, as a caller may ask about a user other than the session user
	if (!isset($_SESSION['sess_simple_perms']) || !is_array($_SESSION['sess_simple_perms'])) {
		$_SESSION['sess_simple_perms'] = array();
	} elseif (isset($_SESSION['sess_simple_perms'][$user_id])) {
		return (bool) $_SESSION['sess_simple_perms'][$user_id];
	}

	$policy_graphs = db_fetch_cell_prepared('SELECT policy_graphs
		FROM user_auth
		WHERE id = ?',
		array($user_id));

	$perm_count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM user_auth_perms
		WHERE user_id = ?
		AND type = 1',
		array($user_id));

	if ($policy_graphs == 1 && $perm_count == 0) {
		$_SESSION['sess_simple_perms'][$user_id] = true;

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
			array($user_id));

		if (cacti_sizeof($policies)) {
			foreach($policies as $p) {
				if ($p['policy_graphs'] == 1 && $p['exceptions'] == 0) {
					$_SESSION['sess_simple_perms'][$user_id] = true;

					return true;
				}
			}
		}

		$_SESSION['sess_simple_perms'][$user_id] = false;

		return false;
	}
}

/**
 * Returns a boolean true or false if the user has full access to all graphs templates in the
 * system. This function is used to shortcut complex queries that may take multiple seconds to
 * return an answer.
 *
 * @param int $user_id The user id to check for permissions for.
 *
 * @return bool True if simple permissions are in place, otherwise false.
 */
function get_simple_graph_template_perms($user_id) {
	// cache per user, as a caller may ask about a user other than the session user
	if (!isset($_SESSION['sess_simple_template_perms']) || !is_array($_SESSION['sess_simple_template_perms'])) {
		$_SESSION['sess_simple_template_perms'] = array();
	} elseif (isset($_SESSION['sess_simple_template_perms'][$user_id])) {
		return (bool) $_SESSION['sess_simple_template_perms'][$user_id];
	}

	$policy_graph_templates = db_fetch_cell_prepared('SELECT policy_graph_templates
		FROM user_auth
		WHERE id = ?',
		array($user_id));

	$perm_count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM user_auth_perms
		WHERE user_id = ?
		AND type = 4',
		array($user_id));

	if ($policy_graph_templates == 1 && $perm_count == 0) {
		$_SESSION['sess_simple_template_perms'][$user_id] = true;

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
			array($user_id));

		if (cacti_sizeof($policies)) {
			foreach($policies as $p) {
				if ($p['policy_graph_templates'] == 1 && $p['exceptions'] == 0) {
					$_SESSION['sess_simple_template_perms'][$user_id] = true;

					return true;
				}
			}
		}

		$_SESSION['sess_simple_template_perms'][$user_id] = false;

		return false;
	}
}

/**
 * Returns the list of Graph Templates that the user is allowed To access. This function is
 * generally intended for both listbox and table displays. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $sql_where The SQL where when searching for specific content.
 * @param string $sql_order The SQL Order clause to use for the sorting of graphs.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 * @param int $graph_template_id If just searching for if a single graph template is permitted,
 *   the id of that graph template.
 *
 * @return array An array of permitted Graph Templates.
 */
function get_allowed_graph_templates($sql_where = '', $sql_order = 'gt.name', $sql_limit = '', &$total_rows = 0, $user_id = 0, $graph_template_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($user_id === 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return array();
		}
	}

	// For timing
	$start = microtime(true);

	$init_rows = $total_rows;

	$templates = array();

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($graph_template_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : ' ') . "(gl.graph_template_id = $graph_template_id)";
	}

	$sql_where = 'WHERE ' . ($sql_where != '' ? $sql_where . ' AND ':' ') . '(gt.id IS NOT NULL) ';

	/* see if permissions are simple */
	$simple_perms = get_simple_graph_perms($user_id);

	/* in case we need to review get the graph_auth_method */
	$graph_auth_method = read_config_option('graph_auth_method');

	/* get policies for all groups and user */
	$policies = get_policies($user_id);

	/* short circuit if we don't have a user */
	if ($auth_method > 0 && $user_id === 0) {
		return array();
	}

	if (!$simple_perms && $auth_method != 0) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	if ($total_rows != -2) {
		$templates = db_fetch_assoc("SELECT gt.id, gt.name, COUNT(*) AS graphs
			FROM graph_local AS gl
			LEFT JOIN graph_templates AS gt
			ON gt.id = gl.graph_template_id
			LEFT JOIN host AS h
			ON h.id = gl.host_id
			$sql_where
			GROUP BY gl.graph_template_id
			$sql_order
			$sql_limit");
	}

	if ($total_rows >= 0 || $total_rows == -2) {
		$sql = "SELECT COUNT(DISTINCT gl.graph_template_id) AS id
			FROM graph_local AS gl
			LEFT JOIN graph_templates AS gt
			ON gt.id = gl.graph_template_id
			LEFT JOIN host AS h
			ON h.id = gl.host_id
			$sql_where";

		if ($graph_template_id == 0) {
			$total_rows = get_total_row_data($user_id, $sql, array(), 'graph');
		} else {
			$total_rows = db_fetch_cell($sql);
		}
	}

	// For timing
	$end = microtime(true);

	cacti_log(sprintf('The Get Templates total time was %4.2f', $end - $start), false, 'AUTH', POLLER_VERBOSITY_DEBUG);

	if ($templates === false) {
		$templates = array();
	}

	return $templates;
}

/**
 * Parse the policies in order to visually display user permissions. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $policies The list of user and group policies. Will be reversed to show user
 *   permissions first.
 *
 * @return array Containing both $sql_select and $sql_join.
 */
function get_policy_join_select($policies) {
	$sql_join   = '';
	$sql_select = '';

	$i = 1;
	$j = 1;
	foreach($policies as $p) {
		$sql_join   .= "LEFT JOIN (SELECT * FROM user_auth_" . ($p['type'] == 'user' ? '' : 'group_') . "perms WHERE " . $p['type'] . '_id = ' . $p['id'] . ") AS uap$j ON (gl.id = uap$j.item_id AND uap$j.type = 1) ";
		$sql_select .= ($sql_select != '' ? ', ' : '') . "uap$j." . $p['type'] . "_id AS graph$i";
		$j++;

		$sql_join   .= 'LEFT JOIN (SELECT * FROM user_auth_' . ($p['type'] == 'user' ? '' : 'group_') . "perms WHERE " . $p['type'] . '_id = ' . $p['id'] . ") AS uap$j ON (gl.host_id = uap$j.item_id AND uap$j.type = 3) ";
		$sql_select .= ($sql_select != '' ? ', ' : '') . "uap$j." . $p['type'] . "_id AS device$i";
		$j++;

		$sql_join   .= 'LEFT JOIN (SELECT * FROM user_auth_' . ($p['type'] == 'user' ? '' : 'group_') . "perms WHERE " . $p['type'] . '_id = ' . $p['id'] . ") AS uap$j ON (gl.graph_template_id = uap$j.item_id AND uap$j.type = 4) ";
		$sql_select .= ($sql_select != '' ? ', ' : '') . "uap$j." . $p['type'] . "_id AS template$i";
		$j++;

		$i++;
	}

	/* callers append the select after a comma, so a disabled group, which has no policy, still needs a column */
	if ($sql_select == '') {
		$sql_select = 'NULL AS graph1';
	}

	return array('sql_select' => $sql_select, 'sql_join' => $sql_join);
}

/**
 * Parse the policies in order to downselect matching graphs without the use of the SQL Having
 * clause which is very inefficient. Used as part of Cacti's lib functionality.
 *
 * @param int $graph_auth_method The graph auth method: permissive, restrictive, device,
 *   graph_template.
 * @param array $policies The list of user and group policies. Will be reversed to.
 * @param string $sql_where The SQL where filter provided by the calling function.
 *
 * @return string Updated sql_where value.
 */
function get_policy_where($graph_auth_method, $policies, $sql_where) {
	/* without a policy nothing grants access, and the clauses below would be empty */
	if (!cacti_sizeof($policies)) {
		return $sql_where . ($sql_where != '' ? ' AND ' : 'WHERE ') . '1 = 0';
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

		$sql_where .= ($sql_where != '' ? ' AND (':'WHERE (');

		foreach($policies as $index => $p) {
			$sql_where .= ($index > 0 ? ' OR (':'(');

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

		$sql_where .= ($sql_where != '' ? ' AND (':'WHERE (');

		foreach($policies as $index => $p) {
			$sql_where .= ($index == 0 ? '((':' OR ((');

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

		$sql_where .= ($sql_where != '' ? ' AND (':'WHERE (');

		foreach($policies as $index => $p) {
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

		$sql_where .= ($sql_where != '' ? ' AND (':'WHERE (');

		foreach($policies as $index => $p) {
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
 * Get the effective permission string for the graph in question. The logic for this is somewhat
 * complex, but understandable. First, the $graph object will include three columns generally
 * graphX, deviceX, and templateX for each of the user or groups in the collection. The way we
 * assign a restrictive or permissive value is based upon the graph permission setting in Cacti,
 * but also whether or not the default access for the object type is either 'Allow' or 'Deny'. -
 * If the 'default access' for the object type is 'Deny', then a numeric value in userX means the
 * user has permission to an object. - If the default access for the object is 'Allow', then a
 * numeric value in userX means that the object is blocked. Again, each of the graphX, deviceX,
 * and templateX will always come in three's. They equate to: - graphX - The user does or does not
 * have permission to the Graph at the Graph Level - deviceX - The user does or does not have
 * permission to the Graph at the Device Level - templateX - The user does or does not have
 * permission to the Graph at the Graph Template Level Then, the effective permission are
 * calculated by the Graph Permission Model in Cacti. They are - Permissive - If the user has
 * access to the Graph, the Device, or Graph Template, then the user will have access to the
 * Graph. - Restrictive - If the user has access to the Graph, or both the Device and Graph
 * Template, then the user will have access to the Graph - Device - If the user has access to the
 * Graph, or the Device, then the user will have access to the Graph - Graph Template - If the
 * user has access to the Graph, or the Graph Template, then the user will have access to the
 * Graph. This function will apply this logic, and then respond to the user a 'Granted' or
 * 'Restricted' column value, and a Tooltip, that shows how the permissions were evaluated. In
 * other words why was the user either permitted to or denied access to the Graph. Used as part of
 * Cacti's lib functionality.
 *
 * @param mixed &$graph The graph data.
 * @param mixed &$policies The policies to evaluate.
 *
 * @return string The permission string.
 */
function get_permission_string(&$graph, &$policies, $user_id = false) {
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

	if ($graph['disabled'] == 'on') {
		if ($user_id === false) {
			$user_id = get_request_var('user_id');
		}

		if (read_user_setting('hide_disabled', false, false, $user_id)) {
			$drejectStr .= __esc('Device:(Hide Disabled)');
		}
	}

	// Policies:
	// 1 - Default Allow All - Numeric means blocked
	// 2 - Default Deny All  - Numeric means allowed

	$i = 1;
	foreach($policies as $p) {
		$allowed  = 0;
		$rejected = 0;

		// Perform the Graph Check first
		// If a user has access at the Graph Access, they always get Access
		if ($p['policy_graphs'] == 1) {
			// Default is to allow
			if (empty($graph["graph$i"])) {
				// Allow the access at the level
				$grantStr .= ($grantStr != '' ? ', ':'') . __esc('Graph:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
			} else {
				$rejectStr .= ($rejectStr != '' ? ', ':'') . __esc('Graph:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
				$rejected++;
			}
		} else {
			// Default is to Deny
			if (!empty($graph["graph$i"])) {
				$grantStr .= ($grantStr != '' ? ', ':'') . __esc('Graph:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
			} else {
				$rejectStr .= ($rejectStr != '' ? ', ':'') . __esc('Graph:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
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
						$grantStr .= ($grantStr != '' ? ', ':'') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					} else {
						$rejected++;
					}
				} else {
					if (!empty($graph["device$i"])) {
						$grantStr = $grantStr . ($grantStr != '' ? ', ':'') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					} else {
						$rejected++;
					}
				}

				if ($p['policy_graph_templates'] == 1) {
					if (empty($graph["template$i"])) {
						$grantStr .= ($grantStr != '' ? ', ':'') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					} else {
						$rejected++;
					}
				} else {
					if (!empty($graph["template$i"])) {
						$grantStr .= ($grantStr != '' ? ', ':'') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					} else {
						$rejected++;
					}
				}

				if ($rejected == 3) {
					$rejectStr .= ($rejectStr != '' ? ', ':'') . __esc('Graph+Device+Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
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
					$grantStr = $grantStr . ($grantStr != '' ? ', ':'') . __esc('Device+Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
				} else {
					$rejectStr = $rejectStr . ($rejectStr != '' ? ', ':'') . __esc('Device+Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
				}

				break;
			case 3: // Device
				if ($p['policy_hosts'] == 1) {
					if (empty($graph["device$i"])) {
						$grantStr = $grantStr . ($grantStr != '' ? ', ':'') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					} else {
						$rejectStr = $rejectStr . ($rejectStr != '' ? ', ':'') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					}
				} else {
					if (!empty($graph["device$i"])) {
						$grantStr = $grantStr . ($grantStr != '' ? ', ':'') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					} else {
						$rejectStr = $rejectStr . ($rejectStr != '' ? ', ':'') . __esc('Device:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					}
				}

				break;
			case 4: // Graph Template
				if ($p['policy_graph_templates'] == 1) {
					if (empty($graph["template$i"])) {
						$grantStr = $grantStr . ($grantStr != '' ? ', ':'') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					} else {
						$rejectStr = $rejectStr . ($rejectStr != '' ? ', ':'') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					}
				} else {
					if (!empty($graph["template$i"])) {
						$grantStr = $grantStr . ($grantStr != '' ? ', ':'') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					} else {
						$rejectStr = $rejectStr . ($rejectStr != '' ? ', ':'') . __esc('Template:(%s%s)', ucfirst($p['type']), ($p['type'] != 'user' ? '/' . $p['name']:''));
					}
				}

				break;
		}

		$i++;
	}

	$permStr = '';

	if ($drejectStr != '') {
		$reasonStr .= ($reasonStr != '' ? ', ':'') . __esc('Restricted By: ') . $drejectStr;
	}

	if ($grantStr != '') {
		$reasonStr .= ($reasonStr != '' ? ', ':'') . __esc('Granted By: ') . trim($grantStr, ',');

		if ($rejectStr != '') {
			$reasonStr .= ', ' . __esc('Restricted By: ') . trim($rejectStr, ',');
		}

		if ($drejectStr == '') {
			$permStr = "<span data-tooltip='" . trim($reasonStr) . "' class='accessGranted'>" . __('Granted') . '</span>';
		} else {
			$permStr = "<span data-tooltip='" . trim($reasonStr) . "' class='accessRestricted'>" . __('Restricted') . '</span>';
		}
	} elseif ($rejectStr != '') {
		$reasonStr .= ($reasonStr != '' ? ', ':'') . __esc('Restricted By: ') . trim($rejectStr, ',');

		$permStr   = "<span data-tooltip='" . $reasonStr . "' class='accessRestricted'>" . __('Restricted') . '</span>';
	} else {
		$permStr = __('Unknown');
	}

	return $permStr;
}

/**
 * Returns the list of Trees that the user is allowed To access. This function is generally
 * intended for both listbox and table displays as well as to build out the tree for a user. Used
 * as part of Cacti's lib functionality.
 *
 * @param bool $edit Is the Tree in Edit mode or not.
 * @param bool $return_sql Return either the SQL used to get the values or the values.
 * @param string $sql_where The SQL Order clause to use for the sorting of graphs.
 * @param int $sql_order The limit on items to return. If empty or -1, return all items.
 * @param int $sql_limit The number of rows found, to be returned to the caller.
 * @param mixed &$total_rows If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 * @param int $user_id If just searching for if a single graph template is permitted, the id of
 *   that graph template.
 *
 * @return string|array An array of permitted Trees or the SQL to gather them.
 */
function get_allowed_trees($edit = false, $return_sql = false, $sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method != 0) {
		if ($user_id === 0) {
			if (isset($_SESSION['sess_user_id'])) {
				$user_id = $_SESSION['sess_user_id'];
			} else {
				return array();
			}
		}

		/* get policies for all groups and user */
		$policies = db_fetch_assoc_prepared("SELECT uag.id, 'group' AS type, policy_trees FROM user_auth_group AS uag
			INNER JOIN user_auth_group_members AS uagm
			ON uag.id = uagm.group_id
			WHERE uag.enabled = 'on'
			AND uagm.user_id = ?",
			array($user_id));

		$policies[] = db_fetch_row_prepared("SELECT id, 'user' as type, policy_trees FROM user_auth WHERE id = ?", array($user_id));

		$i          = 0;
		$sql_join   = '';
		$sql_where1 = '';

		foreach($policies as $policy) {
			if ($policy['policy_trees'] == '1') {
				$sql_where1 .= ($sql_where1 != '' ? ' OR':'') . " uap$i." . $policy['type'] . "_id IS NULL";
			} elseif ($policy['policy_trees'] == '2') {
				$sql_where1 .= ($sql_where1 != '' ? ' OR':'') . " uap$i." . $policy['type'] . "_id IS NOT NULL";
			}

			$sql_join .= 'LEFT JOIN user_auth_' . ($policy['type'] == 'group' ? 'group_':'') . "perms AS uap$i
				ON (gt.id=uap$i.item_id AND uap$i.type=2 AND uap$i." . $policy['type'] . '_id=' . $policy['id'] . ') ';

			$i++;
		}

		if ($sql_where != '') {
			$sql_where = 'WHERE ' . ($edit == false ? '(gt.enabled="on") AND ':'') . '(' . $sql_where . ') AND (' . $sql_where1 . ')';
		} else {
			$sql_where = 'WHERE ' . ($edit == false ? '(gt.enabled="on") AND ':'') . '(gt.enabled="on") AND (' . $sql_where1 . ')';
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
			$trees = db_fetch_assoc($sql);

			$sql = "SELECT COUNT(gt.id)
				FROM graph_tree AS gt
				$sql_join
				$sql_where";

			$total_rows = get_total_row_data($user_id, $sql, array(), 'tree');
		}
	} else {
		if ($sql_where != '') {
			$sql_where = "WHERE enabled='on' AND ($sql_where)";
		} else {
			$sql_where = "WHERE enabled='on'";
		}

		if ($return_sql) {
			return "SELECT id, name FROM graph_tree $sql_where $sql_order";
		} else {
			$trees = db_fetch_assoc("SELECT id, name FROM graph_tree AS gt $sql_where $sql_order");

			$sql = "SELECT COUNT(*) FROM graph_tree AS gt $sql_where";

			$total_rows = get_total_row_data($user_id, $sql, array(), 'tree');
		}
	}

	return $trees;
}

/**
 * Finds the tree branches that hold something a user may view, at any depth. A
 * branch is judged as in is_tree_branch_empty(), but the permissions of all the
 * Graphs, Devices and Sites are read together and for the given user.
 *
 * @param array $tree_ids The ids of the trees to look at.
 * @param int   $user_id  The user.
 *
 * @return array The ids of the branches, as keys.
 */
function get_filled_tree_branches($tree_ids, $user_id) {
	$items = array();

	foreach (array_chunk($tree_ids, 1000) as $chunk) {
		$rows = db_fetch_assoc_prepared('SELECT id, parent, local_graph_id, host_id, site_id
			FROM graph_tree_items
			WHERE graph_tree_id IN (' . implode(',', array_fill(0, cacti_sizeof($chunk), '?')) . ')',
			$chunk);

		$items = array_merge($items, is_array($rows) ? $rows : array());
	}

	$parents = array();
	$graphs  = array();
	$hosts   = array();
	$sites   = array();

	foreach ($items as $item) {
		$parents[(int) $item['id']] = (int) $item['parent'];

		if ($item['local_graph_id'] > 0) {
			$graphs[(int) $item['local_graph_id']] = false;
		} elseif ($item['host_id'] > 0) {
			$hosts[(int) $item['host_id']] = false;
		} elseif ($item['site_id'] > 0) {
			$sites[(int) $item['site_id']] = false;
		}
	}

	if (get_simple_graph_perms($user_id)) {
		$graphs = array_fill_keys(array_keys($graphs), true);
	} else {
		foreach (array_chunk(array_keys($graphs), 1000) as $chunk) {
			$total_rows = -1;

			foreach (get_allowed_graphs('gl.id IN(' . implode(',', $chunk) . ')', '', '', $total_rows, $user_id) as $graph) {
				$graphs[(int) $graph['local_graph_id']] = true;
			}
		}
	}

	foreach (array_chunk(array_keys($hosts), 1000) as $chunk) {
		$total_rows = -1;

		foreach (get_allowed_devices('h.id IN(' . implode(',', $chunk) . ')', '', '', $total_rows, $user_id) as $host) {
			$hosts[(int) $host['id']] = true;
		}
	}

	foreach (array_chunk(array_keys($sites), 1000) as $chunk) {
		$total_rows = -1;

		foreach (get_allowed_devices('h.site_id IN(' . implode(',', $chunk) . ')', '', '', $total_rows, $user_id) as $host) {
			$sites[(int) $host['site_id']] = true;
		}
	}

	$filled = array();

	foreach ($items as $item) {
		if ($item['local_graph_id'] > 0) {
			$allowed = $graphs[(int) $item['local_graph_id']];
		} elseif ($item['host_id'] > 0) {
			$allowed = $hosts[(int) $item['host_id']];
		} else {
			$allowed = $item['site_id'] > 0 && $sites[(int) $item['site_id']];
		}

		// every branch above it is filled too; a marked branch ends the walk, also in a parent cycle
		$branch = (int) $item['parent'];

		while ($allowed && $branch != 0 && !isset($filled[$branch])) {
			$filled[$branch] = true;
			$branch          = $parents[$branch] ?? 0;
		}
	}

	return $filled;
}

/**
 * Returns the list of Tree branches that the user is allowed To access. This function is
 * generally intended for both listbox and table displays as well as to build out the tree for a
 * user. Used as part of Cacti's lib functionality.
 *
 * @param bool $sql_where Is the Tree in Edit mode or not.
 * @param string $sql_order The SQL Where used to get the values or the values.
 * @param string $sql_limit The SQL Order clause to use for the sorting of branches.
 * @param mixed &$total_rows The limit on items to return. If empty or -1, return all items.
 * @param int $user_id The number of rows found, to be returned to the caller.
 *
 * @return array An array of permitted Tree branches.
 */
function get_allowed_branches($sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	// suppress total rows
	$total_rows = -1;

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id === 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return array();
		}
	}

	$tree_rows = -1;
	$trees     = get_allowed_trees(false, false, '', '', '', $tree_rows, $user_id);

	/* fail closed when the user has no allowed trees */
	if (!cacti_sizeof($trees)) {
		$total_rows = 0;

		return array();
	}

	$simple_perms = get_simple_device_perms($user_id);

	/* get policies for all groups and user */
	$policies = get_policies($user_id);

	$sql_hosts_where = '';

	if (!$simple_perms) {
		$host_rows = -1;
		$hosts     = get_allowed_devices('', 'description', '', $host_rows, $user_id);
		$hosts     = cacti_sizeof($hosts) ? array_rekey($hosts, 'id', 'description') : array();

		$tree_hosts = db_fetch_assoc("SELECT DISTINCT h.id, h.description
			FROM graph_tree_items AS gti
			INNER JOIN graph_tree AS gt
			ON gti.graph_tree_id = gt.id
			INNER JOIN host AS h
			ON gti.host_id = h.id
			WHERE gti.host_id > 0" .
			($sql_where != '' ? " AND ($sql_where)" : ''), false);

		$tree_hosts = cacti_sizeof($tree_hosts) ? array_rekey($tree_hosts, 'id', 'description') : array();
		$hosts      = array_intersect_key($hosts, $tree_hosts);

		/* no permitted devices on any tree means no device branches */
		$sql_hosts_where = cacti_sizeof($hosts) > 0
			? 'AND h.id IN (' . implode(',', array_keys($hosts)) . ')'
			: 'AND 1 = 0';
	}

	if ($auth_method != 0) {
		// as in the tree view, offer a restricted user only the branches that hold something to view, and the sites in them
		$sql_filled = '';

		if (!$simple_perms || !get_simple_graph_perms($user_id)) {
			$tree_ids = array_column($trees, 'id');

			if ($sql_where != '') {
				// the condition can limit the trees, and only those need to be read
				$rows = db_fetch_assoc("SELECT DISTINCT gt.id
					FROM graph_tree AS gt
					INNER JOIN graph_tree_items AS gti
					ON gti.graph_tree_id = gt.id
					LEFT JOIN host AS h
					ON h.id = gti.host_id
					WHERE $sql_where");

				$tree_ids = array_values(array_intersect($tree_ids, is_array($rows) ? array_column($rows, 'id') : array()));
			}

			$filled     = implode(',', array_merge(array(0), array_keys(get_filled_tree_branches($tree_ids, $user_id))));
			$sql_filled = "AND IF(gti.site_id > 0, gti.parent, gti.id) IN ($filled)";
		}

		$i          = 0;
		$sql_join   = '';
		$sql_where1 = '';

		foreach($policies as $policy) {
			if ($policy['policy_trees'] == '1') {
				$sql_where1 .= ($sql_where1 != '' ? ' OR':'') . " uap$i." . $policy['type'] . "_id IS NULL";
			} elseif ($policy['policy_trees'] == '2') {
				$sql_where1 .= ($sql_where1 != '' ? ' OR':'') . " uap$i." . $policy['type'] . "_id IS NOT NULL";
			}

			$sql_join .= 'LEFT JOIN user_auth_' . ($policy['type'] == 'group' ? 'group_':'') . "perms AS uap$i
				ON (gt.id=uap$i.item_id AND uap$i.type=2 AND uap$i." . $policy['type'] . '_id=' . $policy['id'] . ') ';

			$i++;
		}

		if ($sql_where != '') {
			$sql_where = 'WHERE gt.enabled="on" AND (' . $sql_where . ')' . ($sql_where1 != '' ? ' AND (' . $sql_where1 . ')':'');
		} elseif ($sql_where1 != '') {
			$sql_where = 'WHERE gt.enabled="on" AND (' . $sql_where1 . ')';
		}

		$sql = "(SELECT gti.id, CONCAT('". __('Branch:') . " ', gti.title) AS name
			FROM graph_tree AS gt
			INNER JOIN graph_tree_items AS gti
			ON gti.graph_tree_id = gt.id
			AND gti.host_id = 0
			AND gti.local_graph_id=0
			$sql_filled
			$sql_join
			$sql_where
			) UNION (
			SELECT gti.id, CONCAT('" . __('Device:') . " ', h.description) AS name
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

		$branches = db_fetch_assoc($sql);

		$sql = 'SELECT COUNT(*) FROM (' . $sql . ') AS rower';

		$total_rows = get_total_row_data($user_id, $sql, array(), 'branch');
	} else {
		/* no permissions to apply, but skip disabled and deleted devices */
		$sql_where = "WHERE gt.enabled = 'on'" . ($sql_where != '' ? " AND ($sql_where)" : '');

		$sql = "(
			SELECT gti.id, CONCAT('". __('Branch:') . " ', gti.title) AS name
			FROM graph_tree AS gt
			INNER JOIN graph_tree_items AS gti
			ON gti.graph_tree_id = gt.id
			AND gti.host_id=0
			AND gti.local_graph_id=0
			$sql_where
			) UNION (
			SELECT gti.id, CONCAT('" . __('Device:') . " ', h.description) AS name
			FROM graph_tree AS gt
			INNER JOIN graph_tree_items AS gti
			ON gti.graph_tree_id = gt.id
			INNER JOIN host AS h
			ON h.id=gti.host_id
			AND h.disabled = ''
			AND h.deleted = ''
			$sql_where
			)
			$sql_order
			$sql_limit";

		$branches = db_fetch_assoc($sql);

		$sql = 'SELECT COUNT(*) FROM (' . $sql . ') AS rower';

		$total_rows = get_total_row_data($user_id, $sql, array(), 'branch');
	}

	return $branches;
}

/**
 * Returns the list of devices that the user is allowed To access. This function is generally
 * intended for both listbox and table displays as well as other tasks. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $sql_where The SQL Where used to get the values or the values.
 * @param string $sql_order The SQL Order clause to use for the sorting of devices.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 * @param int $device_id The ID of a specific device to retrieve. Default is 0.
 * @param bool $hide_disabled False to include disabled devices even when the user hides
 *   disabled devices.
 *
 * @return array An array of permitted devices.
 */
function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0, $user_id = 0, $device_id = 0, $hide_disabled = true) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id === 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return array();
		}
	}

	$simple_perms = get_simple_device_perms($user_id);

	$init_rows = $total_rows;

	$host_list = array();

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($hide_disabled && read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) AND $sql_where";
	} else {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) ";
	}

	if ($device_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . " h.id = " . (int) $device_id;
	}

	$graph_auth_method = read_config_option('graph_auth_method');

	/* get policies for all groups and user */
	$policies = get_policies($user_id);

	if (!$simple_perms && $auth_method != 0) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	if ($total_rows != -2) {
		$host_list = db_fetch_assoc("SELECT h1.*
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
			$sql_limit");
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

		if ($device_id == 0) {
			$total_rows = get_total_row_data($user_id, $sql, array(), 'device');
		} else {
			$total_rows = db_fetch_cell($sql);
		}
	}

	return $host_list;
}

/**
 * Returns the list of sites that the user is allowed To access. This function is generally
 * intended for both listbox and table displays as well as other tasks. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $sql_where The SQL Where used to get the values or the values.
 * @param string $sql_order The SQL Order clause to use for the sorting of devices.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 * @param int $site_id If checking a single site, specify the site_id.
 *
 * @return array An array of permitted sites.
 */
function get_allowed_sites($sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user_id = 0, $site_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ($sql_where)";
	}

	if ($site_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . ' s.id=' . (int) $site_id;
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id === 0) {
		if (!isset($_SESSION['sess_user_id'])) {
			return array();
		}

		$user_id = $_SESSION['sess_user_id'];
	}

	/* without simple device permissions, only list sites holding a permitted device */
	if ($auth_method != 0 && !get_simple_device_perms($user_id)) {
		$host_rows = -1;
		$hosts     = get_allowed_devices('', 'description', '', $host_rows, $user_id);

		if (!cacti_sizeof($hosts)) {
			$total_rows = 0;

			return array();
		}

		$host_ids   = array_map('intval', array_column($hosts, 'id'));
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'h.id IN (' . implode(', ', $host_ids) . ')';
	}

	$sites = db_fetch_assoc("SELECT s.id, s.name
		FROM sites AS s
		INNER JOIN host AS h
		ON s.id=h.site_id
		$sql_where
		GROUP BY s.id
		$sql_order
		$sql_limit");

	$sql = "SELECT COUNT(DISTINCT s.id)
		FROM sites AS s
		INNER JOIN host AS h
		ON s.id=h.site_id
		$sql_where";

	$total_rows = get_total_row_data($user_id, $sql, array(), 'site_device');

	return $sites;
}

/**
 * Returns the distinct locations of the devices that the user is allowed to access, for the
 * Location filters. Used as part of Cacti's lib functionality.
 *
 * @param string $sql_where A condition on the host table, without the WHERE keyword.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 *
 * @return array The locations, sorted, without the empty location.
 */
function get_allowed_locations($sql_where = '', $user_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ($sql_where)";
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id === 0) {
		if (!isset($_SESSION['sess_user_id'])) {
			return array();
		}

		$user_id = $_SESSION['sess_user_id'];
	}

	/* without simple device permissions, only list locations of a permitted device */
	if ($auth_method != 0 && !get_simple_device_perms($user_id)) {
		$host_rows = -1;
		$hosts     = get_allowed_devices('', '', '', $host_rows, $user_id);

		if (!cacti_sizeof($hosts)) {
			return array();
		}

		$host_ids   = array_map('intval', array_column($hosts, 'id'));
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'id IN (' . implode(', ', $host_ids) . ')';
	}

	$locations = db_fetch_assoc("SELECT DISTINCT location
		FROM host
		$sql_where
		ORDER BY location ASC");

	return array_values(array_filter(array_column(is_array($locations) ? $locations : array(), 'location'), function ($location) {
		return $location !== null && $location !== '';
	}));
}

/**
 * Returns the list of devices in a site that the user is allowed To access. This function is
 * generally intended for both listbox and table displays as well as other tasks. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $site_id The site id for the site.
 * @param string $sql_where The SQL Where used to get the values or the values.
 * @param string $sql_order The SQL Order clause to use for the sorting of devices.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 *
 * @return array An array of permitted site devices.
 */
function get_allowed_site_devices($site_id, $sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0, $user_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	// keep a filter with alternatives inside the conditions added below
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($user_id === -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id === 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return array();
		}
	}

	$simple_perms = get_simple_device_perms($user_id);

	$policies = get_policies($user_id);

	$graph_auth_method = read_config_option('graph_auth_method');

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	if (read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . '(h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) AND $sql_where";
	} else {
		$sql_where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL) ";
	}

	if ($site_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . " h.site_id=$site_id";
	}

	if ($auth_method != 0 && !$simple_perms) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	$host_list = db_fetch_assoc("SELECT h1.*, ht.name AS host_template_name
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
		$sql_limit");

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

	$total_rows = get_total_row_data($user_id, $sql, array(), 'site_device');

	return $host_list;
}

/**
 * Returns the list of graph templates aligned with the To be able to differentiate between Graph
 * Templates based on a non-data query data input mode and those related to data queries. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $sql_where The SQL Where used to get the values or the values.
 * @param string $sql_order The SQL Order clause to use for the sorting of devices.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param mixed &$total_rows The number of rows found, to be returned to the caller.
 * @param int $user_id If checking a user, specify the user_id otherwise for the current user
 *   leave blank.
 * @param int $graph_template_id If checking a single graph template, specify the graph_template_id.
 *
 * @return array An array of permitted and normalized graph templates.
 */
function get_allowed_graph_templates_normalized($sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user_id = 0, $graph_template_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	$templates = array_rekey(get_allowed_graph_templates($sql_where, $sql_order, $sql_limit, $total_rows, $user_id, $graph_template_id), 'id', 'name');

	if (!cacti_sizeof($templates)) {
		return array();
	}

	if ($sql_where != '') {
		$sql_where = ' WHERE (' . $sql_where . ') AND gl.graph_template_id IN(' . implode(', ', array_keys($templates)) . ') AND (gl.snmp_query_graph_id=0 OR sqg.name IS NOT NULL) AND (gt.name IS NOT NULL)';
	} else {
		$sql_where = ' WHERE gl.graph_template_id IN(' . implode(', ', array_keys($templates)) . ') AND (gl.snmp_query_graph_id=0 OR sqg.name IS NOT NULL) AND (gt.name IS NOT NULL)';
	}

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	$templates = db_fetch_assoc("SELECT
		IF(snmp_query_graph_id=0, CONCAT('cg_',gl.graph_template_id), CONCAT('dq_', gl.snmp_query_graph_id)) AS id,
		IF(snmp_query_graph_id=0, gt.name, CONCAT(gt.name, ' [', sqg.name, ']')) AS name
		FROM graph_local AS gl
		LEFT JOIN graph_templates AS gt
		ON gt.id=gl.graph_template_id
		LEFT JOIN snmp_query_graph AS sqg
		ON gl.snmp_query_graph_id=sqg.id
		AND gl.graph_template_id=sqg.graph_template_id
		$sql_where
		GROUP BY id, name
		$sql_order
		$sql_limit");

	return $templates;
}

/**
 * Returns true or false depending on if the user is valid for the system users with an id of 0 or
 * -1 are special cases. All non-zero users should be found in the user_auth table. Used as part
 * of Cacti's lib functionality.
 *
 * @param int $user_id Int A valid or invalid user.
 *
 * @return bool True is valid otherwise false.
 */
function auth_valid_user($user_id) {
	static $users = array();

	// perform a check if the user exists
	if ($user_id > 0) {
		if (isset($users[$user_id]) && $users[$user_id] == true) {
			return true;
		} elseif (isset($users[$user_id])) {
			return false;
		} else {
			$exists = db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ?', array($user_id));

			if (empty($exists)) {
				cacti_log(sprintf('ERROR: Invalid Cacti User ID %d is being used in a permission that does not exist', $user_id), false, 'AUTH');

				cacti_debug_backtrace('Invalid User Accound');

				$users[$user_id] = false;

				return false;
			}

			$users[$user_id] = true;
		}
	}

	return true;
}

/**
 * Returns the total rows based upon a set of criteria This function will hash the $sql, and then
 * search for the total row counter based upon that criteria and if it finds a unexpired match for
 * that data, it will return the row count in the table otherwise, it will execute the SQL and
 * return the data. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The user id making the request.
 * @param string $sql The sql to be executed, either prepared or otherwise.
 * @param array $sql_params In the case of a prepared statement the.
 * @param string $class The user defined class of data.
 * @param int $timeout The timeout for the Class if not controlled by Cacti.
 *
 * @return array An array containing a list of hosts.
 */
function get_total_row_data($user_id, $sql, $sql_params = array(), $class = '', $timeout = 86400) {
	$execute  = true;
	$now_time = time();

	if (cacti_sizeof($sql_params)) {
		$nsql = str_replace('?', "'%s'", $sql);
		$nsql = vsprintf($nsql, $sql_params);

		$hash = md5($nsql);
	} else {
		$hash = md5($sql);
	}

	$row_data = db_fetch_row_prepared('SELECT total_rows, UNIX_TIMESTAMP(time) AS time
		FROM user_auth_row_cache
		WHERE user_id = ?
		AND class = ?
		AND hash = ?',
		array($user_id, $class, $hash));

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
			array($user_id, $class, $hash, $rows, $now_time));
	}

	return $rows;
}

/**
 * Returns a list of hosts taking permissions into account if necessary. Used as part of Cacti's
 * lib functionality.
 *
 * @return array An array containing a list of hosts.
 */
function get_host_array() {
	$total_rows = -1;

	$hosts = get_allowed_devices('', 'description', '', $total_rows);

	$return_devices = array();

	foreach($hosts as $host) {
		$return_devices[] = strip_domain($host['description']) . ' (' . strip_domain($host['hostname']) . ')';
	}

	return $return_devices;
}

/**
 * Returns a list of hosts in a way that can be easily read through a callback, in JSON. The
 * 'term' request variable will include an optional search term. Used as part of Cacti's lib
 * functionality.
 *
 * @param bool $include_any Include the 'Any' item as the first in the list.
 * @param string $include_none SQL Where expression to use to gather the hosts in addition to the
 *   'term'.
 * @param string $sql_where Additional SQL WHERE clause to filter the hosts.
 *
 * @return string A json array of matching devices upto a limit specified in the system settings.
 */
function get_allowed_ajax_hosts($include_any = true, $include_none = true, $sql_where = '') {
	$user_id = $_SESSION['sess_user_id'];

	/* the caller sends the answer to an autocomplete, which expects a JSON list */
	if (!auth_valid_user($user_id)) {
		print json_encode(array());

		return;
	}

	$return = array();

	$term = get_filter_request_var('term', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') .
			'(hostname LIKE ' . db_qstr("%$term%") .
			' OR description LIKE ' . db_qstr("%$term%") .
			' OR notes LIKE ' . db_qstr("%$term%") . ')';
	}

	if (get_request_var('term') == '') {
		if ($include_any) {
			$return[] = array('label' => __('Any'), 'value' => 'Any', 'id' => '-1');
		}
		if ($include_none) {
			$return[] = array('label' => __('None'), 'value' => 'None', 'id' => '0');
		}
	}

	$total_rows = -1;

	$hosts = get_allowed_devices($sql_where, 'description', read_config_option('autocomplete_rows'), $total_rows);

	if (cacti_sizeof($hosts)) {
		foreach($hosts as $host) {
			$return[] = array('label' => html_escape(strip_domain($host['description'])), 'value' => html_escape($host['description']), 'id' => $host['id']);
		}
	}

	print json_encode($return);
}

/**
 * Returns a list of graph_template in a way that can be easily read through a callback, in JSON.
 * The 'term' request variable will include an optional search term. Used as part of Cacti's lib
 * functionality.
 *
 * @param bool $include_any Include the 'Any' item as the first in the list.
 * @param string $include_none SQL Where expression to use to gather the graph templates in
 *   addition to the 'term'.
 * @param string $sql_where Additional SQL WHERE clause conditions.
 *
 * @return string A json array of matching graph templates upto a limit specified in the system
 *   settings.
 */
function get_allowed_ajax_graph_templates($include_any = true, $include_none = true, $sql_where = '') {
	$user_id = $_SESSION['sess_user_id'];

	/* the caller sends the answer to an autocomplete, which expects a JSON list */
	if (!auth_valid_user($user_id)) {
		print json_encode(array());

		return;
	}

	$return = array();

	$term = get_filter_request_var('term', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'name LIKE ' . db_qstr("%$term%");
	}

	if (get_request_var('term') == '') {
		if ($include_any) {
			$return[] = array('label' => __('Any'), 'value' => 'Any', 'id' => '-1');
		}
		if ($include_none) {
			$return[] = array('label' => __('None'), 'value' => 'None', 'id' => '0');
		}
	}

	$total_rows = -1;

	$templates = get_allowed_graph_templates($sql_where, 'gt.name', read_config_option('autocomplete_rows'), $total_rows);
	if (cacti_sizeof($templates)) {
		foreach($templates as $template) {
			$return[] = array('label' => html_escape($template['name']), 'value' => html_escape($template['name']), 'id' => $template['id']);
		}
	}

	print json_encode($return);
}

/**
 * Returns a list of graph items in a way that can be easily read through a callback, in JSON. The
 * 'term' request variable will include an optional search term. @ @param (bool) Include the
 * 'None' item as the first item in the list. Used as part of Cacti's lib functionality.
 *
 * @param string $include_none SQL Where expression to use to gather the hosts in addition to the
 *   'term'.
 * @param string $sql_where Additional SQL WHERE conditions to filter the graph items. Default is
 *   an empty string.
 *
 * @return string A json array of matching graph items upto a limit specified in the system
 *   settings.
 */
function get_allowed_ajax_graph_items($include_none = true, $sql_where = '') {
	$user_id = $_SESSION['sess_user_id'];

	/* the caller sends the answer to an autocomplete, which expects a JSON list */
	if (!auth_valid_user($user_id)) {
		print json_encode(array());

		return;
	}

	$return = array();

	$term = get_filter_request_var('term', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') .
			'(name_cache LIKE ' . db_qstr("%$term%") .
			' OR data_source_name LIKE ' . db_qstr("%$term%") . ')';
	}

	if (get_request_var('term') == '') {
		if ($include_none) {
			$return[] = array('label' => __('None'), 'value' => 'None', 'id' => '0');
		}
	}

	$graph_items = get_allowed_graph_items($sql_where, 'name_cache', read_config_option('autocomplete_rows'));
	if (cacti_sizeof($graph_items)) {
		foreach($graph_items as $gi) {
			$return[] = array('label' => html_escape($gi['name']), 'value' => html_escape($gi['name']), 'id' => $gi['id']);
		}
	}

	print json_encode($return);
}

/**
 * Returns a list of allowed graphs in a way that can be easily read through a callback, in JSON.
 * The 'term' request variable will include an optional search term. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $sql_where SQL Where expression to use to gather the graphs in addition to the
 *   'term'.
 *
 * @return string A json array of matching graphs upto a limit specified in the system settings.
 */
function get_allowed_ajax_graphs($sql_where = '') {
	$user_id = $_SESSION['sess_user_id'];

	/* the caller sends the answer to an autocomplete, which expects a JSON list */
	if (!auth_valid_user($user_id)) {
		print json_encode(array());

		return;
	}

	$return = array();

	$term = get_filter_request_var('term', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'title_cache LIKE ' . db_qstr("%$term%");
	}

	$total_rows = -1;

	$graphs = get_allowed_graphs($sql_where, 'gtg.title_cache', read_config_option('autocomplete_rows'), $total_rows);
	if (cacti_sizeof($graphs)) {
		foreach($graphs as $graph) {
			$return[] = array('label' => html_escape($graph['title_cache']), 'value' => html_escape($graph['title_cache']), 'id' => $graph['local_graph_id']);
		}
	}

	print json_encode($return);
}

/**
 * Returns a array of allowed graph items in a way that can be easily use in a table or list. Used
 * as part of Cacti's lib functionality.
 *
 * @param string $sql_where The SQL Where expression to use to gather the graph items.
 * @param string $sql_order The SQL Order clause to use for the sorting of devices.
 * @param int $sql_limit The limit on items to return. If empty or -1, return all items.
 * @param int $user_id The number of rows found, to be returned to the caller.
 *
 * @return array An array of permitted graph items.
 */
function get_allowed_graph_items($sql_where, $sql_order = 'name', $sql_limit = 20, $user_id = 0) {
	if (!auth_valid_user($user_id)) {
		return array();
	}

	$return = array();

	if ($user_id === 0 && isset($_SESSION['sess_user_id'])) {
		$user_id = $_SESSION['sess_user_id'];
	}

	if ($sql_where != '') {
		$sql_where = 'WHERE (' . $sql_where . ')';
	}

	/* the limit has to count permitted items only, so the query needs the permitted devices */
	if ($user_id !== -1 && read_config_option('auth_method') != 0 && !get_simple_device_perms($user_id)) {
		$host_rows = -1;
		$hosts     = get_allowed_devices('', '', '', $host_rows, $user_id);

		if (!cacti_sizeof($hosts)) {
			return array();
		}

		/* items without a device are open to a user who may view any device */
		$host_ids   = array_merge(array(0), array_map('intval', array_column($hosts, 'id')));
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'dl.host_id IN (' . implode(', ', $host_ids) . ')';
	} else {
		/* a user who may view every device is still not shown these */
		$visible = "h.deleted = ''";

		if (read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
			$visible .= " AND (h.disabled = '' OR h.disabled IS NULL)";
		}

		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . "(dl.host_id = 0 OR ($visible))";
	}

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = 'LIMIT ' . $sql_limit;
	} else {
		$sql_limit = '';
	}

	if ($sql_order != '') {
		$sql_order = "ORDER BY $sql_order";
	}

	$items = db_fetch_assoc("SELECT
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
		$sql_limit");

	if (cacti_sizeof($items)) {
		foreach($items as $i) {
			if (is_device_allowed($i['host_id'], $user_id)) {
				$return[] = array('id' => $i['id'], 'name' => $i['name']);
			}
		}
	}

	return $return;
}

/**
 * Returns the login username for the user attempting to login. Used as part of Cacti's lib
 * functionality.
 *
 * @return string The username attempting to login.
 */
function auth_get_username() {
	$auth_method = read_config_option('auth_method');

	if ($auth_method == 2) {
		$username = get_basic_auth_username();

		/* Get the Web Basic Auth username and set action so we login right away */
		set_request_var('action', 'login');

	} elseif (get_nfilter_request_var('action') == 'login') {
		$username = get_nfilter_request_var('login_username');
	} else {
		$username = '';
	}

	/* a list posted in place of the text is not a user name */
	return is_string($username) ? sanitize_search_string($username) : '';
}

/**
 * Checks the lockout status of a user and unlocks if necessary. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $username The username of the user to check.
 * @param int $realm The realm of the user to check.
 *
 * @return void No value is returned.
 */
function auth_checkclear_lockout($username, $realm) {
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
				array($username, $realm));

			if (cacti_sizeof($user)) {
				$unlock = intval(read_config_option('secpass_unlocktime'));
				if ($unlock > 1440) {
					$unlock = 1440;
				}

				$secs_unlock = $unlock * 60;
				$secs_fail = time() - $user['lastfail'];

				cacti_log('DEBUG: User \'' . $username . '\' secs_fail = ' . $secs_fail . ', secs_unlock = ' . $secs_unlock, false, 'AUTH', POLLER_VERBOSITY_DEBUG);

				if ($unlock > 0 && ($secs_fail > $secs_unlock)) {
					db_execute_prepared("UPDATE user_auth
						SET lastfail = 0, failed_attempts = 0, `locked` = ''
						WHERE username = ?
						AND realm = ?
						AND enabled = 'on'",
						array($username, $realm));
				}
			}
		}
	}
}

/**
 * Checks to see if the user is locked out of their account if there is an error, the globals
 * error and error_msg will be set to notify the caller that a lockout is present and not to
 * proceed with login. Used as part of Cacti's lib functionality.
 *
 * @param string $username The name of the user account.
 * @param int $realm The logging realm for the user.
 *
 * @return bool True if locked out, otherwise false.
 */
function auth_process_lockout_check($username, $realm) {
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
				AND locked = 'on'
				AND enabled = 'on'",
				array($username, $realm));

			if (cacti_sizeof($user)) {
				$error     = true;
				$error_msg = __('Your account has been locked.  Please contact your Administrator.');

				return true;
			}
		}
	}

	return false;
}

/**
 * Called when a user login attempt fails to increment or lockout the user if there is an error,
 * the globals error and error_msg will be set to notify the caller that a lockout is present and
 * not to proceed with login. Used as part of Cacti's lib functionality.
 *
 * @param string $username The name of the user account.
 * @param int $realm The logging realm for the user.
 *
 * @return void No value is returned.
 */
function auth_process_lockout($username, $realm) {
	global $error, $error_msg;

	$secPassLockFailed = read_config_option('secpass_lockfailed');
	if ($secPassLockFailed > 0) {
		$max = intval($secPassLockFailed);
		if ($max > 0) {
			$user = db_fetch_row_prepared("SELECT id, enabled, `locked`
				FROM user_auth
				WHERE username = ?
				AND realm = ?",
				array($username, $realm));

			if (cacti_sizeof($user)) {
				/* Atomic increment to prevent TOCTOU race in concurrent requests */
				db_execute_prepared("UPDATE user_auth
					SET lastfail = ?, failed_attempts = failed_attempts + 1
					WHERE username = ?
					AND realm = ?",
					array(time(), $username, $realm));

				if ($user['enabled'] == '') {
					cacti_log("LOGIN FAILED: Local Login Failed for user '" . $username . "' from IP Address '" . get_client_addr() . "'.  User account Disabled.", false, 'AUTH');

					$error     = true;
					$error_msg = __('Access Denied!  Login Disabled.');

					return;
				}

				/* Retrieve deterministic state post-increment */
				$failed = db_fetch_cell_prepared("SELECT failed_attempts
					FROM user_auth
					WHERE username = ?
					AND realm = ?
					AND enabled = 'on'",
					array($username, $realm));

				cacti_log("LOGIN FAILED: User '$username' failed authentication, incrementing lockout ($failed of $max)", false, 'AUTH', POLLER_VERBOSITY_LOW);

				if ($failed >= $max && $user['locked'] != 'on') {
					db_execute_prepared("UPDATE user_auth
						SET `locked` = 'on'
						WHERE username = ?
						AND realm = ?
						AND enabled = 'on'",
						array($username, $realm));

					$user['locked'] = 'on';
				}

				db_execute_prepared('INSERT IGNORE INTO user_log
					(username, user_id, result, ip, time)
					VALUES (?, ?, 0, ?, NOW())',
					array($username, isset($user['id']) ? $user['id']:0, get_client_addr()));

				if ($user['locked'] == 'on') {
					cacti_log("LOGIN FAILED: Local Login Failed for user '" . $username . "' from IP Address '" . get_client_addr() . "'.  Account is locked out.", false, 'AUTH');

					$error     = true;
					$error_msg = __('Your account has been locked.  Please contact your Administrator.');
				} else {
					cacti_log("LOGIN FAILED: Local Login Failed for user '" . $username . "' from IP Address '" . get_client_addr() . "'.", false, 'AUTH');

					$error     = true;
					$error_msg = __('Access Denied!  Login Failed.');
				}
			} else {
				cacti_log("LOGIN FAILED: Local Login Failed to find user '" . $username . "' from IP Address '" . get_client_addr() . "'.", false, 'AUTH');

				$error     = true;
				$error_msg = __('Access Denied!  Login Failed.');
			}
		}
	}
}

/**
 * Login a basic auth account or generate an error if there is an error, the globals error and
 * error_msg will be set to notify the caller that a lockout is present and not to proceed with
 * login. This function will also exit and return html to the display to notify the user of
 * critical errors. Used as part of Cacti's lib functionality.
 *
 * @param string $username The user to process.
 *
 * @return array|void $user The valid user, an empty array if the user must be created or void in
 *   the case of an exit condition.
 */
function basic_auth_login_process($username) {
	global $error, $error_msg;

	if (empty($username)) {
		cacti_log('ERROR: No username passed with Web Basic Authentication enabled.', false, 'AUTH');
		auth_display_custom_error_message(__('Web Basic Authentication configured, but no username was passed from the web server. Please make sure you have authentication enabled on the web server.'));

		exit;
	}

	/* Locate user in database */
	$user = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE username = ?
		AND realm = 2',
		array($username));

	if (!$user && get_template_account($username) == 0 && get_guest_account() === 0) {
		$error     = true;
		$error_msg = __esc('%s authenticated by Web Server, but both Template and Guest Users are not defined in Cacti.', $username);

		cacti_log("LOGIN FAILED: User '" . $username . "' authenticated by Web Server, but both Template and Guest Users are not defined in Cacti.  Exiting.", false, 'AUTH');

		auth_display_custom_error_message($error_msg);
		exit;
	}

	return $user;
}

/**
 * Login a local account or generate an error if there is an error, the globals error and
 * error_msg will be set to notify the caller that error and not to proceed with login. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $username The user to process.
 *
 * @return array $user - The valid user information, or empty array if user must be created.
 */
function local_auth_login_process($username) {
	$user = array();

	if (!api_plugin_hook_function('login_process', false)) {
		$user = secpass_login_process($username);

		/**
		 * secpass_login_process() is the single password-verification path
		 * (real hash for an existing user, dummy hash otherwise), so a non-empty
		 * $user already means the password verified. Re-fetch the full row and
		 * rehash if needed, but do NOT verify again: a second verify here made an
		 * existing account cost two bcrypt operations versus one for an unknown
		 * user, a login-timing enumeration oracle (GHSA-p3rg-7pc3-2h86).
		 */
		if (cacti_sizeof($user)) {
			$user = db_fetch_row_prepared('SELECT *
				FROM user_auth
				WHERE username = ?
				AND realm = 0',
				array($username));

			$stored_pass = $user['password'];

			if ($stored_pass != '' && compat_password_needs_rehash($stored_pass, PASSWORD_DEFAULT)) {
				$password = compat_password_hash(get_nfilter_request_var('login_password'), PASSWORD_DEFAULT);
				db_check_password_length();
				db_execute_prepared('UPDATE user_auth
					SET password = ?
					WHERE id = ?
					AND realm = 0',
					array($password, $user['id']));
			}
		}
	}

	return $user;
}

/**
 * Login to an LDAP account or generate an error if there is an error, the globals error and
 * error_msg will be set to notify the caller that error and not to proceed with login. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $username The user to process.
 *
 * @return array $user - The valid user information, or empty array if user must be created.
 */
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
function auth_ldap_search_account_failed($response) {
	if (!is_array($response) || !isset($response['error_num'])) {
		return false;
	}

	return in_array((int) $response['error_num'], array(1, 16), true);
}

/**
 * Records a rejected or missing LDAP search account as a critical error and
 * notifies the primary administrator, at most once an hour.
 *
 * @param string $source     The authentication source, for example a domain name.
 * @param string $error_text The directory error text.
 *
 * @return string The message to show the user.
 */
function auth_ldap_search_account_rejected($source, $error_text) {
	cacti_log(sprintf('CRITICAL: The LDAP search account for %s was rejected or is not configured, so no LDAP user can log in: %s', $source, $error_text), false, 'AUTH');

	/* notify once an hour by default rather than on every login attempt */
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
 * DN search error_num values, from Ldap::Search(), cacti_ldap_search_dn() and
 * domains_ldap_search_dn():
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
 *   -   false                   No LDAP configuration for the domain     directory
 *
 * Search account codes are handled by auth_ldap_search_account_failed().
 *
 * @param mixed $response The response from the DN search.
 *
 * @return bool True when the directory or its configuration failed.
 */
function auth_ldap_directory_failed($response) {
	if ($response === false) {
		return true;
	}

	if (!is_array($response) || !isset($response['error_num'])) {
		return false;
	}

	return in_array((int) $response['error_num'], array(3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 18, 99), true);
}

/**
 * Records an unreachable or misconfigured LDAP directory as a critical error
 * and notifies the primary administrator, at most once an hour by default.
 *
 * @param string $source     The authentication source, for example a domain name.
 * @param string $error_text The directory error text.
 *
 * @return string The message to show the user.
 */
function auth_ldap_directory_error($source, $error_text) {
	cacti_log(sprintf('CRITICAL: The LDAP directory for %s is unreachable or misconfigured, so no LDAP user can log in: %s', $source, $error_text), false, 'AUTH');

	if (debounce_run_notification('ldap_directory_error', 3600)) {
		admin_email(__('Cacti LDAP Directory Error'),
			__('Cacti could not search the LDAP directory configured for %s because the directory server is unreachable or the LDAP configuration is wrong.  No LDAP user can log in until it is corrected.  Directory response: %s', html_escape($source), html_escape($error_text)));
	}

	return __('Access Denied!  Login is unavailable because of a directory configuration error.  Please contact support.');
}

function ldap_login_process($username) {
	global $error, $error_msg;

	$password = get_nfilter_request_var('login_password');

	if ($username == '') {
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log('LOGIN FAILED: Empty LDAP Username provided', false, 'AUTH');

		return array();
	}

	auth_checkclear_lockout($username, 3);

	if (auth_process_lockout_check($username, 3)) {
		return array();
	}

	$user  = array();
	$realm = 3;

	if ($password != '') {
		/* get user DN */
		$ldap_dn_search_response = cacti_ldap_search_dn($username);

		if ($ldap_dn_search_response['error_num'] == '0') {
			$ldap_dn = $ldap_dn_search_response['dn'];
		} else {
			/* error searching */
			$error     = true;
			$error_msg = __('Access Denied!  Login Failed.');

			cacti_log('LOGIN FAILED: LDAP Error: ' . $ldap_dn_search_response['error_text'], false, 'AUTH');

			/* the search account or the directory, not the user, failed; this does not count toward the user's lockout */
			if (auth_ldap_search_account_failed($ldap_dn_search_response)) {
				$error_msg = auth_ldap_search_account_rejected(__('LDAP Authentication'), $ldap_dn_search_response['error_text']);
			} elseif (auth_ldap_directory_failed($ldap_dn_search_response)) {
				$error_msg = auth_ldap_directory_error(__('LDAP Authentication'), $ldap_dn_search_response['error_text']);
			}
		}

		if (!$error) {
			/* auth user with LDAP */
			$ldap_auth_response = cacti_ldap_auth($username, $password, $ldap_dn);

			if ($ldap_auth_response['error_num'] == '0') {
				/* Locate user in database */
				cacti_log("LOGIN: LDAP User '" . $username . "' Authenticated", false, 'AUTH');

				$user = db_fetch_row_prepared('SELECT *
					FROM user_auth
					WHERE username = ?
					AND realm = ?',
					array($username, $realm));
			} else {
				/* error */
				$error     = true;
				$error_msg = __('Access Denied!  Login Failed.');

				cacti_log('LOGIN FAILED: LDAP Error: ' . $ldap_auth_response['error_text'], false, 'AUTH');

				if ($ldap_auth_response['error_num'] == 1) {
					auth_process_lockout($username, $realm);
				}
			}
		}
	} else {
		/* error */
		$error     = true;
		$error_msg = __('Access Denied!  No password provided by user.');

		cacti_log(sprintf('LOGIN FAILED: LDAP No password provided for user %s', $username), false, 'AUTH');

		auth_process_lockout($username, $realm);
	}

	return $user;
}

/**
 * Login to an LDAP domain account or generate an error if there is an error, the globals error
 * and error_msg will be set to notify the caller that error and not to proceed with login. Used
 * as part of Cacti's lib functionality.
 *
 * @param string $username The user to process.
 *
 * @return array $user - The valid user information, or empty array if user must be created.
 */
function domains_login_process($username) {
	global $realm, $error, $error_msg;

	$realm    = get_filter_request_var('realm');
	$password = get_nfilter_request_var('login_password');

	if ($username == '') {
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log('LOGIN FAILED: Empty Domains Username provided', false, 'AUTH');

		return array();
	}

	if (!array_key_exists($realm, get_auth_realms(true))) {
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log(sprintf("LOGIN FAILED: Unknown Login Realm '%s' provided for user '%s' from IP address %s", $realm, $username, get_client_addr()), false, 'AUTH');

		return array();
	}

	auth_checkclear_lockout($username, $realm);

	if (auth_process_lockout_check($username, $realm)) {
		return array();
	}

	$user = array();

	if ($realm >= 1000 && $password != '') {
		/* get user DN */
		$ldap_dn_search_response = domains_ldap_search_dn($username, $realm);
		if (is_array($ldap_dn_search_response) && $ldap_dn_search_response['error_num'] == '0') {
			$ldap_dn = $ldap_dn_search_response['dn'];
		} else {
			$error     = true;
			$error_msg = __('Access Denied!  Login Failed.');

			$search_error_text = is_array($ldap_dn_search_response) ? $ldap_dn_search_response['error_text'] : 'No LDAP configuration for realm';

			cacti_log('LOGIN FAILED: LDAP Error: ' . $search_error_text, false, 'AUTH');

			/* the search account or the directory, not the user, failed; this does not count toward the user's lockout */
			if (auth_ldap_search_account_failed($ldap_dn_search_response)) {
				$error_msg = auth_ldap_search_account_rejected(__('Domain %s', $realm - 1000), $search_error_text);
			} elseif (auth_ldap_directory_failed($ldap_dn_search_response)) {
				$error_msg = auth_ldap_directory_error(__('Domain %s', $realm - 1000), $search_error_text);
			}
		}

		if (!$error) {
			/* auth user with LDAP */
			$ldap_auth_response = domains_ldap_auth($username, $password, $ldap_dn, $realm);

			if (is_array($ldap_auth_response) && $ldap_auth_response['error_num'] == '0') {
				/* User ok */
				$domain_name = db_fetch_cell_prepared('SELECT domain_name
					FROM user_domains
					WHERE domain_id = ?',
					array($realm-1000));

				/* Locate user in database */
				cacti_log("LOGIN: LDAP User '$username' Authenticated from Domain '$domain_name'", false, 'AUTH');

				$user = db_fetch_row_prepared('SELECT *
					FROM user_auth
					WHERE username = ?
					AND realm = ?',
					array($username, $realm));

				/* Create user from template if requested */
				$template_user = db_fetch_cell_prepared('SELECT user_id
					FROM user_domains
					WHERE domain_id = ?',
					array($realm-1000));

				$template_username = db_fetch_cell_prepared('SELECT username
					FROM user_auth
					WHERE id = ?',
					array($template_user));

				if (!cacti_sizeof($user) && $template_user > 0 && $username != '') {
					cacti_log("NOTE: User '" . $username . "' does not exist, copying template user", false, 'AUTH');

					/* check that template user exists */
					$user_template = db_fetch_row_prepared('SELECT *
						FROM user_auth
						WHERE id = ?',
						array($template_user));

					if (cacti_sizeof($user_template)) {
						/* template user found */
						$cn_full_name = db_fetch_cell_prepared('SELECT cn_full_name
							FROM user_domains_ldap
							WHERE domain_id = ?',
							array($realm-1000));

						$cn_email = db_fetch_cell_prepared('SELECT cn_email
							FROM user_domains_ldap
							WHERE domain_id = ?',
							array($realm-1000));

						if ($cn_full_name != '' || $cn_email != '') {
							$ldap_cn_search_response = domains_ldap_search_cn($username, array($cn_full_name, $cn_email), $realm);

							if (isset($ldap_cn_search_response['cn'])) {
								$data_override = array();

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

								user_copy($user_template['username'], $username, 0, $realm, false, $data_override);
							} else {
								cacti_log('LOGIN: fields not found code: ' . (is_array($ldap_cn_search_response) ? $ldap_cn_search_response['error_num'] : ''), false, 'AUTH');
								user_copy($user_template['username'], $username, 0, $realm);
							}
						} else {
							user_copy($user_template['username'], $username, 0, $realm);
						}

						/* requery newly created user */
						$user = db_fetch_row_prepared('SELECT *
							FROM user_auth
							WHERE username = ?
							AND realm = ?',
							array($username, $realm));
					} else {
						/* error */
						$error     = true;
						$error_msg = __('Access Denied!  Template user id %s does not exist.  Please contact your Administrator.', $template_user);

						cacti_log("LOGIN FAILED: Template user id '" . $template_user . "' does not exist.", false, 'AUTH');
					}
				}

				if (!$error && !cacti_sizeof($user)) {
					$error     = true;
					$error_msg = __('Access Denied!  Domain template is not configured.  Please contact your Administrator.');

					cacti_log("LOGIN FAILED: LDAP user '" . $username . "' authenticated but the domain has no template and no existing account.", false, 'AUTH');
				}
			} else {
				$error     = true;
				$error_msg = __('Access Denied!  Login Failed.');

				cacti_log('LOGIN FAILED: LDAP Error: ' . (is_array($ldap_auth_response) ? $ldap_auth_response['error_text'] : 'No LDAP configuration for realm'), false, 'AUTH');

				if (is_array($ldap_auth_response) && $ldap_auth_response['error_num'] == 1) {
					auth_process_lockout($username, $realm);
				}
			}
		}
	} elseif ($password == '') {
		/* error */
		$error     = true;
		$error_msg = __('Access Denied!  No password provided by user.');

		cacti_log(sprintf('LOGIN FAILED: LDAP No password provided for user %s', $username), false, 'AUTH');

		auth_process_lockout($username, $realm);
	} else {
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log(sprintf("LOGIN FAILED: Login Realm '%s' is not an LDAP domain for user '%s' from IP address %s", $realm, $username, get_client_addr()), false, 'AUTH');
	}

	return $user;
}

/**
 * Authentications a LDAP domain login. Used as part of Cacti's lib functionality.
 *
 * @param string $username The user to process.
 * @param string $password The users password.
 * @param string $dn The domain name.
 * @param int $realm The LDAP Realm number.
 *
 * @return array $response - The ldap response of false on a general error.
 */
function domains_ldap_auth($username, $password = '', $dn = '', $realm = 0) {
	$ldap = new Ldap;

	if (!empty($username)) $ldap->username = $username;
	if (!empty($password)) $ldap->password = $password;

	$ldap->dn = $dn;

	$ld = db_fetch_row_prepared('SELECT *
		FROM user_domains_ldap
		WHERE domain_id = ?',
		array($realm-1000));

	if (cacti_sizeof($ld)) {
		if (empty($dn) && !empty($ld['dn'])) {
			$ldap->dn = $ld['dn'];
		}

		if (!empty($ld['server']))            $ldap->host              = $ld['server'];
		if (!empty($ld['port']))              $ldap->port              = $ld['port'];
		if (!empty($ld['port_ssl']))          $ldap->port_ssl          = $ld['port_ssl'];
		if (!empty($ld['proto_version']))     $ldap->version           = $ld['proto_version'];
		if (!empty($ld['encryption']))        $ldap->encryption        = $ld['encryption'];
		if (!empty($ld['referrals']))         $ldap->referrals         = $ld['referrals'];

		if (!empty($ld['mode']))              $ldap->mode              = $ld['mode'];
		if (!empty($ld['search_base']))       $ldap->search_base       = $ld['search_base'];
		if (!empty($ld['search_filter']))     $ldap->search_filter     = $ld['search_filter'];
		if (!empty($ld['specific_dn']))       $ldap->specific_dn       = $ld['specific_dn'];
		if (!empty($ld['specific_password'])) $ldap->specific_password = $ld['specific_password'];

		if ($ld['group_require'] == 'on') {
			$ldap->group_require = true;
		} else {
			$ldap->group_require = false;
		}

		if (!empty($ld['group_dn']))          $ldap->group_dn          = $ld['group_dn'];
		if (!empty($ld['group_attrib']))      $ldap->group_attrib      = $ld['group_attrib'];
		if (!empty($ld['group_member_type'])) $ldap->group_member_type = $ld['group_member_type'];

		/* If the server list is a space delimited set of servers
		 * process each server until you get a bind, or fail
		 */
		$ldap_servers = preg_split('/\s+/', $ldap->host);

		foreach($ldap_servers as $ldap_server) {
			$ldap->host = $ldap_server;

			$response = $ldap->Authenticate();

			if ($response['error_num'] == 0) {
				return $response;
			}
		}

		return $response;
	} else {
		return false;
	}
}

/**
 * Searches the user dn for existence. Used as part of Cacti's lib functionality.
 *
 * @param string $username The user to process.
 * @param int $realm The LDAP Realm number.
 *
 * @return array $response - The ldap response, or false on general error.
 */
function domains_ldap_search_dn($username, $realm) {
	$ldap = new Ldap;

	if (!empty($username)) $ldap->username = $username;

	$ld = db_fetch_row_prepared('SELECT *
		FROM user_domains_ldap
		WHERE domain_id = ?',
		array($realm-1000));

	if (cacti_sizeof($ld)) {
		if (!empty($ld['dn']))                $ldap->dn                = $ld['dn'];
		if (!empty($ld['server']))            $ldap->host              = $ld['server'];
		if (!empty($ld['port']))              $ldap->port              = $ld['port'];
		if (!empty($ld['port_ssl']))          $ldap->port_ssl          = $ld['port_ssl'];
		if (!empty($ld['proto_version']))     $ldap->version           = $ld['proto_version'];
		if (!empty($ld['encryption']))        $ldap->encryption        = $ld['encryption'];
		if (!empty($ld['referrals']))         $ldap->referrals         = $ld['referrals'];

		if (!empty($ld['mode']))              $ldap->mode              = $ld['mode'];
		if (!empty($ld['search_base']))       $ldap->search_base       = $ld['search_base'];
		if (!empty($ld['search_filter']))     $ldap->search_filter     = $ld['search_filter'];
		if (!empty($ld['specific_dn']))       $ldap->specific_dn       = $ld['specific_dn'];
		if (!empty($ld['specific_password'])) $ldap->specific_password = $ld['specific_password'];

		if ($ld['group_require'] == 'on') {
			$ldap->group_require = true;
		} else {
			$ldap->group_require = false;
		}

		if (!empty($ld['group_dn']))          $ldap->group_dn          = $ld['group_dn'];
		if (!empty($ld['group_attrib']))      $ldap->group_attrib      = $ld['group_attrib'];
		if (!empty($ld['group_member_type'])) $ldap->group_member_type = $ld['group_member_type'];

		/* If the server list is a space delimited set of servers
		 * process each server until you get a bind, or fail
		 */
		$ldap_servers = preg_split('/\s+/', $ldap->host);

		foreach($ldap_servers as $ldap_server) {
			$ldap->host = $ldap_server;

			$response = $ldap->Search();

			if ($response['error_num'] == 0) {
				return $response;
			}
		}

		return $response;
	} else {
		return false;
	}
}

/**
 * Searches for a common name (CN) in an LDAP directory based on the provided username and realm.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $username The username to search for in the LDAP directory.
 * @param array $cn An array of common names (CN) to search for.
 * @param int $realm The realm ID used to fetch LDAP domain configuration from the database.
 *
 * @return mixed Returns an array with the LDAP response if successful, or false if the search
 *   fails.
 */
function domains_ldap_search_cn($username, $cn = array(), $realm = 0) {
	$ldap = new Ldap;

	if (!empty($username)) $ldap->username = $username;

	$ld = db_fetch_row_prepared('SELECT *
		FROM user_domains_ldap
		WHERE domain_id = ?',
		array($realm-1000));

	if (cacti_sizeof($ld)) {
		if (!empty($ld['dn']))                $ldap->dn                = $ld['dn'];
		if (!empty($ld['server']))            $ldap->host              = $ld['server'];
		if (!empty($ld['port']))              $ldap->port              = $ld['port'];
		if (!empty($ld['port_ssl']))          $ldap->port_ssl          = $ld['port_ssl'];
		if (!empty($ld['proto_version']))     $ldap->version           = $ld['proto_version'];
		if (!empty($ld['encryption']))        $ldap->encryption        = $ld['encryption'];
		if (!empty($ld['referrals']))         $ldap->referrals         = $ld['referrals'];

		if (!empty($ld['mode']))              $ldap->mode              = $ld['mode'];
		if (!empty($ld['search_base']))       $ldap->search_base       = $ld['search_base'];
		if (!empty($ld['search_filter']))     $ldap->search_filter     = $ld['search_filter'];
		if (!empty($ld['specific_dn']))       $ldap->specific_dn       = $ld['specific_dn'];
		if (!empty($ld['specific_password'])) $ldap->specific_password = $ld['specific_password'];

		$ldap->cn = $cn;

		if ($ld['group_require'] == 'on') {
			$ldap->group_require = true;
		} else {
			$ldap->group_require = false;
		}

		if (!empty($ld['group_dn']))          $ldap->group_dn          = $ld['group_dn'];
		if (!empty($ld['group_attrib']))      $ldap->group_attrib      = $ld['group_attrib'];
		if (!empty($ld['group_member_type'])) $ldap->group_member_type = $ld['group_member_type'];

		/* If the server list is a space delimited set of servers
		 * process each server until you get a bind, or fail
		 */
		$ldap_servers = preg_split('/\s+/', $ldap->host);

		foreach($ldap_servers as $ldap_server) {
			$ldap->host = $ldap_server;

			$response = $ldap->Getcn();

			if ($response['error_num'] == 0) {
				return $response;
			}
		}

		return $response;
	} else {
		return false;
	}
}

/**
 * Process a local login checking for triggers such as those that would force a password check and
 * take the appropriate action. if there is an error, the globals error and error_msg will be set
 * to notify the caller that error and not to proceed with login. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $username The user to process.
 *
 * @return array $user - The login user or an empty array if the user does not exist.
 */
function secpass_login_process($username) {
	global $error, $error_msg;

	$password = get_nfilter_request_var('login_password');

	if ($username == '') {
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log('LOGIN FAILED: Empty Local Username provided', false, 'AUTH');

		return array();
	}

	auth_checkclear_lockout($username, 0);

	if (auth_process_lockout_check($username, 0)) {
		return array();
	}

	if (db_column_exists('user_auth', 'lastfail')) {
		$user = db_fetch_row_prepared("SELECT id, username, lastfail, failed_attempts, `locked`, enabled, password, password_change
			FROM user_auth
			WHERE username = ?
			AND realm = 0",
			array($username));
	} else {
		$user = db_fetch_row_prepared("SELECT id, username, password, enabled, password_change
			FROM user_auth
			WHERE username = ?
			AND realm = 0",
			array($username));
	}

	if (cacti_sizeof($user)) {
		if ($user['enabled'] != 'on') {
			if (trim($password) != '') {
				// Match the enabled/unknown paths' single verify so a disabled
				// account is not distinguishable by login timing (GHSA-p3rg-7pc3-2h86).
				compat_password_verify($password, cacti_password_decoy_hash());
			}

			$error     = true;
			$error_msg = __('Access Denied!  Login Failed.');

			cacti_log(sprintf('LOGIN FAILED: User %s, account disabled.', $username), false, 'AUTH');

			return array();
		}

		if (trim($password) == '') {
			/* error, use the same message as an unknown account */
			$error     = true;
			$error_msg = __('Access Denied!  Login Failed.');

			cacti_log(sprintf('LOGIN FAILED: No password provided for user %s', $username), false, 'AUTH');

			$valid_pass = false;
		} else {
			$valid_pass = compat_password_verify($password, $user['password']);
		}

		cacti_log('DEBUG: User \'' . $username . '\' valid password = ' . $valid_pass, false, 'AUTH', POLLER_VERBOSITY_DEBUG);

		if (!$valid_pass) {
			auth_process_lockout($username, 0);

			if (!$error) {
				$error     = true;
				$error_msg = __('Access Denied!  Login Failed.');
			}

			return array();
		}
	} else {
		if (trim($password) != '') {
			// Dummy verify so a non-existent account costs the same as a real one,
			// closing a username-enumeration login-timing side channel (GHSA-p3rg-7pc3-2h86)
			compat_password_verify($password, cacti_password_decoy_hash());
		}

		/* error */
		$error     = true;
		$error_msg = __('Access Denied!  Login Failed.');

		cacti_log(sprintf('LOGIN FAILED: Invalid user %s specified.', $username), false, 'AUTH');

		/* an unknown account must not reach the post-login password policy checks */
		return array();
	}

	/* the failed login count only covers failures since the last good login */
	if (!empty($user['failed_attempts'])) {
		db_execute_prepared('UPDATE user_auth
			SET failed_attempts = 0, lastfail = 0
			WHERE id = ?',
			array($user['id']));
	}

	/**
	 * Check if old password doesn't meet specifications and must be changed
	 * This only applies to local logins where we store the actual hashed
	 * password.
	 */
	if (read_config_option('secpass_forceold') == 'on') {
		$message = secpass_check_pass($password);

		if ($message != 'ok') {
			db_execute_prepared("UPDATE user_auth
				SET must_change_password = 'on'
				WHERE username = ?
				AND realm = 0
				AND enabled = 'on'",
				array($username));

			/* an account that may not change its password can not meet the new rules, so it may not sign in */
			if (($user['password_change'] ?? '') != 'on') {
				$error     = true;
				$error_msg = __('Access Denied!  Your password does not meet the password requirements and you are not allowed to change it.  Contact your Cacti administrator.');

				/* an account that is refused here keeps no stored sign in */
				db_execute_prepared('DELETE FROM user_auth_cache
					WHERE user_id = ?',
					array($user['id']));

				cacti_log(sprintf('LOGIN FAILED: User %s password does not meet the forced password rules and the account may not change it', $username), false, 'AUTH');

				return array();
			}

			/* the login completes and the forced change, kept in user_auth, sends the user to the change password form */
			raise_message('forced_password', __('Your Cacti administrator has forced complex passwords for logins and your current Cacti password does not match the new requirements.  Therefore, you must change your password now.'), MESSAGE_LEVEL_WARN);
		}
	}

	// Set the last Login time
	if (read_config_option('secpass_expireaccount') > 0) {
		if (!secpass_login_expiry_check($user['id'], time())) {
			$error     = true;
			$error_msg = __('Access Denied!  Your account was disabled because it has not been used.  Contact your Cacti administrator.');

			return array();
		}
	}

	return $user;
}

/**
 * Validate a given password for various password rules. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $password The user password.
 *
 * @return string Either 'ok', or an error message to present to the user.
 */
function secpass_check_pass($password) {
	$minlen = read_config_option('secpass_minlen');
	if (strlen($password) < $minlen) {
		return __('Password must be at least %d characters!', $minlen);
	}

	if (read_config_option('secpass_reqnum') == 'on' &&
		str_replace(array('0', '1', '2', '3', '4', '5', '6', '7', '8', '9'), '', $password) == $password
	) {
		return __('Your password must contain at least 1 numerical character!');
	}

	if (read_config_option('secpass_reqmixcase') == 'on' && (strtolower($password) == $password || strtoupper($password) == $password)) {
		return __('Your password must contain a mix of lower case and upper case characters!');
	}

	if (read_config_option('secpass_reqspec') == 'on' &&
		str_replace(array('~', '`', '!', '@', '#', '$', '%', '^', '&', '*', '(', ')', '-', '_', '+', '=', '[', '{', ']', '}', ';', ':', '<', ',', '.', '>', '?', '|', '/', '\\'), '', $password) == $password
	) {
		return __('Your password must contain at least 1 special character!');
	}

	return 'ok';
}

/**
 * Checks for password reuse for local accounts. Used as part of Cacti's lib functionality.
 *
 * @param int $id The user id to check.
 * @param string $password The user password.
 *
 * @return bool True if the user password provided meets history rules.
 */
function secpass_check_history($id, $password) {
	$history = intval(read_config_option('secpass_history'));

	if ($history > 0) {
		$user = db_fetch_row_prepared("SELECT password, password_history
			FROM user_auth
			WHERE id = ?
			AND realm = 0
			AND enabled = 'on'",
			array($id));

		/* only an enabled local account keeps a history */
		if (!cacti_sizeof($user)) {
			return true;
		}

		if (compat_password_verify($password, $user['password'])) {
			return false;
		}

		$passes = explode('|', $user['password_history']);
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
 * Checks that Cacti ras_public_key is present. If not it will insert the information into the
 * Cacti database. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function rsa_check_keypair() {
	global $config;

	$public_key = read_config_option('rsa_public_key');

	if (!$public_key) {
		$private     = RSA::createKey(2048);
		$public      = $private->getPublicKey();
		$fingerprint = $public->getFingerprint();

		db_execute_prepared("INSERT INTO settings
			(`name`, `value`) VALUES ('rsa_public_key', ?), ('rsa_private_key', ?), ('rsa_fingerprint', ?)",
			array($public, $private, $fingerprint));
	}
}

/**
 * Expires persistent authentication tokens and reloads permissions for users who are members of
 * the changed group. Used as part of Cacti's lib functionality.
 *
 * @param int $group_id ID of the group whose user permissions changed.
 *
 * @return void No value is returned.
 */
function reset_group_perms($group_id) {
	$users = array_rekey(db_fetch_assoc_prepared('SELECT user_id
		FROM user_auth_group_members
		WHERE group_id = ?',
		array($group_id)), 'user_id', 'user_id');

	if (cacti_sizeof($users)) {
		$user_ids     = array_values($users);
		$placeholders = implode(',', array_fill(0, cacti_sizeof($user_ids), '?'));

		db_execute_prepared("DELETE FROM user_auth_cache
			WHERE user_id IN ($placeholders)",
			$user_ids);

		db_execute_prepared("DELETE FROM user_auth_row_cache
			WHERE user_id IN ($placeholders)",
			$user_ids);

		db_execute_prepared("UPDATE user_auth
			SET reset_perms=FLOOR(RAND() * 4294967295) + 1
			WHERE id IN ($placeholders)",
			$user_ids);
	}
}

/**
 * Expires persistent authentication tokens and reloads permissions for a user. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $user_id ID of the user whose permissions changed.
 *
 * @return void No value is returned.
 */
function reset_user_perms($user_id) {
	db_execute_prepared('DELETE FROM user_auth_cache WHERE user_id = ?', array($user_id));
	db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ?', array($user_id));

	db_execute_prepared('UPDATE user_auth
		SET reset_perms=FLOOR(RAND() * 4294967295) + 1
		WHERE id = ?',
		array($user_id));

	/* the command line has no session to refresh */
	if (isset($_SESSION['sess_user_id']) && $user_id == $_SESSION['sess_user_id']) {
		auth_clear_session_caches();
	}
}

/**
 * Checks to see if the admin has changed users permissions. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $user_id The id of the current user.
 *
 * @return bool True if still valid, false otherwise.
 */
function is_user_perms_valid($user_id) {
	global $config;

	static $valid = null;
	static $key   = null;

	if ($valid === null && cacti_version_compare($config['cacti_db_version'], '1.0.0', '>=')) {
		$key = db_fetch_cell_prepared('SELECT reset_perms
			FROM user_auth
			WHERE id = ?',
			array($user_id));
	}

	if (isset($_SESSION['sess_user_perms_key'])) {
		if ($key != $_SESSION['sess_user_perms_key']) {
			$valid = false;
		} else {
			$valid = true;
		}
	} else {
		$valid = true;
	}

	$_SESSION['sess_user_perms_key'] = $key;

	return $valid;
}

/**
 * Checks whether the user chose Logout Everywhere after the current session
 * signed in. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The id of the current user.
 *
 * @return bool True if the session must end, otherwise false.
 */
function auth_session_revoked($user_id) {
	/* the shared guest account can not use Logout Everywhere, so a mark kept from before it became the guest is ignored */
	if ((int) $user_id === (int) get_guest_account()) {
		return false;
	}

	$revoked = db_fetch_cell_prepared('SELECT value
		FROM settings_user
		WHERE user_id = ?
		AND name = ?',
		array($user_id, 'logout_everywhere'));

	return intval($revoked) > intval($_SESSION['sess_auth_time'] ?? 0);
}

/**
 * Checks whether a local account still has to change its password before it
 * may use Cacti. The answer comes from user_auth, not from the session, so it
 * holds for a session restored from a remember-me cookie as well as for the
 * session the sign in form started. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The id of the current user.
 *
 * @return bool True if the user must change the password first, otherwise false.
 */
function auth_password_change_pending($user_id) {
	if ((int) $user_id <= 0 || (int) $user_id === (int) get_guest_account()) {
		return false;
	}

	/* the same rule the sign in form applies: only a local account that may
	 * change its password is sent to the change password form */
	$pending = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM user_auth
		WHERE id = ?
		AND realm = 0
		AND must_change_password = 'on'
		AND password_change = 'on'",
		array($user_id));

	return intval($pending) > 0;
}

/**
 * Ends a request of a user who must change the password first. A page is
 * redirected to the change password form. A request for data is refused in
 * the format its caller reads, so it never receives the HTML of the form.
 * Used as part of Cacti's lib functionality.
 *
 * @param bool $json The page answers with JSON, as graph_json.php does.
 * @param bool $text The page answers with text, as graph_image.php does.
 *
 * @return void Ends the request.
 */
function auth_demand_password_change($json, $text) {
	global $config;

	$message   = __('You must change your password to access this area of Cacti.');
	$ajax      = is_page_ajax();
	$ajax_json = $ajax && strpos(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;

	if ($json || $ajax_json) {
		/* graph_json.php callers read the status from the reply, others need an HTTP error */
		if (!$json) {
			http_response_code(403);
		}

		print json_encode(
			array(
				'status'       => '403',
				'statusText'   => __('Password Change Required'),
				'responseText' => $message
			)
		);
	} elseif ($text) {
		print $message;
	} elseif ($ajax) {
		/* the page loader reloads the page on this marker, which leads to the form */
		print '<span style="display:none;">cactiRedirect</span>';
	} else {
		header('Location: ' . $config['url_path'] . 'auth_changepassword.php?ref=' . rawurlencode(validate_redirect_url($_SERVER['HTTP_REFERER'] ?? '', 'index.php')));
	}

	exit;
}

/**
 * Ends the sessions of a user that signed in before now, as Logout Everywhere does. Sessions
 * kept in files end at their next request through auth_session_revoked(), sessions kept in the
 * database are removed. The session making the request stays signed in when it belongs to the
 * user. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The id of the user whose sessions end.
 *
 * @return void No value is returned.
 */
function auth_revoke_user_sessions($user_id) {
	$now = (int) (microtime(true) * 1000000);
	$own = (int) ($_SESSION['sess_user_id'] ?? 0) === (int) $user_id;

	/* sessions kept in files cannot be listed, so each compares this mark with its sign in time */
	db_execute_prepared('REPLACE INTO settings_user
		(user_id, name, value)
		VALUES (?, ?, ?)',
		array($user_id, 'logout_everywhere', $now));

	reset_user_perms($user_id);

	if ($own) {
		$_SESSION['sess_auth_time'] = $now;

		/* the session making the request has seen the reset */
		$_SESSION['sess_user_perms_key'] = db_fetch_cell_prepared('SELECT reset_perms
			FROM user_auth
			WHERE id = ?',
			array($user_id));
	}

	db_execute_prepared('DELETE FROM sessions
		WHERE user_id = ?
		AND id != ?',
		array($user_id, $own ? session_id() : ''));
}

/**
 * Build a bcrypt hash that no password verifies against, at the cost that
 * password_hash(PASSWORD_DEFAULT) uses on this PHP, so verifying an unknown
 * user does the same work as verifying a hash stored at that cost. A hash
 * stored at a lower cost is still verified faster until the account next logs
 * in and is rehashed. No hashing is done here, as that would make the
 * unknown-user path slower than the real one.
 *
 * @return string A bcrypt-format string with a random salt and digest.
 */
function cacti_password_decoy_hash() {
	static $decoy = null;

	if ($decoy === null) {
		$alphabet = './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$body     = '';

		// 22 salt characters followed by 31 digest characters
		for ($i = 0; $i < 53; $i++) {
			$body .= $alphabet[random_int(0, 63)];
		}

		$decoy = sprintf('$2y$%02d$%s', PASSWORD_BCRYPT_DEFAULT_COST, $body);
	}

	return $decoy;
}

/**
 * If the secure function exists, verify against that first. If that checks fails or does not
 * exist, check against older md5 version. Used as part of Cacti's lib functionality.
 *
 * @param string $password Password to verify.
 * @param string $hash Current password hash.
 *
 * @return bool True if password hash matches, false otherwise.
 */
function compat_password_verify($password, $hash) {
	if (function_exists('password_verify')) {
		if (password_verify($password, $hash)) {
			return true;
		}
	}

	$md5 = md5($password);

	return compat_hash_equals($md5, $hash);
}

/**
 * Compatibility wrapper for hash_equals Uses native hash_equals when available, otherwise falls
 * back to a constant-time string comparison. Used as part of Cacti's lib functionality.
 *
 * @param string $known_string Expected string.
 * @param string $user_string User-provided string.
 *
 * @return bool True if strings are identical, false otherwise.
 */
function compat_hash_equals($known_string, $user_string) {
	if (function_exists('hash_equals')) {
		return hash_equals($known_string, $user_string);
	}

	// Fallback implementation for PHP < 5.6
	if (!is_string($known_string) || !is_string($user_string)) {
		return false;
	}

	$known_len = strlen($known_string);
	$user_len  = strlen($user_string);

	if ($known_len !== $user_len) {
		return false;
	}

	$result = 0;

	for ($i = 0; $i < $known_len; $i++) {
		$result |= ord($known_string[$i]) ^ ord($user_string[$i]);
	}

	return $result === 0;
}

/**
 * If the secure function exists, hash using that. If that does not exist, hash older md5 function
 * instead. Used as part of Cacti's lib functionality.
 *
 * @param string $password Password to hash.
 * @param string $algo Algorithm to use (PASSWORD_DEFAULT).
 * @param array $options Optional. An associative array of options. Refer to the `password_hash`
 *   documentation for supported options.
 *
 * @return bool True if password hash matches, false otherwise.
 */
function compat_password_hash($password, $algo, $options = array()) {
	if (function_exists('password_hash')) {
		// Check if options array has anything, only pass when required
		return (cacti_sizeof($options) > 0) ?
			password_hash($password, $algo, $options) :
			password_hash($password, $algo);
	}

	return md5($password);
}

/**
 * If the secure function exists, check hash using that. If that does not exist, return false as
 * md5 doesn't need a rehash. Used as part of Cacti's lib functionality.
 *
 * @param string $password Password to hash.
 * @param string $algo Algorithm to use (PASSWORD_DEFAULT).
 * @param array $options (optional) An associative array of options.
 *
 * @return bool True if password hash needs changing, false otherwise.
 */
function compat_password_needs_rehash($password, $algo, $options = array()) {
	if (function_exists('password_needs_rehash')) {
		// Check if options array has anything, only pass when required
		return (cacti_sizeof($options) > 0) ?
			password_needs_rehash($password, $algo, $options) :
			password_needs_rehash($password, $algo);
	}

	return true;
}

/**
 * Verify that the user account has some access to cacti. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $user The user id of the account to check.
 *
 * @return bool True if the user has access false otherwise.
 */
function auth_user_has_access($user) {
	$access = false;

	// See if they have access to any realms
	$realms = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM user_auth_realm
		WHERE user_id = ?',
		array($user['id']));

	if ($realms > 0) {
		return true;
	}

	// See if they have access to any group realms; a disabled group grants nothing
	$user_groups = db_fetch_assoc_prepared("SELECT uagm.group_id, uag.show_tree, uag.show_list, uag.show_preview
		FROM user_auth_group_members AS uagm
		INNER JOIN user_auth_group AS uag
		ON uag.id = uagm.group_id
		WHERE uagm.user_id = ?
		AND uag.enabled = 'on'",
		array($user['id']));

	if (cacti_sizeof($user_groups)) {
		foreach($user_groups as $g) {
			$realms = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM user_auth_group_realm
				WHERE group_id = ?',
				array($g['group_id']));

			if ($realms > 0) {
				return true;
			}
		}
	}

	// See if they have general graph access as a guest account
	if (read_config_option('guest_user') > 0) {
		if (!is_array($user_groups)) {
			$user_groups = array();
		}

		// Decide each view the way is_view_allowed() does. Group rights are stored
		// as 1 (defer), 2 (grant) and 3 (restrict), plus the legacy 'on'. A group
		// restriction wins, then a group grant, then the account's own checkbox.
		foreach (array('show_tree', 'show_list', 'show_preview') as $view) {
			$values = array_map('strval', array_column($user_groups, $view));

			if (in_array('3', $values, true)) {
				continue;
			}

			if (in_array('on', $values, true) || in_array('2', $values, true) || $user[$view] == 'on') {
				return true;
			}
		}
	}

	return false;
}

/**
 * Displays a custom error message to the browser that looks like the pre-defined error messages.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $message The actual text of the error message to display.
 *
 * @return void No value is returned.
 */
function auth_display_custom_error_message($message) {
	global $config;

	$auth_method = read_config_option('auth_method');

	if ($auth_method == 2) {
		$custom_message = read_config_option('basic_auth_fail_message');
	} else {
		$custom_message = '';
	}

	/* kill the session */
	cacti_cookie_logout();

	/* print error */
	print '<!DOCTYPE html>';
	print "<html lang='" . html_escape(CACTI_LOCALE) . "' dir='" . get_locale_direction() . "'>";
	print '<head>';

	html_common_header(__('Cacti Login Failure'));

	print '</head>';
	print '<body><center>';
	print '<div class="ui-state-error ui-corner-all" style="width:50%;margin-left:auto;margin-right:auto;margin-top:200px;padding:20px"><p>' . html_escape($message) . '</p><p>' . html_escape($custom_message) . '</p></div>';

	if ($auth_method != 2) {
		print '<div class="ui-corner-all" style="width:50%;margin:auto;padding:20px"><a href="index.php">' . __('Login Again') . '</a></div><script type="text/javascript" ' . CactiSecureHeaders::getNonceAttribute() . '>$(function() { $("a").button(); });</script>';
	}

	print '</center></body></html>';
}

/**
 * Overrides a freshly authenticated user's login_opts with the highest (MAX) login_opts
 * configured across their enabled groups, when any group sets one. A disabled group grants
 * nothing, so its login option is ignored too. Used as part of Cacti's lib functionality.
 *
 * @param array $user The user_auth row, which must include 'id' and 'login_opts'.
 *
 * @return array The same row, with 'login_opts' overridden if applicable.
 */
function auth_apply_group_login_opts($user) {
	if (db_table_exists('user_auth_group')) {
		$group_options = db_fetch_cell_prepared("SELECT MAX(uag.login_opts)
			FROM user_auth_group AS uag
			INNER JOIN user_auth_group_members AS uagm
			ON uag.id = uagm.group_id
			WHERE uagm.user_id = ?
			AND uag.enabled = 'on'
			AND uag.login_opts != 4",
			array($user['id']));

		if (!empty($group_options)) {
			$user['login_opts'] = $group_options;
		}
	}

	return $user;
}

/**
 * Provide default page re-direction when a user first logs in. Used as part of Cacti's lib
 * functionality.
 *
 * @param string|array $login_opts Optional array of user details.
 *
 * @return void No value is returned.
 */
function auth_login_redirect($login_opts = '') {
	global $config;

	if ($login_opts == '') {
		$login_opts = db_fetch_cell_prepared('SELECT login_opts
			FROM user_auth
			WHERE id = ?',
			array($_SESSION['sess_user_id']));
	}

	$newtheme = false;
	if (user_setting_exists('selected_theme', $_SESSION['sess_user_id']) && read_config_option('selected_theme') != read_user_setting('selected_theme')) {
		unset($_SESSION['selected_theme']);
		$newtheme = true;
	}

	// Decide what to do with an authenticated user
	switch ($login_opts) {
		case '1': /* referer */
			/**
			 * because we use plugins, we can't redirect back to graph_view.php if they don't
			 * have console access
			 */
			if (isset($_SERVER['REDIRECT_URL'])) {
				$redirect_url = $_SERVER['REDIRECT_URL'];

				if (isset($_SERVER['REDIRECT_QUERY_STRING'])) {
					$redirect_url .= '?' . $_SERVER['REDIRECT_QUERY_STRING'];
				}

				$referer = validate_redirect_url($redirect_url);

				cacti_log(sprintf("DEBUG: Referer from REDIRECT_URL with Value: '%s', Effective: '%s'", $_SERVER['REDIRECT_URL'], $referer), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
			} elseif (isset($_SERVER['HTTP_REFERER'])) {
				$referer = validate_redirect_url($_SERVER['HTTP_REFERER']);

				if (auth_basename($referer) == 'logout.php') {
					$referer = $config['url_path'] . 'index.php';
				} elseif (strpos($referer, $config['url_path']) === false) {
					if (!is_realm_allowed(8)) {
						$referer = $config['url_path'] . 'graph_view.php' . ($newtheme ? '?newtheme=1':'');
					} else {
						$referer = $config['url_path'] . 'index.php' . ($newtheme ? '?newtheme=1':'');
					}
				}

				cacti_log(sprintf("DEBUG: Referer from HTTP_REFERER with Value: '%s', Effective: '%s'", $_SERVER['HTTP_REFERER'], $referer), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
			} elseif (isset($_SERVER['REQUEST_URI'])) {
				$referer = sanitize_uri($_SERVER['REQUEST_URI']);

				if (auth_basename($referer) == 'logout.php') {
					$referer = $config['url_path'] . 'index.php';
				}

				cacti_log(sprintf("DEBUG: Referer from REQUEST_URI with Value: '%s', Effective: '%s'", $_SERVER['REQUEST_URI'], $referer), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
			} else {
				$referer = $config['url_path'] . 'index.php';

				cacti_log(sprintf("DEBUG: Referer Short Circuit to '%s'", 'index.php'), false, 'AUTH', POLLER_VERBOSITY_DEBUG);
			}

			$referer .= ($newtheme ? (strpos($referer, '?') === false ? '?':'&') . 'newtheme=1':'');

			/* Strip out the login from the referer if present */
			$referer  = str_replace('?action=login', '', $referer);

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
		case '2': /* default console page */
			if (!is_realm_allowed(8)) {
				header('Location: ' . $config['url_path'] . 'graph_view.php' . ($newtheme ? '?newtheme=1':''));
			} else {
				header('Location: ' . $config['url_path'] . 'index.php' . ($newtheme ? '?newtheme=1':''));
			}

			break;
		case '3': /* default graph page */
			header('Location: ' . $config['url_path'] . 'graph_view.php' . ($newtheme ? '?newtheme=1':''));

			break;
		default:
			api_plugin_hook_function('login_options_navigate', $login_opts);
	}

	exit;
}

/**
 * Provides a URL-knowledgeable basename function. Used as part of Cacti's lib functionality.
 *
 * @param string $referer A URL that will included a basename.
 *
 * @return string The file name without the arguments.
 */
function auth_basename($referer) {
	$parts = explode('?', $referer);

	return basename($parts[0]);
}

/**
 * Creates a new user account from a template account if there is an error that would block login,
 * the function set's the globals error and error_msg to inform the caller not to proceed with the
 * login. in special cases, such as basic auth, the function will print out a custom error message
 * and exit. Used as part of Cacti's lib functionality.
 *
 * @param string $username The username to use for the copy.
 * @param int $realm The login realm to use for the copy.
 *
 * @return array|void The copied new user account details or void on exit.
 */
function auth_login_create_user_from_template($username, $realm) {
	global $error, $error_msg;

	cacti_log("NOTE: User '" . $username . "' does not exist, copying template user", false, 'AUTH');

	$user = array();

	$user_template = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE id = ?',
		array(get_template_account($username)));

	/* check that template user exists */
	if (!empty($user_template)) {
		if ($realm == 3) { // This is an ldap login
			/* get user CN*/
			$cn_full_name = read_config_option('cn_full_name');
			$cn_email     = read_config_option('cn_email');

			if ($cn_full_name != '' || $cn_email != '') {
				$ldap_cn_search_response = cacti_ldap_search_cn($username, array($cn_full_name, $cn_email));

				if (isset($ldap_cn_search_response['cn'])) {
					$data_override = array();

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
					$ldap_response = (isset($ldap_cn_search_response[0]) ? $ldap_cn_search_response[0] : '(no response given)');
					$ldap_code     = (isset($ldap_cn_search_response['error_num']) ? $ldap_cn_search_response['error_num'] : '(no code given)');

					cacti_log('LOGIN: Email Address and Full Name fields not found, reason: ' . $ldap_response . 'code: ' . $ldap_code, false, 'AUTH');

					user_copy($user_template['username'], $username, $user_template['realm'], $realm);
				}
			} else {
				user_copy($user_template['username'], $username, $user_template['realm'], $realm);
			}
		} else {
			user_copy($user_template['username'], $username, $user_template['realm'], $realm);
		}

		/* requery newly created user */
		$user = db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE username = ?
			AND realm = ?',
			array($username, $realm));
	} else {
		/* error */
		$error     = true;
		$error_msg = __('Access Denied!  Template user id %s does not exist.  Please contact your Administrator.', read_config_option('user_template'));

		cacti_log("LOGIN FAILED: Template user id '" . read_config_option('user_template') . "' does not exist.", false, 'AUTH');

		if (read_config_option('auth_method') == 2) {
			auth_display_custom_error_message($error_msg);
			exit;
		}
	}

	return $user;
}

/**
 * Attempts to switch Cacti from No Authentication to Local authentication, or generate an error
 * on failure through the globals error, and error_msg. Used as part of Cacti's lib functionality.
 *
 * @param int $auth_method The current auth method.
 *
 * @return bool Returns false on failure to set user account, otherwise redirects.
 */
function check_reset_no_authentication($auth_method) {
	// No Authentication mode has been removed. If a legacy configuration still
	// has auth_method set to 0, migrate it to Builtin Authentication without
	// granting a session or clearing the admin password, so a normal login is
	// required (GHSA-69vw-qxxv-p8w2).
	if ($auth_method == 0) {
		set_config_option('auth_method', 1, true);
	}
}

/**
 * Perform a safe authentication state transition. Regenerates the session ID to prevent fixation,
 * checks the lockout table, rotates the remember-me cookie if present, and logs the transition
 * reason for audit purposes. Call this at privilege-level changes: login, role switch, password
 * change, or sudo-style elevation. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The user ID undergoing the transition.
 * @param string $reason Short label for audit log (e.g. 'login', 'role_switch').
 *
 * @return bool True if the transition succeeded, false if the user is locked out.
 */
function cacti_auth_transition($user_id, $reason = 'login') {
	/* read the account as the session is bound, so one locked or disabled since its
	   credential or cookie was checked is not let in */
	$account = db_fetch_row_prepared('SELECT locked, enabled
		FROM user_auth
		WHERE id = ?',
		array($user_id));

	if (!cacti_sizeof($account) || $account['locked'] == 'on' || $account['enabled'] != 'on') {
		cacti_log('SECURITY: auth transition blocked for unavailable, locked or disabled user: ' . $user_id . ' reason: ' . $reason, false, 'AUTH');

		return false;
	}

	/* regenerate session ID to prevent fixation */
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_regenerate_id(true);
	}

	/* compared with the time of a later Logout Everywhere */
	$_SESSION['sess_auth_time'] = (int) (microtime(true) * 1000000);

	/* invalidate cached permissions so fresh checks occur */
	kill_session_var('sess_user_realms');
	kill_session_var('sess_tree_perms');
	kill_session_var('sess_user_config_array');
	kill_session_var('sess_config_array');

	/* the theme and language cached before sign-in belong to no user */
	kill_session_var('selected_theme');
	kill_session_var('sess_user_language');

	cacti_log('NOTE: auth transition completed for user ' . $user_id . ' reason=' . $reason, false, 'AUTH', POLLER_VERBOSITY_MEDIUM);

	return true;
}

/**
 * Rotate CSRF token by regenerating the session. Call at privilege boundaries (login, role
 * change, sensitive form post) to prevent session fixation and CSRF token reuse. Also refreshes
 * the remember-me cookie when present. Used as part of Cacti's lib functionality.
 *
 * @param string $reason Reason for the rotation (logged at medium verbosity).
 *
 * @return void No value is returned.
 */
function cacti_csrf_rotate($reason = 'boundary') {
	cacti_session_regenerate();

	if (isset($_SESSION['sess_user_id'])) {
		$user_id = $_SESSION['sess_user_id'];

		/* the cookie names the realm of the account, which check_auth_cookie() matches */
		if (isset($_COOKIE['cacti_remembers'])) {
			$user = db_fetch_row_prepared('SELECT id, realm
				FROM user_auth
				WHERE id = ?',
				array($user_id));

			if (cacti_sizeof($user)) {
				set_auth_cookie($user);
			}
		}

		if (read_config_option('log_verbosity') >= POLLER_VERBOSITY_MEDIUM) {
			cacti_log("AUTH: CSRF rotate for user $user_id ($reason)", false, 'AUTH');
		}
	}
}



/**
 * Returns true iff the given user has ownership or admin-level access to a specific resource row.
 * Root-cause mitigation for IDOR (Insecure Direct Object Reference) bugs: endpoints that accept a
 * resource ID from the request and act on it without checking that the current user is allowed to
 * touch that row. Applies to: GHSA-8p2f-6jvx-j75j (Reports IDOR — any authenticated user can
 * modify reports owned by other users) The helper is intentionally strict: - unknown
 * resource_type returns false (fail closed) - a user who is not the owner AND not a system admin
 * returns false - missing resource row returns false (don't leak existence) Extend by adding a
 * new case to the resource-type switch below; the same ownership predicate then applies to every
 * endpoint that calls this helper. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The id of the acting user (from $_SESSION[SESS_USER_ID]).
 * @param int $resource_id The id of the row being acted on.
 * @param string $resource_type A short string naming the resource (e.g. 'reports').
 *
 * @return bool True if the user may act on the resource, false otherwise.
 */
function cacti_authorize_resource($user_id, $resource_id, $resource_type) {
	$user_id     = (int) $user_id;
	$resource_id = (int) $resource_id;

	if ($user_id <= 0 || $resource_id <= 0) {
		return false;
	}

	/* a tree that no longer exists can not be changed by anyone, so a stale form can not recreate it */
	if ($resource_type === 'graph_tree') {
		$tree_owner = db_fetch_cell_prepared('SELECT user_id
			FROM graph_tree
			WHERE id = ?',
			array($resource_id)
		);

		if ($tree_owner === false || $tree_owner === null) {
			return false;
		}
	}

	// Admins bypass ownership for any resource they can reach via realm perms.
	if (cacti_authorize_is_admin($user_id)) {
		return true;
	}

	switch ($resource_type) {
		case 'reports':
			// Reports admins (realm 21) manage any report row.
			if (cacti_authorize_has_realm($user_id, 21)) {
				return true;
			}

			$owner = db_fetch_cell_prepared('SELECT user_id
				FROM reports
				WHERE id = ?',
				array($resource_id)
			);

			return $owner !== false && $owner !== null && (int) $owner === $user_id;

		case 'report_item':
			// Item ownership follows the parent report row.
			if (cacti_authorize_has_realm($user_id, 21)) {
				return true;
			}

			$owner = db_fetch_cell_prepared('SELECT r.user_id
				FROM reports_items AS ri
				INNER JOIN reports AS r
				ON ri.report_id = r.id
				WHERE ri.id = ?',
				array($resource_id)
			);

			return $owner !== false && $owner !== null && (int) $owner === $user_id;

		case 'graph_tree':
			// Tree managers (realm 4, tree.php) manage every tree, as they always have.
			return cacti_authorize_has_realm($user_id, 4) || (int) $tree_owner === $user_id;

		case 'settings_user':
			// Users may only read/write their own settings row.
			return $resource_id === $user_id;

		default:
			// Unknown type — fail closed. Extend this function to opt in.
			return false;
	}
}

/**
 * Returns true iff the user is assigned the given realm_id through user_auth_realm or via group
 * membership. Helper for cacti_authorize_resource to express "admins of this resource class
 * bypass ownership". Realm ids are the fixed values in user_auth_realm_subrealm (21 = reports, 1
 * = system admin, etc). Used as part of Cacti's lib functionality.
 *
 * @param mixed $user_id The user ID.
 * @param mixed $realm_id The realm ID.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_authorize_has_realm($user_id, $realm_id) {
	static $realm_cache = array();

	$user_id  = (int) $user_id;
	$realm_id = (int) $realm_id;
	$key      = $user_id . ':' . $realm_id;

	if (isset($realm_cache[$key])) {
		return $realm_cache[$key];
	}

	/* a disabled group grants no realms */
	$has = (bool) db_fetch_cell_prepared("SELECT 1
		FROM user_auth_realm
		WHERE user_id = ?
		AND realm_id = ?
		UNION
		SELECT 1
		FROM user_auth_group_realm AS ugr
		INNER JOIN user_auth_group_members AS ugm
		ON ugm.group_id = ugr.group_id
		INNER JOIN user_auth_group AS uag
		ON uag.id = ugr.group_id
		WHERE ugm.user_id = ?
		AND ugr.realm_id = ?
		AND uag.enabled = 'on'
		LIMIT 1",
		array($user_id, $realm_id, $user_id, $realm_id)
	);

	$realm_cache[$key] = $has;

	return $has;
}

/**
 * Returns true iff the user holds the system admin realm (realm 1 in Cacti's user_auth_realm
 * table). Cached per-request to avoid hammering the DB on hot paths. Intentionally a private
 * helper — callers should use cacti_authorize_resource() which consults this internally. Used
 * as part of Cacti's lib functionality.
 *
 * @param int $user_id The user ID.
 *
 * @return mixed Bool.
 */
function cacti_authorize_is_admin($user_id) {
	static $admin_cache = array();

	$user_id = (int) $user_id;

	if (isset($admin_cache[$user_id])) {
		return $admin_cache[$user_id];
	}

	$is_admin = (bool) db_fetch_cell_prepared('SELECT 1
		FROM user_auth_realm
		WHERE user_id = ?
		AND realm_id = 1',
		array($user_id)
	);

	$admin_cache[$user_id] = $is_admin;

	return $is_admin;
}

/**
 * Returns true when an automation rule field targets a sensitive host SNMP credential column.
 *
 * @param string|null $field Field name, optionally prefixed with a table alias.
 *
 * @return bool
 */
function cacti_automation_is_sensitive_host_field($field) {
	static $sensitive_host_columns = array(
		'snmp_community',
		'snmp_username',
		'snmp_password',
		'snmp_auth_protocol',
		'snmp_priv_passphrase',
		'snmp_priv_protocol',
		'snmp_context',
		'snmp_engine_id',
	);

	$normalized = strtolower(trim((string) $field));
	$position   = strrpos($normalized, '.');
	$column     = ($position !== false) ? substr($normalized, $position + 1) : $normalized;

	return in_array($column, $sensitive_host_columns, true);
}
