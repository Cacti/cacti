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

test('cacti_build_https_redirect_url builds valid HTTPS URL from IPv6 base_url without HTTP 400 fail-closed', function (): void {
	global $config;
	$config[OPTIONS_CLI]['base_url'] = 'http://[::1]:8443/cacti';

	$origServerName = $_SERVER['SERVER_NAME'] ?? null;
	$origReqUri     = $_SERVER['REQUEST_URI'] ?? null;
	$_SERVER['SERVER_NAME'] = '::1';
	$_SERVER['REQUEST_URI'] = '/cacti/graph_view.php?action=tree';

	try {
		$redirect = cacti_build_https_redirect_url(cacti_force_https_host(), '/cacti/graph_view.php?action=tree');
		Assert::assertSame('https://[::1]:8443/cacti/graph_view.php?action=tree', $redirect);
	} finally {
		if ($origServerName === null) {
			unset($_SERVER['SERVER_NAME']);
		} else {
			$_SERVER['SERVER_NAME'] = $origServerName;
		}
		if ($origReqUri === null) {
			unset($_SERVER['REQUEST_URI']);
		} else {
			$_SERVER['REQUEST_URI'] = $origReqUri;
		}
	}
});
