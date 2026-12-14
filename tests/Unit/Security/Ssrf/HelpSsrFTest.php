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
 * Tests for SSRF hardening in help.php.
 *
 * The fix adds basename() to prevent path traversal in the page parameter,
 * and fetches the page with cacti_http(), which verifies the certificate when
 * allow_unsafe_https is off, follows no redirect and refuses other hosts.
 */

require_once dirname(__DIR__, 3) . '/Helpers/HttpContextCapture.php';

$helpPath = __DIR__ . '/../../../../help.php';

// --- help.php: path traversal and SSL verification ---

test('help.php uses basename for page parameter', function () use ($helpPath) {
	$contents = file_get_contents($helpPath);

	expect($contents)->toContain('basename(');
});

test('help.php fetches a page only with cacti_http and only from the documentation site', function () use ($helpPath) {
	$contents = file_get_contents($helpPath);

	expect(substr_count($contents, 'cacti_http('))->toBe(1)
		->and($contents)->toContain("cacti_http('https://docs.cacti.net/' . \$page, 2, array('docs.cacti.net'), \$response_code, array('deny_private' => true));")
		->and($contents)->not->toMatch('/file_get_contents\(|curl_|fopen\(|stream_context_create\(/');
});

test('that request verifies the certificate when allow_unsafe_https is off', function () {
	$options = array('deny_private' => true, 'lookup' => function ($host) {
		return array(array('ip' => '93.184.216.34'));
	});

	[[$url, $context]] = \HttpContextCapture\http_context('https://docs.cacti.net/index.md', '', array('docs.cacti.net'), $options);

	expect($url)->toBe('https://93.184.216.34:443/index.md')
		->and($context['ssl']['verify_peer'])->toBeTrue()
		->and($context['ssl']['verify_peer_name'])->toBeTrue()
		->and($context['ssl']['allow_self_signed'])->toBeFalse()
		->and($context['ssl']['peer_name'])->toBe('docs.cacti.net')
		->and($context['http']['follow_location'])->toBe(0)
		->and($context['http']['max_redirects'])->toBe(0);

	// another host is not requested at all
	expect(\HttpContextCapture\http_context('https://example.net/index.md', '', array('docs.cacti.net'), $options))->toBe(array());
});
