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

namespace Cacti\Auth;

final class PasswordChangePolicy {
	/**
	 * Determine whether an account must change its password before it may use
	 * Cacti. The sign-in form, every authenticated request and the
	 * remember-me cookie share this rule.
	 *
	 * Only a local account that may change its password can use the change
	 * password form. A local account can also sign in on a site that uses LDAP
	 * or login providers, so the realm of the account decides, not the method
	 * of the site. Basic authentication never sends a user to the form.
	 *
	 * Both columns can be NULL. As on the form itself, only 'on' counts.
	 *
	 * @param array<string, mixed> $user        The user_auth row of the account
	 * @param int                  $auth_method Active Cacti authentication method
	 */
	public static function isPending(array $user, int $auth_method) : bool {
		return $auth_method !== AUTH_METHOD_BASIC
			&& (int) ($user['realm'] ?? 0)           === 0
			&& ($user['must_change_password'] ?? '') === 'on'
			&& ($user['password_change'] ?? '')      === 'on';
	}
}
