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

if (!defined('CACTI_PHP_SNMP')) {
	define('CACTI_PHP_SNMP', false);
}
if (!function_exists('cacti_strtolower')) {
	function cacti_strtolower(string $string) : string {
		return strtolower($string);
	}
}

require_once dirname(__DIR__, 2) . '/lib/snmp.php';
require_once dirname(__DIR__, 2) . '/lib/ping.php';

test('snmp_format_agent formats unbracketed IPv6, udp6:, and %zone link-local addresses properly', function (): void {
	Assert::assertSame('[2001:db8::1]:161', snmp_format_agent('2001:db8::1', 161));
	Assert::assertSame('[fe80::1%eth0]:161', snmp_format_agent('fe80::1%eth0', 161));
	Assert::assertSame('udp6:[2001:db8::1]:161', snmp_format_agent('udp6:2001:db8::1', 161));
	Assert::assertSame('udp6:[2001:db8::a]:1161', snmp_format_agent('udp6:2001:db8::a', 1161));
	Assert::assertSame('tcp6:[2001:db8::1]:1161', snmp_format_agent('tcp6:[2001:db8::1]:1161', 161));
});

test('NetPing::strip_ip_address strips bare bracketed IPv6 and uppercase transport prefixes', function (): void {
	$ping = new Net_Ping();
	Assert::assertSame('2001:db8::1', $ping->strip_ip_address('[2001:db8::1]'));
	Assert::assertSame('2001:db8::1', $ping->strip_ip_address('[2001:db8::1]:161'));
	Assert::assertSame('2001:db8::1', $ping->strip_ip_address('UDP6:[2001:db8::1]:161'));
	Assert::assertSame('2001:db8::1', $ping->strip_ip_address('TCP6:[2001:db8::1]:161'));
});

test('remote_agent.php uses inet_pton for IPv6 canonical comparison', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/remote_agent.php');
	Assert::assertIsString($src);
	Assert::assertStringContainsString('inet_pton($poller_host)', $src);
});
