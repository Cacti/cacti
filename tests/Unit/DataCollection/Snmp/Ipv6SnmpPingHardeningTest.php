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

if (!defined('CACTI_PHP_SNMP')) {
	define('CACTI_PHP_SNMP', false);
}

if (!function_exists('cacti_strtolower')) {
	function cacti_strtolower(string $string) : string {
		return strtolower($string);
	}
}

require_once dirname(__DIR__, 4) . '/lib/snmp.php';
require_once dirname(__DIR__, 4) . '/lib/ping.php';

test('snmp_format_agent formats unbracketed IPv6, udp6:, and %zone link-local addresses properly', function (string $host, int $port, string $agent): void {
	expect(snmp_format_agent($host, $port))->toBe($agent);
})->with([
	'unbracketed'        => ['2001:db8::1', 161, '[2001:db8::1]:161'],
	'link-local zone'    => ['fe80::1%eth0', 161, '[fe80::1%eth0]:161'],
	'udp6 transport'     => ['udp6:2001:db8::1', 161, 'udp6:[2001:db8::1]:161'],
	'udp6 and a port'    => ['udp6:2001:db8::a', 1161, 'udp6:[2001:db8::a]:1161'],
	'already formatted'  => ['tcp6:[2001:db8::1]:1161', 161, 'tcp6:[2001:db8::1]:1161'],
]);

test('NetPing::strip_ip_address strips bare bracketed IPv6 and uppercase transport prefixes', function (string $address, string $stripped): void {
	expect((new Net_Ping())->strip_ip_address($address))->toBe($stripped);
})->with([
	['[2001:db8::1]', '2001:db8::1'],
	['[2001:db8::1]:161', '2001:db8::1'],
	['UDP6:[2001:db8::1]:161', '2001:db8::1'],
	['TCP6:[2001:db8::1]:161', '2001:db8::1'],
	['TCP:192.0.2.1', '192.0.2.1'],
	['udp:192.0.2.1', '192.0.2.1'],
	['192.0.2.1', '192.0.2.1'],
]);
