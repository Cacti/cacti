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

if (!defined('CACTI_WEB')) {
	define('CACTI_WEB', false);
}
if (!defined('OPTIONS_WEB')) {
	define('OPTIONS_WEB', 'options_web');
}
if (!defined('OPTIONS_CLI')) {
	define('OPTIONS_CLI', 'options_cli');
}

require_once dirname(__DIR__, 2) . '/lib/functions.php';
require_once dirname(__DIR__, 2) . '/lib/html_utility.php';

test('cacti_force_https_host does not double-bracket IPv6 literals', function (): void {
	global $config;
	$config[OPTIONS_CLI]['base_url'] = 'http://[::1]:8080/cacti';
	Assert::assertSame('[::1]:8080', cacti_force_https_host());
	$config[OPTIONS_CLI]['base_url'] = 'https://[2001:db8::1]/cacti';
	Assert::assertSame('[2001:db8::1]', cacti_force_https_host());
	$config[OPTIONS_CLI]['base_url'] = '2001:db8::1';
	Assert::assertSame('[2001:db8::1]', cacti_force_https_host());
});

test('cacti_ntop handles non-string scalars without TypeError and cacti_format_ipv6_colon preserves zone IDs', function (): void {
	Assert::assertFalse(cacti_ntop(12345));
	Assert::assertFalse(cacti_ntop(true));
	Assert::assertSame('2001:db8::1', cacti_ntop(inet_pton('2001:db8::1')));

	Assert::assertSame('[fe80::1%eth0]', cacti_format_ipv6_colon('fe80::1%eth0'));
	Assert::assertSame('[2001:db8::1]', cacti_format_ipv6_colon('[2001:db8::1]'));
});

test('validate_redirect_url preserves unbracketed IPv6 SERVER_NAME ending in digits', function (): void {
	$origServerName = $_SERVER['SERVER_NAME'] ?? null;
	$_SERVER['SERVER_NAME'] = '2001:db8::1234';

	try {
		$res = validate_redirect_url('https://[2001:db8::1234]/graph_view.php?id=1', 'index.php');
		Assert::assertStringStartsWith('/graph_view.php?id=1', $res);
	} finally {
		if ($origServerName === null) {
			unset($_SERVER['SERVER_NAME']);
		} else {
			$_SERVER['SERVER_NAME'] = $origServerName;
		}
	}
});
