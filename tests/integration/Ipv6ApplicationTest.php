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

declare(strict_types = 1);

use PHPUnit\Framework\Assert;

if (!defined('CACTI_PHP_SNMP')) {
	define('CACTI_PHP_SNMP', false);
}

if (!function_exists('cacti_strtolower')) {
	function cacti_strtolower(string $string) : string {
		return strtolower($string);
	}
}

if (!function_exists('cacti_escapeshellarg')) {
	function cacti_escapeshellarg(string $string, bool $quote = true) : string {
		return escapeshellarg($string);
	}
}

if (!function_exists('cacti_escapeshellarg_cmd')) {
	function cacti_escapeshellarg_cmd(string $string, bool $quote = true, bool $strip = false) : string {
		return escapeshellarg($string);
	}
}

require_once dirname(__DIR__, 2) . '/lib/snmp.php';
require_once dirname(__DIR__, 2) . '/lib/ping.php';

test('SNMP target formatter and Net_Ping strip_ip_address interoperate across IPv6 transports', function (): void {
	$agent  = snmp_format_agent('2001:db8::5', 1161);
	$target = snmp_format_target('2001:db8::5', 1161);

	Assert::assertSame('[2001:db8::5]:1161', $agent);
	Assert::assertSame("'udp6:[2001:db8::5]:1161'", $target);

	$ping = new Net_Ping();
	Assert::assertSame('2001:db8::5', $ping->strip_ip_address($agent));
	Assert::assertSame('2001:db8::5', $ping->strip_ip_address(trim($target, "'")));
});
