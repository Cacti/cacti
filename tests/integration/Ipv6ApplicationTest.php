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

global $config;
$config = array(
	'base_path'       => dirname(__DIR__, 2),
	'cacti_server_os' => 'unix',
);

if (!defined('CACTI_ESCAPE_CHARACTER')) {
	define('CACTI_ESCAPE_CHARACTER', '"');
}

require_once dirname(__DIR__, 2) . '/lib/functions.php';
require_once dirname(__DIR__, 2) . '/lib/snmp.php';
require_once dirname(__DIR__, 2) . '/lib/html_utility.php';

test('1.2.31 IPv6 SNMP target formatting and redirect validation work end-to-end', function (): void {
	Assert::assertSame("'udp6:[2001:db8::1]:161'", snmp_format_target('2001:db8::1', 161));
	Assert::assertSame("'tcp6:[2001:db8::1]:1161'", snmp_format_target('tcp6:[2001:db8::1]:1161', 161));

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
