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
 * cacti_http() with the 'deny_private' option refuses a destination that is
 * not publicly routable, and connects to the address it checked rather than
 * resolving the name again. Without the option, private destinations stay
 * reachable for the data input scripts that poll local devices. No request
 * goes through a proxy taken from the environment.
 *
 * Name lookups are answered by a callable passed in the options, so no DNS
 * query is made, except by the one test of the default lookup, which resolves
 * localhost. Requests that do connect go to the PHP built-in web server on a
 * loopback port.
 */

require_once dirname(__DIR__, 3) . '/Helpers/DataInputHttpServer.php';

/**
 * Returns a lookup callable that answers every name with the given addresses,
 * in the record shape dns_get_record() uses.
 *
 * @param array $ips The addresses to answer with.
 *
 * @return callable The lookup.
 */
function cacti_http_test_lookup(array $ips) {
	return static function ($name) use ($ips) {
		$records = array(array('host' => $name, 'type' => 'CNAME', 'target' => 'alias.example'));

		foreach ($ips as $ip) {
			$records[] = (strpos($ip, ':') === false) ? array('type' => 'A', 'ip' => $ip) : array('type' => 'AAAA', 'ipv6' => $ip);
		}

		return $records;
	};
}

beforeAll(function () {
	$GLOBALS['cacti_http_test_server'] = data_input_http_server_start();
});

afterAll(function () {
	data_input_http_server_stop($GLOBALS['cacti_http_test_server']);
});

test('special-purpose addresses are not public', function ($ip) {
	expect(cacti_http_is_public_address($ip))->toBeFalse();
})->with(array(
	'this network'               => '0.1.2.3',
	'unspecified v4'             => '0.0.0.0',
	'rfc1918 10/8'               => '10.20.30.40',
	'shared address space'       => '100.64.0.1',
	'shared address space top'   => '100.127.255.254',
	'loopback v4'                => '127.0.0.1',
	'loopback v4 range'          => '127.255.0.9',
	'link-local v4'              => '169.254.169.254',
	'rfc1918 172.16/12'          => '172.31.0.1',
	'ietf protocol assignments'  => '192.0.0.8',
	'test-net-1'                 => '192.0.2.1',
	'6to4 relay anycast'         => '192.88.99.1',
	'rfc1918 192.168/16'         => '192.168.100.1',
	'benchmarking'               => '198.19.0.1',
	'test-net-2'                 => '198.51.100.7',
	'test-net-3'                 => '203.0.113.9',
	'multicast v4'               => '224.0.0.251',
	'multicast v4 top'           => '239.255.255.250',
	'reserved v4'                => '240.0.0.1',
	'limited broadcast'          => '255.255.255.255',
	'unspecified v6'             => '::',
	'loopback v6'                => '::1',
	'discard-only'               => '100::1',
	'dummy prefix'               => '100:0:0:1::1',
	'local-use nat64'            => '64:ff9b:1::a00:1',
	'teredo'                     => '2001::1',
	'benchmarking v6'            => '2001:2::1',
	'orchid v2'                  => '2001:20::1',
	'documentation v6'           => '2001:db8::1',
	'documentation v6 3fff'      => '3fff::1',
	'documentation v6 3fff top'  => '3fff:fff::1',
	'srv6 sids'                  => '5f00::1',
	'unique local'               => 'fd00::1',
	'link-local v6'              => 'fe80::1',
	'multicast v6'               => 'ff02::1',
	'outside global unicast'     => '4000::1',
	'not an address'             => 'example.com',
	'empty'                      => '',
));

test('embedded IPv4 forms are judged by the address they carry', function ($ip, $public) {
	expect(cacti_http_is_public_address($ip))->toBe($public);
})->with(array(
	'mapped loopback'            => array('::ffff:127.0.0.1', false),
	'mapped private'             => array('::ffff:10.0.0.1', false),
	'mapped metadata'            => array('::ffff:169.254.169.254', false),
	'mapped hex spelling'        => array('::ffff:7f00:1', false),
	'mapped public'              => array('::ffff:8.8.8.8', true),
	'translated private'         => array('::ffff:0:192.168.0.1', false),
	'translated public'          => array('::ffff:0:8.8.8.8', true),
	'nat64 loopback'             => array('64:ff9b::127.0.0.1', false),
	'nat64 private'              => array('64:ff9b::a00:1', false),
	'nat64 public'               => array('64:ff9b::808:808', true),
	'compatible loopback'        => array('::127.0.0.1', false),
	'compatible public'          => array('::8.8.8.8', false),
	'6to4 private'               => array('2002:c0a8:101::1', false),
	'6to4 loopback'              => array('2002:7f00:1::1', false),
	'6to4 public'                => array('2002:808:808::1', false),
));

test('public addresses are accepted', function ($ip) {
	expect(cacti_http_is_public_address($ip))->toBeTrue()
		->and(cacti_http_public_addresses($ip))->toBe(array($ip));
})->with(array('8.8.8.8', '1.1.1.1', '100.63.255.255', '100.128.0.1', '172.32.0.1', '192.88.98.1', '198.20.0.1', '223.255.255.254', '2606:4700:4700::1111', '2a00:1450::1', '2620:4f:8000::1'));

test('a name is accepted only when every address it resolves to is public', function () {
	expect(cacti_http_public_addresses('docs.example', cacti_http_test_lookup(array('8.8.8.8', '2606:4700:4700::1111'))))
		->toBe(array('8.8.8.8', '2606:4700:4700::1111'))
		->and(cacti_http_public_addresses('docs.example', cacti_http_test_lookup(array('8.8.8.8', '10.0.0.1'))))->toBe(array())
		->and(cacti_http_public_addresses('docs.example', cacti_http_test_lookup(array('2606:4700:4700::1111', '::1'))))->toBe(array())
		->and(cacti_http_public_addresses('docs.example', cacti_http_test_lookup(array())))->toBe(array())
		->and(cacti_http_public_addresses('docs.example', static fn () => false))->toBe(array())
		->and(cacti_http_public_addresses('[::1]'))->toBe(array())
		->and(cacti_http_public_addresses('[2606:4700:4700::1111]'))->toBe(array('2606:4700:4700::1111'));
});

test('only canonical host spellings are accepted', function ($host, $canonical) {
	expect(cacti_http_is_canonical_host($host))->toBe($canonical);
})->with(array(
	'name'              => array('docs.cacti.net', true),
	'single label'      => array('localhost', true),
	'punycode'          => array('xn--bcher-kva.example', true),
	'ipv4'              => array('127.0.0.1', true),
	'ipv6'              => array('[::1]', true),
	'decimal shorthand' => array('2130706433', false),
	'octal shorthand'   => array('0177.0.0.1', false),
	'hex shorthand'     => array('0x7f.1', false),
	'short dotted'      => array('127.1', false),
	'percent encoded'   => array('docs%2ecacti.net', false),
	'non-ascii'         => array("b\xc3\xbccher.example", false),
	'trailing dot'      => array('docs.cacti.net.', false),
	'zone id'           => array('[fe80::1%25eth0]', false),
	'bare ipv6'         => array('::1', false),
	'unbalanced'        => array('[::1', false),
	'empty brackets'    => array('[]', false),
	'label too long'    => array(str_repeat('a', 64) . '.example', false),
	'name too long'     => array(str_repeat('a.', 127) . 'ab', false),
));

test('with deny_private a destination that resolves to the test server is refused', function ($host, $lookup) {
	$server = $GLOBALS['cacti_http_test_server'];

	if ($server === null) {
		$this->markTestSkipped('the PHP built-in web server could not start');
	}

	$port    = explode(':', $server['address'])[1];
	$url     = 'http://' . $host . ':' . $port . '/plain'; // NOSONAR local plain-HTTP fixture server
	$status  = -1;
	$options = array('deny_private' => true, 'lookup' => cacti_http_test_lookup($lookup));

	// each host reaches the loopback test server when nothing refuses it
	expect(cacti_http($url, 2, array(), $status, $options))->toBeFalse()
		->and($status)->toBe(0);
})->with(array(
	'loopback literal'        => array('127.0.0.1', array()),
	'mapped loopback literal' => array('[::ffff:127.0.0.1]', array()),
	'name to loopback'        => array('docs.example', array('127.0.0.1')),
	'name to loopback first' => array('docs.example', array('127.0.0.1', '8.8.8.8')),
	'name to loopback last'   => array('docs.example', array('8.8.8.8', '127.0.0.1')),
));

test('with deny_private a bad host spelling or user info is refused before any lookup', function ($url) {
	$calls   = 0;
	$status  = -1;
	$options = array('deny_private' => true, 'lookup' => static function () use (&$calls) {
		$calls++;

		return array(array('ip' => '8.8.8.8'));
	});

	expect(cacti_http($url, 2, array(), $status, $options))->toBeFalse()
		->and($status)->toBe(0)
		->and($calls)->toBe(0);
})->with(array(
	'decimal host'    => array('http://2130706433/'), // NOSONAR plain-HTTP test URL, no request is made
	'octal host'      => array('http://0177.0.0.1/'), // NOSONAR plain-HTTP test URL, no request is made
	'percent encoded' => array('http://docs%2eexample/'), // NOSONAR plain-HTTP test URL, no request is made
	'user info'       => array('http://user:pass@docs.example/'), // NOSONAR plain-HTTP test URL, no request is made
));

test('the default lookup uses the system resolver, so hosts file names are judged', function () {
	expect(array_column(cacti_http_lookup('localhost'), 'ip'))->toContain('127.0.0.1')
		->and(cacti_http_public_addresses('localhost'))->toBe(array());
});

test('a pinned request falls through to the next address only when one cannot be reached', function () {
	$server = $GLOBALS['cacti_http_test_server'];

	if ($server === null) {
		$this->markTestSkipped('the PHP built-in web server could not start');
	}

	$probe  = stream_socket_server('tcp://127.0.0.1:0');
	$closed = 'http://' . stream_socket_get_name($probe, false) . '/plain'; // NOSONAR closed loopback port

	fclose($probe);

	$base    = 'http://' . $server['address']; // NOSONAR local plain-HTTP fixture server
	$options = array('http' => array('timeout' => 2, 'ignore_errors' => true));

	expect(cacti_http_open(array(array($closed, $options), array($base . '/plain', $options)), $headers))->toBe("line one\nline two\n")
		->and($headers[0])->toContain('200');

	expect(cacti_http_open(array(array($base . '/missing', $options), array($base . '/plain', $options)), $headers))->toBe('not found')
		->and($headers[0])->toContain('404');

	expect(cacti_http_open(array(array($closed, $options)), $headers))->toBeFalse()
		->and($headers)->toBe(array());
});

test('with deny_private the loopback test server is not reached', function () {
	$server = $GLOBALS['cacti_http_test_server'];

	if ($server === null) {
		$this->markTestSkipped('the PHP built-in web server could not start');
	}

	$base = 'http://' . $server['address']; // NOSONAR local plain-HTTP fixture server

	expect(cacti_http($base . '/plain', 2, array(), $status, array('deny_private' => true)))->toBeFalse()
		->and(cacti_http($base . '/plain', 2, array(), $status, array('deny_private' => false)))->toBe("line one\nline two\n")
		->and(cacti_http($base . '/plain', 2))->toBe("line one\nline two\n");
});

test('a pinned request connects to the checked address and keeps the name', function () {
	$parts   = parse_url('https://docs.example:8443/path/page.md?lang=en#top');
	$options = array('http' => array('header' => "Accept: */*\r\n"), 'ssl' => array('verify_peer' => true));

	[$url, $pinned] = cacti_http_pin_request($parts, '2606:4700:4700::1111', $options);

	expect($url)->toBe('https://[2606:4700:4700::1111]:8443/path/page.md?lang=en')
		->and($pinned['http']['header'])->toBe("Accept: */*\r\nHost: docs.example:8443\r\n")
		->and($pinned['ssl'])->toBe(array('verify_peer' => true, 'peer_name' => 'docs.example'));

	[$url, $pinned] = cacti_http_pin_request(parse_url('http://[2606:4700::1]'), '2606:4700::1', array('http' => array('header' => ''))); // NOSONAR plain-HTTP test URL, no request leaves the host

	expect($url)->toBe('http://[2606:4700::1]:80/') // NOSONAR plain-HTTP test URL, no request leaves the host
		->and($pinned['http']['header'])->toBe("Host: [2606:4700::1]\r\n")
		->and($pinned)->not->toHaveKey('ssl');
});

test('a pinned request reaches the pinned address with the original Host header', function () {
	$server = $GLOBALS['cacti_http_test_server'];

	if ($server === null) {
		$this->markTestSkipped('the PHP built-in web server could not start');
	}

	[$ip, $port] = explode(':', $server['address']);

	// the name does not resolve; only the pinned address can be reached
	$parts   = parse_url('http://cacti-pin-test.invalid:' . $port . '/echo?x=1'); // NOSONAR plain-HTTP test URL, no request leaves the host
	$options = array('http' => array('timeout' => 2, 'header' => "Accept: */*\r\n"), 'ssl' => array());

	[$url, $pinned] = cacti_http_pin_request($parts, $ip, $options);

	expect(@file_get_contents($url, false, stream_context_create($pinned)))->toBe('cacti-pin-test.invalid:' . $port . ' /echo?x=1');
});

test('proxy environment variables and a default proxy context are ignored', function () {
	$server = $GLOBALS['cacti_http_test_server'];

	if ($server === null) {
		$this->markTestSkipped('the PHP built-in web server could not start');
	}

	$names    = array('http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY');
	$saved    = array();
	$default  = stream_context_get_options(stream_context_get_default());

	foreach ($names as $name) {
		$saved[$name] = getenv($name);
		putenv($name . '=http://127.0.0.1:9');
	}

	stream_context_set_default(array('http' => array('proxy' => 'tcp://127.0.0.1:9')));

	try {
		$base = 'http://' . $server['address']; // NOSONAR local plain-HTTP fixture server

		expect(cacti_http($base . '/plain', 2))->toBe("line one\nline two\n");
	} finally {
		foreach ($saved as $name => $value) {
			putenv($value === false ? $name : $name . '=' . $value);
		}

		stream_context_set_default(array('http' => array('proxy' => $default['http']['proxy'] ?? '')));
	}
});

test('callers whose destination is public opt in, the modem scripts do not', function () {
	$root = dirname(__DIR__, 4);

	expect(file_get_contents($root . '/help.php'))->toContain("cacti_http('https://docs.cacti.net/' . \$page, 2, array('docs.cacti.net'), \$response_code, array('deny_private' => true))")
		->and(file_get_contents($root . '/scripts/ss_weatherbug.php'))->toContain("cacti_http(\$url, 10, array(), \$status, array('deny_private' => true))")
		->and(file_get_contents($root . '/scripts/ss_3com_cable_modem.php'))->toContain("cacti_http('http://192.168.100.1/cgibin/opcfg', 10);")
		->and(file_get_contents($root . '/scripts/ss_motorola_surfboard_SB6141.php'))->toContain("cacti_http('http://' . \$host . '/cmSignalData.htm', 10);");
});
