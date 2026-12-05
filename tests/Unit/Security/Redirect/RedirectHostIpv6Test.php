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

require_once dirname(__DIR__, 4) . '/lib/functions.php';
require_once dirname(__DIR__, 4) . '/lib/html_utility.php';

function redirect_host_ipv6_validate(string $server_name, string $url) : string {
	$server = $_SERVER;

	try {
		unset($_SERVER['HTTP_HOST']);
		$_SERVER['SERVER_NAME'] = $server_name;

		return validate_redirect_url($url, 'DEFAULT');
	} finally {
		$_SERVER = $server;
	}
}

test('the same IPv6 host is accepted however it is written', function (string $server_name, string $url) {
	expect(redirect_host_ipv6_validate($server_name, $url))->toBe('/cacti/graph.php?id=1');
})->with([
	'unbracketed server name'           => ['2001:db8::1', 'https://[2001:db8::1]/cacti/graph.php?id=1'],
	'bracketed server name'             => ['[2001:db8::1]', 'https://[2001:db8::1]/cacti/graph.php?id=1'],
	'bracketed server name with port'   => ['[2001:db8::1]:8443', 'https://[2001:db8::1]:8443/cacti/graph.php?id=1'],
	'expanded and upper-case reference' => ['2001:db8::1', 'https://[2001:0DB8:0:0:0:0:0:1]/cacti/graph.php?id=1'],
	'server name ending in a hextet'    => ['2001:db8::8080', 'https://[2001:db8::8080]/cacti/graph.php?id=1'],
	'loopback'                          => ['::1', 'https://[::1]:8080/cacti/graph.php?id=1'],
]);

test('a different host is rejected', function (string $server_name, string $url) {
	expect(redirect_host_ipv6_validate($server_name, $url))->toBe('DEFAULT');
})->with([
	'other IPv6 address'                     => ['2001:db8::1', 'https://[2001:db8::2]/cacti/'],
	'IPv6 server name prefix of the target'  => ['2001:db8::1', 'https://[2001:db8::10]/cacti/'],
	'trailing hextet read as a port'         => ['2001:db8::1', 'https://[2001:db8:]/cacti/'],
	'host name against an IPv6 server'       => ['2001:db8::1', 'https://evil.example/cacti/'],
	'IPv6 target against a host name'        => ['monitor.example', 'https://[2001:db8::1]/cacti/'],
	'IPv4 target against an IPv6 server'     => ['2001:db8::1', 'https://192.0.2.1/cacti/'],
]);

test('an IPv4-mapped address is not the same host as its IPv4 or IPv6 neighbours', function (string $server_name, string $url) {
	expect(redirect_host_ipv6_validate($server_name, $url))->toBe('DEFAULT');
})->with([
	'mapped target, IPv4 server'  => ['192.0.2.1', 'https://[::ffff:192.0.2.1]/cacti/'],
	'IPv4 target, mapped server'  => ['::ffff:192.0.2.1', 'https://192.0.2.1/cacti/'],
	'mapped target, other mapped' => ['::ffff:192.0.2.1', 'https://[::ffff:192.0.2.2]/cacti/'],
]);

test('an IPv4-mapped address written two ways is the same host', function () {
	expect(redirect_host_ipv6_validate('::ffff:192.0.2.1', 'https://[::ffff:c000:201]/cacti/graph.php?id=1'))
		->toBe('/cacti/graph.php?id=1');
});

test('userinfo cannot borrow the server name', function (string $server_name, string $url, string $expected) {
	expect(redirect_host_ipv6_validate($server_name, $url))->toBe($expected);
})->with([
	'server name as userinfo, other host'      => ['2001:db8::1', 'https://[2001:db8::1]@evil.example/cacti/', 'DEFAULT'],
	'server name as userinfo, other IPv6 host' => ['2001:db8::1', 'https://2001:db8::1@[2001:db8::2]/cacti/', 'DEFAULT'],
	'userinfo on the server itself'            => ['2001:db8::1', 'https://user@[2001:db8::1]/cacti/graph.php?id=1', '/cacti/graph.php?id=1'],
]);

test('a fragment never carries a host or survives into the result', function (string $server_name, string $url, string $expected) {
	expect(redirect_host_ipv6_validate($server_name, $url))->toBe($expected);
})->with([
	'fragment naming the server, other host' => ['2001:db8::1', 'https://evil.example/#[2001:db8::1]', 'DEFAULT'],
	'fragment on the server itself'          => ['2001:db8::1', 'https://[2001:db8::1]/cacti/graph.php?id=1#top', '/cacti/graph.php?id=1'],
]);

test('brackets are only removed from an IPv6 literal', function (string $server_name, string $url) {
	expect(redirect_host_ipv6_validate($server_name, $url))->toBe('DEFAULT');
})->with([
	'bracketed host name server' => ['[monitor.example]', 'https://monitor.example/cacti/'],
	'bracketed IPv4 server'      => ['[192.0.2.1]', 'https://192.0.2.1/cacti/'],
	'zone index server'          => ['fe80::1%eth0', 'https://[fe80::1]/cacti/'],
]);

test('a host name server keeps its port stripped and matches only itself, in any case', function () {
	expect(redirect_host_ipv6_validate('monitor.example:8080', 'https://monitor.example/cacti/graph.php?id=1'))
		->toBe('/cacti/graph.php?id=1')
		->and(redirect_host_ipv6_validate('Monitor.Example', 'https://monitor.example/cacti/graph.php?id=1'))
		->toBe('/cacti/graph.php?id=1')
		->and(redirect_host_ipv6_validate('monitor.example', 'https://monitor.example.evil.example/cacti/'))
		->toBe('DEFAULT');
});
