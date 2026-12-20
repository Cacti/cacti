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

final class PasswordResetPolicy {
	/**
	 * Determine whether the text typed on the password reset page can name an
	 * account: an e-mail address, or the characters User Management accepts in
	 * a user name. The page answers the same way in either case, so the reply
	 * does not tell which names exist.
	 *
	 * @param string $identity The user name or e-mail address as typed
	 */
	public static function acceptsIdentity(string $identity) : bool {
		return filter_var($identity, FILTER_VALIDATE_EMAIL) !== false
			|| preg_match('/^[A-Za-z0-9._\\\\@ -]+$/D', $identity) === 1;
	}
}
