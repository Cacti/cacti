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

declare(strict_types=1);

use PHPUnit\Framework\Assert;

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}
if (!defined('POLLER_VERBOSITY_HIGH')) {
	define('POLLER_VERBOSITY_HIGH', 4);
}
if (!function_exists('read_config_option')) {
	function read_config_option(string $name, bool $force = false) : mixed {
		return '';
	}
}
if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof(mixed $item) : int {
		return is_array($item) || $item instanceof Countable ? count($item) : 0;
	}
}
if (!function_exists('cacti_log')) {
	function cacti_log(string $string, bool $output = false, string $environ = 'AUTH', int $level = 0) : void {
	}
}
if (!function_exists('__')) {
	function __(string $text) : string {
		return $text;
	}
}

require_once dirname(__DIR__, 2) . '/lib/ldap.php';

test('Ldap instance and BuildServerUri execute cleanly for IPv6 and pre-schemed hosts', function (): void {
	$ldap = new Ldap();
	$ldap->host       = '2001:db8::10';
	$ldap->port       = 389;
	$ldap->port_ssl   = 636;
	$ldap->encryption = 1;
	$ldap->cn         = ['displayName'];
	Assert::assertSame('ldaps://[2001:db8::10]:636', Ldap::BuildServerUri($ldap->host, (int) $ldap->port, (int) $ldap->port_ssl, (int) $ldap->encryption));
});
