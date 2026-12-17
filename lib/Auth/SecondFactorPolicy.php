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

final class SecondFactorPolicy {
	/** Minutes used when the stored Token Lifetime is not a positive number */
	private const FALLBACK_MINUTES = 60;

	/**
	 * Read the Token Lifetime setting, which is stored in minutes.
	 *
	 * @param mixed $setting The stored secpass_2fatime value
	 *
	 * @return int The lifetime in seconds
	 */
	public static function lifetime(mixed $setting) : int {
		$minutes = (int) $setting;

		return ($minutes > 0 ? $minutes : self::FALLBACK_MINUTES) * 60;
	}

	/**
	 * Determine whether a second factor verification has ended. Every
	 * authenticated request and the token page share this rule. If only one of
	 * them ended a verification, they would redirect to each other.
	 *
	 * The token page stores true for an account without a second factor. That
	 * records no time, so it counts as ended, and the next request either
	 * records the time or asks for the token.
	 *
	 * @param mixed $verified The time of the verification kept in the session
	 * @param int   $lifetime The lifetime in seconds
	 * @param int   $now      The current time
	 */
	public static function isExpired(mixed $verified, int $lifetime, int $now) : bool {
		return (int) $verified < $now - $lifetime;
	}
}
