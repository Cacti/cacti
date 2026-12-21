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

// cacti_http() must refuse a target before any connection is attempted. Every
// case here is decided without network access.

test('an empty method or URL is refused', function (string $method, string $url) : void {
	expect(cacti_http($method, $url))
		->toBe(['success' => false, 'status' => 0, 'body' => '', 'error' => 'Invalid URL']);
})->with([
	'empty url'    => ['GET', ''],
	'empty method' => ['', 'https://192.0.2.10/'],
	'no scheme'    => ['GET', '//192.0.2.10/'],
	'no host'      => ['GET', 'https:///path'],
]);

test('a scheme other than http or https is refused', function (string $url) : void {
	expect(cacti_http('GET', $url)['error'])->toBe('Unsupported URL scheme');
})->with([
	'file'   => ['file://localhost/etc/hostname'],
	'gopher' => ['gopher://192.0.2.10/'],
	'ftp'    => ['ftp://192.0.2.10/'],
]);

test('a host outside the allowed list is refused', function () : void {
	$result = cacti_http('GET', 'https://8.8.8.8/', ['allowed_hosts' => ['9.9.9.9']]);

	expect($result)->toBe(['success' => false, 'status' => 0, 'body' => '', 'error' => 'Host not allowed']);
});

test('an address that is not publicly routable is refused', function (string $url) : void {
	expect(cacti_http('GET', $url))->toBe([
		'success' => false,
		'status'  => 0,
		'body'    => '',
		'error'   => 'Target host resolves to a disallowed address',
	]);
})->with([
	'loopback'                => ['http://127.0.0.1/'],
	'loopback with port'      => ['http://127.0.0.1:8080/'],
	'private 10/8'            => ['http://10.0.0.5/'],
	'private 172.16/12'       => ['https://172.16.4.1/'],
	'private 192.168/16'      => ['https://192.168.1.1/'],
	'link local metadata'     => ['http://169.254.169.254/latest/meta-data/'],
	'unspecified'             => ['http://0.0.0.0/'],
	'ipv6 loopback'           => ['http://[::1]/'],
	'ipv6 unique local'       => ['http://[fd00::1]/'],
	'ipv6 link local'         => ['http://[fe80::1]/'],
	'ipv4-mapped loopback'    => ['http://[::ffff:127.0.0.1]/'],
	'ipv4-mapped metadata'    => ['http://[::ffff:169.254.169.254]/'],
	'shared address space'    => ['http://100.64.0.1/'],
	'protocol assignments'    => ['http://192.0.0.8/'],
	'benchmarking'            => ['http://198.18.0.1/'],
	'documentation'           => ['http://203.0.113.1/'],
	'ipv4 multicast'          => ['http://224.0.0.1/'],
	'6to4 relay anycast'      => ['http://192.88.99.1/'],
	'ipv6 multicast'          => ['http://[ff02::1]/'],
	'nat64 loopback'          => ['http://[64:ff9b::7f00:1]/'],
	'nat64 private'           => ['http://[64:ff9b::a00:1]/'],
	'local-use nat64'         => ['http://[64:ff9b:1::808:808]/'],
	'6to4 loopback'           => ['http://[2002:7f00:1::1]/'],
	'ipv4-compatible'         => ['http://[::7f00:1]/'],
	'ipv6 documentation'      => ['http://[2001:db8::1]/'],
	'teredo'                  => ['http://[2001::1]/'],
	'discard only'            => ['http://[100::1]/'],
	'ipv6 documentation 3fff' => ['http://[3fff::1]/'],
	'segment routing'         => ['http://[5f00::1]/'],
	'dummy prefix'            => ['http://[100:0:0:1::1]/'],
	'reserved ipv4'           => ['http://240.0.0.1/'],
	'broadcast'               => ['http://255.255.255.255/'],
	'documentation 1'         => ['http://192.0.2.1/'],
	'documentation 2'         => ['http://198.51.100.1/'],
	'unique local fc00'       => ['http://[fc00::1]/'],
	'6to4 link local'         => ['http://[2002:a9fe:a9fe::1]/'],
	'6to4 private'            => ['http://[2002:a00:1::1]/'],
	'ipv4-compatible private' => ['http://[::a00:1]/'],
	'mapped shared space'     => ['http://[::ffff:100.64.0.1]/'],
	'global ipv6 multicast'   => ['http://[ff0e::1]/'],
	'site local'              => ['http://[fec0::1]/'],
	'ipv4-translated'         => ['http://[::ffff:0:7f00:1]/'],
	'nat64 metadata'          => ['http://[64:ff9b::a9fe:a9fe]/'],
]);

test('a public address is accepted, including one reached through NAT64', function (string $ip) : void {
	expect(Cacti\Http\AddressGuard::isPublicAddress($ip))->toBeTrue();
})->with(['8.8.8.8', '1.1.1.1', '2001:4860:4860::8888', '64:ff9b::808:808', '::ffff:8.8.8.8']);

test('a host that is not a plain name or address literal is refused', function (string $host) : void {
	expect(Cacti\Http\AddressGuard::isCanonicalHost($host))->toBeFalse();
})->with([
	'empty'               => [''],
	'percent encoded'     => ['127.0.0.1%2eexample.org'],
	'percent encoded dot' => ['example%2Eorg'],
	'non-ascii'           => ["ex\u{00e4}mple.org"],
	'space'               => ['example .org'],
	'at sign'             => ['user@example.org'],
	'backslash'           => ['example.org\\evil'],
	'decimal address'     => ['2130706433'],
	'octal address'       => ['0177.0.0.1'],
	'hex address'         => ['0x7f.0.0.1'],
	'whole hex address'   => ['0x7f000001'],
	'hex final label'     => ['127.0.0.0x1'],
	'short address'       => ['127.1'],
	'two trailing dots'   => ['example.org..'],
	'only a dot'          => ['.'],
	'address and a dot'   => ['8.8.8.8.'],
	'leading hyphen'      => ['-example.org'],
	'empty label'         => ['example..org'],
	'zone id'             => ['[fe80::1%25eth0]'],
	'bracketed name'      => ['[example.org]'],
	'bracketed ipv4'      => ['[8.8.8.8]'],
	'oversized'           => [str_repeat('a', 254)],
]);

test('a plain name or address literal is a canonical host', function (string $host) : void {
	expect(Cacti\Http\AddressGuard::isCanonicalHost($host))->toBeTrue();
})->with(['example.org', 'example.org.', 'idp-1.example.org', 'xn--bcher-kva.example', 'localhost', 'a_b.example.org', '8.8.8.8', '[2001:4860:4860::8888]', '2001:4860:4860::8888']);

test('a request whose host is not canonical never reaches the transport', function () : void {
	$mock = new GuzzleHttp\Handler\MockHandler([new GuzzleHttp\Psr7\Response(200)]);

	Cacti\Http\ClientFactory::setShared(Cacti\Http\ClientFactory::create($mock, static fn (string $host) : array => ['8.8.8.8']));

	try {
		expect(cacti_http('GET', 'http://2130706433/')['error'])->toBe('Invalid target host')
			->and($mock->count())->toBe(1);
	} finally {
		Cacti\Http\ClientFactory::setShared(null);
	}
});

test('safe address resolution keeps a public literal and rejects a private one', function () : void {
	expect(cacti_http_resolve_safe_ips('8.8.8.8'))->toBe(['8.8.8.8'])
		->and(cacti_http_resolve_safe_ips('[2001:4860:4860::8888]'))->toBe(['2001:4860:4860::8888'])
		->and(cacti_http_resolve_safe_ips('10.1.2.3'))->toBe([])
		->and(cacti_http_resolve_safe_ips('::ffff:10.1.2.3'))->toBe([]);
});

test('IPv6 literals are bracketed for address pinning and other hosts are left alone', function () : void {
	expect(cacti_http_bracket_ipv6('2001:db8::1'))->toBe('[2001:db8::1]')
		->and(cacti_http_bracket_ipv6('[2001:db8::1]'))->toBe('[2001:db8::1]')
		->and(cacti_http_bracket_ipv6('192.0.2.1'))->toBe('192.0.2.1')
		->and(cacti_http_bracket_ipv6('example.org'))->toBe('example.org');
});

test('one unsafe address among several refuses the whole host', function () : void {
	expect(Cacti\Http\AddressGuard::allPublic(['8.8.8.8', '2001:4860:4860::8888']))->toBe(['8.8.8.8', '2001:4860:4860::8888'])
		->and(Cacti\Http\AddressGuard::allPublic(['8.8.8.8', '10.0.0.1']))->toBe([])
		->and(Cacti\Http\AddressGuard::allPublic(['10.0.0.1', '8.8.8.8']))->toBe([])
		->and(Cacti\Http\AddressGuard::allPublic([]))->toBe([]);
});

test('a host on the allowed list goes on to the transport', function () : void {
	$mock = new GuzzleHttp\Handler\MockHandler([new GuzzleHttp\Psr7\Response(204)]);

	Cacti\Http\ClientFactory::setShared(Cacti\Http\ClientFactory::create($mock));

	try {
		expect(cacti_http('GET', 'https://8.8.8.8/', ['allowed_hosts' => ['9.9.9.9', '8.8.8.8']])['status'])->toBe(204)
			->and(cacti_http('GET', 'https://8.8.8.8/', ['allowed_hosts' => ['8.8.8.80']])['error'])->toBe('Host not allowed');
	} finally {
		Cacti\Http\ClientFactory::setShared(null);
	}
});

test('both IPv4 and IPv6 records are looked up and every one must be public', function (array $records, array $expected) : void {
	$asked  = null;
	$lookup = function (string $host, int $type) use (&$asked, $records) : array {
		$asked = [$host, $type];

		return $records;
	};

	expect(Cacti\Http\AddressGuard::safeAddresses('idp.example.org', $lookup))->toBe($expected)
		->and($asked)->toBe(['idp.example.org', DNS_A + DNS_AAAA]);
})->with([
	'both public'     => [[['ip' => '93.184.216.34'], ['ipv6' => '2606:2800:220:1::1']], ['93.184.216.34', '2606:2800:220:1::1']],
	'alias first'     => [[['target' => 'alias.example.org'], ['ip' => '93.184.216.34']], ['93.184.216.34']],
	'ipv6 not public' => [[['ip' => '93.184.216.34'], ['ipv6' => 'fd00::1']], []],
	'ipv4 not public' => [[['ip' => '10.0.0.1'], ['ipv6' => '2606:2800:220:1::1']], []],
	'no records'      => [[], []],
]);

test('a failed lookup refuses the host', function () : void {
	expect(Cacti\Http\AddressGuard::safeAddresses('idp.example.org', static fn () : bool => false))->toBe([]);
});

test('IPv6 space that is not allocated for global unicast is refused', function (string $ip) : void {
	expect(Cacti\Http\AddressGuard::isPublicAddress($ip))->toBeFalse();
})->with(['200::1', '4000::1', '8000::1', 'c000::1', 'f000::1']);
