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
 * validate_redirect_url() accepts an absolute URL only when its host is the
 * server's own name. A server reached by an IPv6 literal must keep that
 * behaviour: the same host, however it is written, is accepted, and every
 * other host still falls back to the default.
 */

global $config;

$config = array(
	'base_path'       => dirname(__DIR__, 3),
	'cacti_server_os' => 'unix',
);

if (!defined('CACTI_ESCAPE_CHARACTER')) {
	define('CACTI_ESCAPE_CHARACTER', '"');
}

require_once dirname(__DIR__, 3) . '/lib/functions.php';
require_once dirname(__DIR__, 3) . '/lib/html_utility.php';

function redirect_host_ipv6_validate($server_name, $url, $host_header = false) {
	$server = $_SERVER;

	try {
		unset($_SERVER['SERVER_NAME'], $_SERVER['HTTP_HOST'], $_SERVER['SERVER_PORT']);
		$_SERVER[$host_header ? 'HTTP_HOST' : 'SERVER_NAME'] = $server_name;

		return validate_redirect_url($url, 'DEFAULT');
	} finally {
		$_SERVER = $server;
	}
}

test('the same IPv6 host is accepted however it is written', function ($server_name, $url, $host_header) {
	expect(redirect_host_ipv6_validate($server_name, $url, $host_header))->toBe('/cacti/graph.php?id=1');
})->with([
	'unbracketed server name'           => ['2001:db8::1', 'https://[2001:db8::1]/cacti/graph.php?id=1', false],
	'bracketed server name'             => ['[2001:db8::1]', 'https://[2001:db8::1]/cacti/graph.php?id=1', false],
	'expanded and upper-case reference' => ['2001:db8::1', 'https://[2001:0DB8:0:0:0:0:0:1]/cacti/graph.php?id=1', false],
	'server name ending in a hextet'    => ['2001:db8::8080', 'https://[2001:db8::8080]/cacti/graph.php?id=1', false],
	'loopback'                          => ['::1', 'https://[::1]/cacti/graph.php?id=1', false],
	'unbracketed Host header'           => ['2001:db8::1234', 'https://[2001:db8::1234]/cacti/graph.php?id=1', true],
	'IPv4-mapped written two ways'      => ['::ffff:192.0.2.1', 'https://[::ffff:c000:201]/cacti/graph.php?id=1', false],
	'host name in another case'         => ['Monitor.Example:8080', 'https://monitor.example/cacti/graph.php?id=1', false],
]);

test('a different host is rejected', function ($server_name, $url) {
	expect(redirect_host_ipv6_validate($server_name, $url))->toBe('DEFAULT');
})->with([
	'other IPv6 address'                    => ['2001:db8::1', 'https://[2001:db8::2]/cacti/'],
	'IPv6 server name prefix of the target' => ['2001:db8::1', 'https://[2001:db8::10]/cacti/'],
	'host name against an IPv6 server'      => ['2001:db8::1', 'https://evil.example/cacti/'],
	'IPv6 target against a host name'       => ['monitor.example', 'https://[2001:db8::1]/cacti/'],
	'IPv4-mapped target, IPv4 server'       => ['192.0.2.1', 'https://[::ffff:192.0.2.1]/cacti/'],
	'IPv4 target, IPv4-mapped server'       => ['::ffff:192.0.2.1', 'https://192.0.2.1/cacti/'],
	'userinfo naming the server'            => ['2001:db8::1', 'https://[2001:db8::1]@evil.example/cacti/'],
	'userinfo on the server itself'         => ['2001:db8::1', 'https://user@[2001:db8::1]/cacti/'],
	'fragment naming the server'            => ['2001:db8::1', 'https://evil.example/#[2001:db8::1]'],
	'bracketed host name server'            => ['[monitor.example]', 'https://monitor.example/cacti/'],
	'bracketed IPv4 server'                 => ['[192.0.2.1]', 'https://192.0.2.1/cacti/'],
	'zone index server'                     => ['fe80::1%eth0', 'https://[fe80::1]/cacti/'],
]);

test('a fragment on the server itself is dropped', function () {
	expect(redirect_host_ipv6_validate('2001:db8::1', 'https://[2001:db8::1]/cacti/graph.php?id=1#top'))
		->toBe('/cacti/graph.php?id=1');
});
