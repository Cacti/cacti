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
 * The post-login referer redirect must be validated. The HTTP_REFERER branch of
 * auth_login_redirect() only checked str_contains(CACTI_PATH_URL), which an
 * absolute off-host URL satisfies, so it could emit an attacker-controlled
 * Location header (open redirect). It now routes the referer through
 * validate_redirect_url() before the header() call.
 */

$authSrc = file_get_contents(dirname(__DIR__, 2) . '/lib/auth.php');
require_once dirname(__DIR__, 2) . '/lib/functions.php';
require_once dirname(__DIR__, 2) . '/lib/html_utility.php';

test('the referer redirect is validated before it is emitted', function () use ($authSrc) {
	$start = strpos($authSrc, 'function auth_login_redirect(');
	expect($start)->not->toBeFalse();
	$end   = strpos($authSrc, "\nfunction ", $start + 1);
	expect($end)->not->toBeFalse();
	$body  = substr($authSrc, $start, $end - $start);

	$validate = strpos($body, '$referer  = validate_redirect_url($referer);');
	$emit     = strpos($body, "header('Location: ' . \$referer)");

	expect($validate)->not->toBeFalse();
	expect($emit)->not->toBeFalse();
	// validation must happen before the Location header is sent
	expect($validate)->toBeLessThan($emit);
});

test('validate_redirect_url enforces same-host and rejects off-site targets', function () {
	$server = $_SERVER;

	try {
		$_SERVER['SERVER_NAME'] = 'monitor.example:8080';

		// the server's own host keeps only its local path and query
		expect(validate_redirect_url('https://monitor.example/cacti/graph.php?id=1', '/cacti/'))->toBe('/cacti/graph.php?id=1');
		// an off-host, protocol-relative or header-splitting target falls back
		expect(validate_redirect_url('https://evil.example/cacti/', '/cacti/'))->toBe('/cacti/');
		expect(validate_redirect_url('//evil.example/cacti/', '/cacti/'))->toBe('/cacti/');
		expect(validate_redirect_url("/cacti/\r\nLocation: https://evil.example/", '/cacti/'))->toBe('/cacti/');
	} finally {
		$_SERVER = $server;
	}
});
