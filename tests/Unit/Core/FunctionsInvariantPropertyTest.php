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

declare(strict_types = 1);

/**
 * Deterministic generated inputs for HTML escaping properties.
 *
 * @return array<string, array{string}>
 */
function cacti_html_property_inputs(int $count = 200): array {
	$tokens = [
		'', 'plain', '<script>', '</script>', '<img src=x onerror=alert(1)>',
		'"', "'", '&', '<', '>', 'a&b', 'O\'Brien', '100%', "\t", "\n", 'utf8-é',
	];

	mt_srand(20261220);

	$cases = [];
	for ($i = 0; $i < $count; $i++) {
		$s = '';
		for ($k = mt_rand(1, 6); $k > 0; $k--) {
			$s .= $tokens[mt_rand(0, count($tokens) - 1)];
		}
		$cases['html #' . $i] = [$s];
	}

	return $cases;
}

/**
 * Deterministic generated URLs for cacti_http_origin() normalization checks.
 *
 * @return array<string, array{string}>
 */
function cacti_origin_property_inputs(int $count = 150): array {
	$schemes = ['http', 'HTTP', 'https', 'HTTPS', 'ftp', 'javascript', 'file', ''];
	$hosts   = ['Example.COM', 'idp.LOCAL', '127.0.0.1', 'api.cacti.net', ''];
	$ports   = ['', ':80', ':443', ':8443', ':8080'];
	$paths   = ['', '/', '/auth/callback?code=1#frag'];

	mt_srand(20261221);

	$cases = [];
	for ($i = 0; $i < $count; $i++) {
		$scheme = $schemes[mt_rand(0, count($schemes) - 1)];
		$host   = $hosts[mt_rand(0, count($hosts) - 1)];
		$port   = $ports[mt_rand(0, count($ports) - 1)];
		$path   = $paths[mt_rand(0, count($paths) - 1)];
		$url    = ($scheme !== '' ? $scheme . '://' : '') . $host . $port . $path;
		$cases['url #' . $i] = [$url];
	}

	return $cases;
}

/**
 * Deterministic private/loopback and public/metadata IP addresses.
 *
 * @return array<string, array{string, bool}>
 */
function cacti_private_ip_property_inputs(int $count = 100): array {
	mt_srand(20261222);

	$cases = [
		'IPv6 loopback'      => ['::1', true],
		'AWS IMDSv6'         => ['fd00:ec2::254', false],
		'Public IPv6'        => ['2606:4700:4700::1111', false],
		'Public IPv4 Google' => ['8.8.8.8', false],
	];

	for ($i = 0; $i < $count; $i++) {
		$kind = $i % 5;
		if ($kind === 0) {
			$ip = sprintf('10.%d.%d.%d', mt_rand(0, 255), mt_rand(0, 255), mt_rand(1, 254));
			$cases['rfc1918-10 #' . $i] = [$ip, true];
		} elseif ($kind === 1) {
			$ip = sprintf('172.%d.%d.%d', mt_rand(16, 31), mt_rand(0, 255), mt_rand(1, 254));
			$cases['rfc1918-172 #' . $i] = [$ip, true];
		} elseif ($kind === 2) {
			$ip = sprintf('192.168.%d.%d', mt_rand(0, 255), mt_rand(1, 254));
			$cases['rfc1918-192 #' . $i] = [$ip, true];
		} elseif ($kind === 3) {
			$ip = sprintf('127.%d.%d.%d', mt_rand(0, 255), mt_rand(0, 255), mt_rand(1, 254));
			$cases['loopback #' . $i] = [$ip, true];
		} else {
			$ip = sprintf('fc%02x::%x', mt_rand(0, 255), mt_rand(1, 65534));
			$cases['ula #' . $i] = [$ip, true];
		}
	}

	return $cases;
}

describe('core function invariants', function (): void {
	it('escapes raw HTML metacharacters in htmle() and html_escape_attr()', function (string $input): void {
		foreach ([htmle($input), html_escape_attr($input)] as $escaped) {
			expect($escaped)->not->toContain('<')
				->not->toContain('>')
				->not->toContain('"')
				->not->toContain("'");
		}
	})->with(cacti_html_property_inputs(200));

	it('normalizes http(s) origins canonically or returns empty string in cacti_http_origin()', function (string $url): void {
		$origin = cacti_http_origin($url);

		if ($origin !== '') {
			expect($origin)->toMatch('/^https?:\/\/[a-z0-9.\-]+:\d+$/')
				->and($origin)->toBe(strtolower($origin));
		} else {
			expect($origin)->toBe('');
		}
	})->with(cacti_origin_property_inputs(150));

	it('classifies RFC1918/loopback/ULA vs AWS metadata and public IPs in cacti_http_private_network_address()', function (string $ip, bool $expected): void {
		expect(cacti_http_private_network_address($ip))->toBe($expected);
	})->with(cacti_private_ip_property_inputs(100));
});
