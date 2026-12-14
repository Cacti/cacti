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

/*
 * Tests for cacti_is_https() in lib/functions.php.
 *
 * cacti_is_https() centralises the $_SERVER['HTTPS'] / HTTP_X_FORWARDED_PROTO
 * check that was previously duplicated across global.php, auth_login.php, and
 * graph_xport.php.  All callers now use this single helper.
 */

require_once __DIR__ . '/../../../lib/functions.php';

test('returns true when HTTPS is "on"', function (): void {
	$_SERVER['HTTPS'] = 'on';
	expect(cacti_is_https())->toBeTrue();
});

test('returns true when HTTPS is "ON" (case-insensitive)', function (): void {
	$_SERVER['HTTPS'] = 'ON';
	expect(cacti_is_https())->toBeTrue();
});

test('returns true when HTTPS is "1"', function (): void {
	$_SERVER['HTTPS'] = '1';
	expect(cacti_is_https())->toBeTrue();
});

test('returns true when HTTPS is any non-off truthy string', function (): void {
	$_SERVER['HTTPS'] = 'anything';
	expect(cacti_is_https())->toBeTrue();
});

test('returns false when HTTPS is "off"', function (): void {
	$_SERVER['HTTPS'] = 'off';
	expect(cacti_is_https())->toBeFalse();
});

test('returns false when HTTPS is "OFF" (case-insensitive)', function (): void {
	$_SERVER['HTTPS'] = 'OFF';
	expect(cacti_is_https())->toBeFalse();
});

test('returns false when HTTPS is empty string', function (): void {
	$_SERVER['HTTPS'] = '';
	expect(cacti_is_https())->toBeFalse();
});

test('returns false when HTTPS is "0"', function (): void {
	$_SERVER['HTTPS'] = '0';
	expect(cacti_is_https())->toBeFalse();
});

test('returns false when HTTPS is not set', function (): void {
	unset($_SERVER['HTTPS']);
	expect(cacti_is_https())->toBeFalse();
});

describe('behind a TLS-terminating proxy', function (): void {
	beforeEach(function (): void {
		global $config;

		$this->server = $_SERVER;
		$this->config = $config ?? null;

		unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_SSL']);

		$config['proxy_headers']   = ['HTTP_X_FORWARDED_FOR'];
		$config['trusted_proxies'] = ['10.9.9.9', '2001:db8::/32'];
	});

	afterEach(function (): void {
		global $config;

		$_SERVER = $this->server;
		$config  = $this->config;
	});

	test('forwarded headers from an address outside $trusted_proxies are ignored', function (): void {
		$_SERVER['REMOTE_ADDR']            = '198.51.100.7';
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
		$_SERVER['HTTP_X_FORWARDED_SSL']   = 'on';

		expect(cacti_is_https())->toBeFalse();
	});

	test('a trusted proxy reports HTTPS through X-Forwarded-Proto', function (string $remote): void {
		$_SERVER['REMOTE_ADDR']            = $remote;
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'HTTPS';

		expect(cacti_is_https())->toBeTrue();
	})->with(['10.9.9.9', '2001:db8:0:1::5']);

	test('the proto added by the nearest proxy decides', function (string $proto, bool $https): void {
		$_SERVER['REMOTE_ADDR']            = '10.9.9.9';
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = $proto;

		expect(cacti_is_https())->toBe($https);
	})->with([
		['https, http', false],
		['http, https', true],
	]);

	test('X-Forwarded-Ssl counts only when the proxy sent no proto', function (): void {
		$_SERVER['REMOTE_ADDR']          = '10.9.9.9';
		$_SERVER['HTTP_X_FORWARDED_SSL'] = 'on';

		expect(cacti_is_https())->toBeTrue();

		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';

		expect(cacti_is_https())->toBeFalse();
	});

	test('an empty $trusted_proxies keeps honouring the headers when $proxy_headers is set', function (): void {
		global $config;

		$config['trusted_proxies']         = [];
		$_SERVER['REMOTE_ADDR']            = '198.51.100.7';
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

		expect(cacti_is_https())->toBeTrue();

		$config['proxy_headers'] = [];

		expect(cacti_is_https())->toBeFalse();
	});
});
