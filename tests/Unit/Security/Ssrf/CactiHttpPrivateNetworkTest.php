<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cacti_http() refuses private and loopback addresses unless the caller names
 * the request's origin in private_network_origins. These tests run real
 * requests against the PHP built-in server on a loopback port, so the
 * allowed origin, every other origin and redirects are checked end to end.
 */

require_once dirname(__DIR__, 3) . '/Helpers/DataInputHttpServer.php';

beforeEach(function () {
	$this->server = data_input_http_server_start();

	if ($this->server === null) {
		$this->markTestSkipped('The PHP built-in web server could not be started.');
	}

	$this->origin = cacti_http_origin('http://' . $this->server['address']);
});

afterEach(function () {
	data_input_http_server_stop($this->server ?? null);
});

test('a loopback address is refused when no private origin is allowed', function () {
	$result = cacti_http('GET', 'http://' . $this->server['address'] . '/plain');

	expect($result['success'])->toBeFalse()
		->and($result['error'])->toBe('Target host resolves to a disallowed address');
});

test('the allowed private origin is fetched', function () {
	$result = cacti_http('GET', 'http://' . $this->server['address'] . '/plain', ['private_network_origins' => [$this->origin]]);

	expect($result['success'])->toBeTrue()
		->and($result['body'])->toBe("line one\nline two\n");
});

test('a body over max_bytes is abandoned and a body at the cap is returned', function () {
	$url     = 'http://' . $this->server['address'] . '/plain';
	$options = ['private_network_origins' => [$this->origin]];

	expect(cacti_http('GET', $url, $options + ['max_bytes' => 17]))->toMatchArray(['success' => false, 'body' => '', 'error' => 'Response exceeds 17 bytes'])
		->and(cacti_http('GET', $url, $options + ['max_bytes' => 18]))->toMatchArray(['success' => true, 'body' => "line one\nline two\n"]);
});

test('a redirect from the allowed private origin is not followed', function (string $path) {
	$result = cacti_http('GET', 'http://' . $this->server['address'] . $path, ['private_network_origins' => [$this->origin]]);

	expect($result['success'])->toBeFalse()
		->and($result['status'])->toBe(302)
		->and($result['body'])->not->toContain('line one');
})->with([
	'to the same origin' => ['/redirect'],
	'to another host'    => ['/redirect-away'],
]);

test('only the allowed origin may use a private address', function (string $url) {
	$result = cacti_http('GET', $url, ['private_network_origins' => [$this->origin]]);

	expect($result['success'])->toBeFalse()
		->and($result['error'])->toBe('Target host resolves to a disallowed address');
})->with([
	'another loopback host' => [fn () => 'http://127.0.0.2:' . parse_url('http://' . $this->server['address'], PHP_URL_PORT) . '/plain'],
	'another private host'  => ['http://10.0.0.1/plain'],
	'another port'          => [fn () => 'http://127.0.0.1:' . (parse_url('http://' . $this->server['address'], PHP_URL_PORT) + 1) . '/plain'],
	'another scheme'        => [fn () => 'https://' . $this->server['address'] . '/plain'],
]);

test('origins are compared by lowercase scheme and host and an explicit port', function (string $url, string $origin) {
	expect(cacti_http_origin($url))->toBe($origin);
})->with([
	'https default port' => ['https://IdP.Example.test/realms/a', 'https://idp.example.test:443'],
	'http default port'  => ['HTTP://idp.example.test', 'http://idp.example.test:80'],
	'explicit port'      => ['https://idp.example.test:8443/x?y#z', 'https://idp.example.test:8443'],
	'IPv6 literal'       => ['https://[FD00::1]:8443/', 'https://[fd00::1]:8443'],
	'user information'   => ['https://user@idp.example.test/', 'https://idp.example.test:443'],
	'no host'            => ['https:///path', ''],
	'other scheme'       => ['ftp://idp.example.test/', ''],
	'not a URL'          => ['idp.example.test', ''],
]);

test('only private and loopback space is admitted, and only on request', function (string $ip, bool $public, bool $private) {
	expect(cacti_http_resolve_safe_ips($ip) === [$ip])->toBe($public)
		->and(cacti_http_resolve_safe_ips($ip, true) === [$ip])->toBe($private);
})->with([
	'public IPv4'                 => ['8.8.8.8', true, true],
	'public IPv6'                 => ['2001:4860:4860::8888', true, true],
	'RFC 1918 10/8'               => ['10.1.2.3', false, true],
	'RFC 1918 172.16/12'          => ['172.31.255.254', false, true],
	'RFC 1918 192.168/16'         => ['192.168.1.10', false, true],
	'IPv4 loopback'               => ['127.0.0.1', false, true],
	'IPv6 loopback'               => ['::1', false, true],
	'IPv6 unique local'           => ['fd12:3456::1', false, true],
	'AWS IPv6 metadata'           => ['fd00:ec2::254', false, false],
	'IPv4-mapped private'         => ['::ffff:10.0.0.1', false, true],
	'link-local metadata'         => ['169.254.169.254', false, false],
	'IPv4-mapped link-local'      => ['::ffff:169.254.169.254', false, false],
	'IPv6 link-local'             => ['fe80::1', false, false],
	'unspecified'                 => ['0.0.0.0', false, false],
	'IPv6 unspecified'            => ['::', false, false],
]);
