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

declare(strict_types=1);

use PHPUnit\Framework\Assert;

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}
if (!defined('POLLER_VERBOSITY_DEVDBG')) {
	define('POLLER_VERBOSITY_DEVDBG', 6);
}
if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}
if (!defined('CACTI_WEB')) {
	define('CACTI_WEB', false);
}
if (!defined('OPTIONS_CLI')) {
	define('OPTIONS_CLI', 'options_cli');
}
if (!defined('OPTIONS_WEB')) {
	define('OPTIONS_WEB', 'options_web');
}

require_once dirname(__DIR__, 2) . '/lib/functions.php';

test('1.2.31 cacti_ntop guards non-string scalars and cacti_format_ipv6_colon preserves %zone', function (): void {
	Assert::assertFalse(cacti_ntop(12345));
	Assert::assertFalse(cacti_ntop(true));
	Assert::assertSame('2001:db8::1', cacti_ntop(inet_pton('2001:db8::1')));
	Assert::assertSame('[fe80::1%eth0]', cacti_format_ipv6_colon('fe80::1%eth0'));
	Assert::assertSame('[2001:db8::1]', cacti_format_ipv6_colon('[2001:db8::1]'));
});

test('1.2.31 get_client_addr trims forwarded header IPs including IPv6', function (): void {
	global $config, $allowed_proxy_headers;
	$origConfigHeaders  = $config['proxy_headers'] ?? null;
	$origAllowedHeaders = $allowed_proxy_headers ?? null;
	$config['proxy_headers'] = ['HTTP_X_FORWARDED_FOR'];
	$config[OPTIONS_CLI]['log_verbosity'] = 1;
	$allowed_proxy_headers   = ['HTTP_X_FORWARDED_FOR'];

	$origXff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
	$origRem = $_SERVER['REMOTE_ADDR'] ?? null;
	$_SERVER['HTTP_X_FORWARDED_FOR'] = 'invalid, 2001:db8::2';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

	try {
		Assert::assertSame('2001:db8::2', get_client_addr());
	} finally {
		if ($origConfigHeaders === null) {
			unset($config['proxy_headers']);
		} else {
			$config['proxy_headers'] = $origConfigHeaders;
		}
		$allowed_proxy_headers = $origAllowedHeaders;
		if ($origXff === null) {
			unset($_SERVER['HTTP_X_FORWARDED_FOR']);
		} else {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $origXff;
		}
		if ($origRem === null) {
			unset($_SERVER['REMOTE_ADDR']);
		} else {
			$_SERVER['REMOTE_ADDR'] = $origRem;
		}
	}
});

test('1.2.31 call_remote_data_collector and rrd proxy handle IPv6', function (): void {
	$fn = file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
	Assert::assertIsString($fn);
	Assert::assertStringContainsString('cacti_format_ipv6_colon($hostname) . $url', $fn);

	$rrd = file_get_contents(dirname(__DIR__, 2) . '/lib/rrd.php');
	Assert::assertIsString($rrd);
	Assert::assertStringContainsString('AF_INET6', $rrd);
});
