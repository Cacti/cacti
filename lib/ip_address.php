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

function is_ipaddress($ip_address = '') {
	if (!is_string($ip_address) || $ip_address === '') {
		return false;
	}

	/* Strip IPv6 Scope ID (Zone Index) for validation, as
	   filter_var rejects valid link-local addresses like fe80::1%eth0.
	   The zone is an interface name or number on an IPv6 address. */
	$clean_ip = $ip_address;
	$has_zone = false;
	if (strpos($clean_ip, '%') !== false) {
		$parts = explode('%', $clean_ip, 2);
		$clean_ip = $parts[0];
		if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $parts[1]) !== 1) {
			return false;
		}
		$has_zone = true;
	}

	/* check for ipv4/v6 */
	if (function_exists('filter_var')) {
		$flags = $has_zone ? FILTER_FLAG_IPV6 : 0;
		if (filter_var($clean_ip, FILTER_VALIDATE_IP, $flags) !== false) {
			return true;
		} else {
			return false;
		}
	} elseif (@inet_pton($clean_ip) !== false) {
		if ($has_zone && strpos($clean_ip, ':') === false) {
			return false;
		}
		return true;
	} else {
		return false;
	}
}
