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

/*
 * Issue #9343: PHP's SNMP extension does not parse a Net-SNMP transport prefix,
 * so udp: and udp6: are dropped before the target is given to ext-snmp, and
 * tcp: and tcp6: (which the extension cannot express) are routed to the binary.
 */
test('ext-snmp target drops a udp/udp6 prefix and never repeats the port', function (string $host, int $port, string $expected) : void {
	expect(snmp_format_native_agent($host, $port))->toBe($expected);
})->with([
	'udp6 loopback with port'     => ['udp6:[::1]:1161', 1161, '[::1]:1161'],
	'udp6 documentation address'  => ['udp6:[2001:db8::1]:1161', 1161, '[2001:db8::1]:1161'],
	'udp6 bracketed, no port'     => ['udp6:[2001:db8::1]', 1161, '[2001:db8::1]:1161'],
	'udp host with port'          => ['udp:localhost:1161', 1161, 'localhost:1161'],
	'udp host, configured port'   => ['udp:localhost', 1161, 'localhost:1161'],
	'bracketed without prefix'    => ['[::1]:1161', 1161, '[::1]:1161'],
	'plain host unchanged'        => ['localhost', 161, 'localhost'],
]);

test('only tcp: and tcp6: hosts need the Net-SNMP binary', function (string $host, bool $binary) : void {
	expect(snmp_host_requires_binary($host))->toBe($binary);

	if ($binary) {
		expect(snmp_get_method('get', 2, php_snmp: true, hostname: $host))->toBe(SNMP_METHOD_BINARY);
	}
})->with([
	'tcp'         => ['tcp:localhost', true],
	'tcp6'        => ['tcp6:[::1]:1161', true],
	'tcp upper'   => ['TCP:localhost', true],
	'udp'         => ['udp:localhost', false],
	'udp6'        => ['udp6:[::1]:1161', false],
	'bracketed'   => ['[::1]:1161', false],
	'plain'       => ['localhost', false],
]);

test('every procedural ext-snmp call builds its target with snmp_format_native_agent', function () : void {
	// CACTI_PHP_SNMP is off in the unit tests, so the calls cannot be driven
	// directly: inspect the target each ext-snmp call is given instead.
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/snmp.php');

	preg_match_all('/@(snmp(?:2_|3_)?(?:get|getnext)|snmprealwalk|snmp2_real_walk)\(([^,]*),/', $source, $matches);

	// get, getnext and get_raw (v1, v2c, v3) plus the v1 and v2c walk
	expect(count($matches[2]))->toBeGreaterThanOrEqual(11);

	foreach ($matches[2] as $i => $target) {
		// get_multi builds $agent once, asserted below
		expect($target === '$agent' || str_starts_with($target, 'snmp_format_native_agent('))->toBeTrue("{$matches[1][$i]}() target: {$target}");
	}

	expect($source)->toContain('$agent       = snmp_format_native_agent($hostname, $port);');
});
