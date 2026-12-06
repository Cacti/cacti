<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * IPv6 devices and pollers: the Net-SNMP target keeps an explicit transport
 * and port, a data query value that PHP cannot pack keeps its text, and the
 * remote agent matches a poller address by value. The unchanged production
 * functions run here, with the remote agent's database, DNS and log calls
 * answered by the test.
 */

namespace Ipv6TargetsTest;

global $config;

$config = array(
	'base_path'        => dirname(__DIR__, 3),
	'include_path'     => dirname(__DIR__, 3) . '/include',
	'cacti_server_os'  => 'unix',
	'php_snmp_support' => false,
);

if (!defined('CACTI_ESCAPE_CHARACTER')) {
	define('CACTI_ESCAPE_CHARACTER', '"');
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

require_once dirname(__DIR__, 3) . '/lib/functions.php';
require_once dirname(__DIR__, 3) . '/lib/snmp.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function db_fetch_assoc($sql, $log = true, $conn = false) {
	return array_map(function ($host) {
		return array('hostname' => $host);
	}, $GLOBALS['ipv6_targets_pollers']);
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['ipv6_targets_log'][] = $message;

	return true;
}

function gethostbyaddr($ip) {
	return $GLOBALS['ipv6_targets_ptr'];
}

function dns_get_record($hostname, $type) {
	return $GLOBALS['ipv6_targets_forward'];
}

function remote_agent_auth_cache_get($key) {
	return null;
}

function remote_agent_auth_cache_set($key, $value, $ttl = 30) {
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/data_query.php', 'data_query_shorten_ip', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/remote_agent.php', 'remote_agent_same_address', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/remote_agent.php', 'remote_client_authorized', __NAMESPACE__);

function authorized($pollers, $client, $ptr = false, $forward = array()) {
	$server = $_SERVER;

	$GLOBALS['ipv6_targets_pollers'] = array_merge(array('127.0.0.1'), $pollers);
	$GLOBALS['ipv6_targets_ptr']     = $ptr;
	$GLOBALS['ipv6_targets_forward'] = $forward;
	$GLOBALS['ipv6_targets_log']     = array();

	try {
		$_SERVER['REMOTE_ADDR'] = $client;

		return remote_client_authorized();
	} finally {
		$_SERVER = $server;
	}
}

test('the Net-SNMP target brackets IPv6 once and keeps an explicit transport and port', function ($host, $port, $expected) {
	expect(\snmp_format_target($host, $port))->toBe($expected);
})->with([
	'bare IPv6'                  => ['2001:db8::1', 161, "'udp6:[2001:db8::1]:161'"],
	'bracketed IPv6'             => ['[2001:db8::1]', 1161, "'udp6:[2001:db8::1]:1161'"],
	'tcp6 with its own port'     => ['tcp6:[2001:db8::1]:1161', 161, "'tcp6:[2001:db8::1]:1161'"],
	'udp6 with its own port'     => ['udp6:[2001:db8::1]:1161', 161, "'udp6:[2001:db8::1]:1161'"],
	'udp6 without brackets'      => ['udp6:2001:db8::1', 1161, "'udp6:[2001:db8::1]:1161'"],
	'unix socket'                => ['unix:/var/run/snmpd.sock', 161, "'unix:/var/run/snmpd.sock'"],
	'tcp host, configured port'  => ['tcp:device.example', 1161, "'tcp:device.example:1161'"],
	'tcp host, default port'     => ['tcp:device.example', 161, "'tcp:device.example'"],
	'zone index'                 => ['fe80::1%eth0', 161, "'udp6:[fe80::1%eth0]:161'"],
]);

test('a data query address is shortened only when PHP can pack it', function ($ip_value, $expected) {
	expect(data_query_shorten_ip($ip_value, 'RAW'))->toBe($expected);
})->with([
	'IPv4'                    => ['192.0.2.1', '192.0.2.1'],
	'full IPv6'               => ['2001:0db8:0000:0000:0000:0000:0000:0001', '2001:db8::1'],
	'link-local with a zone'  => ['fe80::1%eth0', 'RAW'],
	'not an address'          => ['device.example', 'RAW'],
]);

test('a peer at a configured poller address is authorized without DNS', function ($poller, $client) {
	expect(authorized(array($poller), $client))->toBeTrue();
})->with([
	'IPv4'                         => ['192.0.2.5', '192.0.2.5'],
	'IPv6 written in full'         => ['2001:db8::5', '2001:0db8:0000:0000:0000:0000:0000:0005'],
	'IPv6 configured in full'      => ['2001:0DB8:0:0:0:0:0:5', '2001:db8::5'],
	'IPv4-mapped written two ways' => ['::ffff:192.0.2.5', '::ffff:c000:205'],
]);

test('a peer at any other address is refused', function ($poller, $client) {
	expect(authorized(array($poller), $client))->toBeFalse()
		->and($GLOBALS['ipv6_targets_log'])->toContain("Unauthorized remote agent access attempt from $client");
})->with([
	'other IPv6'                    => ['2001:db8::5', '2001:db8::6'],
	'IPv4 poller, IPv4-mapped peer' => ['192.0.2.5', '::ffff:192.0.2.5'],
	'IPv4-mapped poller, IPv4 peer' => ['::ffff:192.0.2.5', '192.0.2.5'],
]);

test('a poller host name is confirmed by an AAAA record written another way', function () {
	$forward = array(array('type' => 'AAAA', 'ipv6' => '2001:db8:0:0:0:0:0:5'));

	expect(authorized(array('poller.example'), '2001:db8::5', 'poller.example.', $forward))->toBeTrue()
		->and(authorized(array('poller.example'), '2001:db8::6', 'poller.example', $forward))->toBeFalse();
});
