<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 4) . '/lib/html_utility.php';

test('validate_redirect_url allows safe local URLs', function () {
	expect(validate_redirect_url('index.php'))->toBe('index.php');
	expect(validate_redirect_url('/graph_view.php?action=tree&id=1'))->toBe('/graph_view.php?action=tree&id=1');
	// sanitize_uri() adds the action a graph_view.php address lacks
	expect(validate_redirect_url('/graph_view.php?id=1'))->toBe('/graph_view.php?id=1&action=');
	expect(validate_redirect_url('host.php'))->toBe('host.php');
});

test('validate_redirect_url rejects protocol-relative URLs', function () {
	expect(validate_redirect_url('//evil.com'))->toBe('index.php');
});

test('validate_redirect_url rejects malicious schemes', function () {
	expect(validate_redirect_url('javascript:alert(1)'))->toBe('index.php');
	expect(validate_redirect_url('data:text/html,base64,...'))->toBe('index.php');
	expect(validate_redirect_url('vbscript:msgbox'))->toBe('index.php');
});

test('validate_redirect_url rejects external domains', function () {
	expect(validate_redirect_url('http://google.com'))->toBe('index.php');
	expect(validate_redirect_url('https://evil.com/cacti/index.php'))->toBe('index.php');
});

test('validate_redirect_url rejects CRLF injection', function () {
	expect(validate_redirect_url("/index.php\r\nSet-Cookie: pwned=1"))->toBe('index.php');
});

test('validate_redirect_url handles url-encoded input', function () {
	$encoded = urlencode('http://evil.com');
	expect(validate_redirect_url($encoded))->toBe('index.php');
	
	$encoded_local = urlencode('/index.php?id=1');
	expect(validate_redirect_url($encoded_local))->toBe('/index.php?id=1');
});

test('validate_redirect_url refuses a result that still holds control characters', function (string $url) {
	expect(validate_redirect_url($url, 'fallback.php'))->toBe('fallback.php');
})->with(array(
	'twice encoded tab'          => array('/graph%2509view.php'),
	'twice encoded vertical tab' => array('host.php?filter=a%250bb'),
	'twice encoded delete'       => array('host.php?filter=a%257fb'),
));

test('validate_redirect_url keeps printable and multibyte characters', function () {
	expect(validate_redirect_url('host.php?filter=a%20b&page=2'))->toBe('host.php?filter=a b&page=2')
		->and(validate_redirect_url('host.php?filter=r%C3%A9seau'))->toBe("host.php?filter=r\u{e9}seau");
});
