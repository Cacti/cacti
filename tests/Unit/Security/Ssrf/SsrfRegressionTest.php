<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Consolidated SSRF / outbound HTTP regression tests.
 *
 * Combines the previously separate per-advisory test files for:
 * GHSA-23p9-hfcc-w864 and GHSA-9mf9-v3mh-89cv.
 *
 * Each test below keeps its original GHSA identifier in its description
 * so the advisory it guards against remains traceable.
 */

require_once dirname(__DIR__, 3) . '/Helpers/HttpContextCapture.php';

$graphImageSource = file_get_contents(__DIR__ . '/../../../../graph_image.php');
$graphJsonSource  = file_get_contents(__DIR__ . '/../../../../graph_json.php');

// GHSA-23p9: outbound HTTP context must verify_peer, reject self-signed certs, and
// not auto-follow redirects.
test('GHSA-23p9: an outbound request verifies the peer and follows no redirect', function () {
	// the check of the certificate can be relaxed by a setting, which is switched off here
	[[, $context]] = \HttpContextCapture\http_context('https://example.net/', '');

	expect($context['ssl'])->toBe(array('verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false))
		->and($context['http']['follow_location'])->toBe(0)
		->and($context['http']['max_redirects'])->toBe(0);

	// redirects are not followed with the setting on either
	[[, $context]] = \HttpContextCapture\http_context('https://example.net/', 'on');

	expect($context['http']['follow_location'])->toBe(0)
		->and($context['http']['max_redirects'])->toBe(0);

	// only http and https are requested
	expect(\HttpContextCapture\http_context('ftp://example.net/', ''))->toBe(array());
});

// GHSA-9mf9: remote agent URL must rawurlencode() keys and values.
test('GHSA-9mf9: graph_image.php contains the 9mf9 fix', function () use ($graphImageSource) {
	expect($graphImageSource)->not->toBeFalse();
	// Fix-specific assertion anchors below:
	expect($graphImageSource)->toContain('rawurlencode((string)$variable)');
	expect($graphImageSource)->toContain('rawurlencode((string)$value)');
});

test('GHSA-9mf9: graph_json.php contains the 9mf9 fix', function () use ($graphJsonSource) {
	expect($graphJsonSource)->not->toBeFalse();
	// Fix-specific assertion anchors below:
	expect($graphJsonSource)->toContain('rawurlencode((string)$variable)');
	expect($graphJsonSource)->toContain('rawurlencode((string)$value)');
});
