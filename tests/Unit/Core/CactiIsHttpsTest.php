<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* cacti_is_https() decides the Secure cookie flag and HSTS. TLS that ends at
 * a reverse proxy counts only when proxy headers are enabled and, once
 * $trusted_proxies lists any address, the request really came from one. */

require_once __DIR__ . '/../../../lib/functions.php';

beforeEach(function () {
	$this->savedServer = $_SERVER;
	$this->savedConfig = isset($GLOBALS['config']) ? $GLOBALS['config'] : null;

	unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_SSL']);
	$_SERVER['REMOTE_ADDR'] = '198.51.100.7';

	$GLOBALS['config'] = array('proxy_headers' => array(), 'trusted_proxies' => array());
});

afterEach(function () {
	$_SERVER = $this->savedServer;

	if ($this->savedConfig === null) {
		unset($GLOBALS['config']);
	} else {
		$GLOBALS['config'] = $this->savedConfig;
	}
});

function https_behind_proxy($peer, $trusted, $proto = 'https', $proxy_headers = array('HTTP_X_FORWARDED_FOR')) {
	$GLOBALS['config']['proxy_headers']   = $proxy_headers;
	$GLOBALS['config']['trusted_proxies'] = $trusted;
	$_SERVER['REMOTE_ADDR']               = $peer;
	$_SERVER['HTTP_X_FORWARDED_PROTO']    = $proto;

	return cacti_is_https();
}

test('direct TLS is detected from the HTTPS server variable', function () {
	foreach (array('on', 'ON', '1') as $value) {
		$_SERVER['HTTPS'] = $value;
		expect(cacti_is_https())->toBeTrue();
	}
});

test('an unset, empty, off or zero HTTPS server variable is plain HTTP', function () {
	expect(cacti_is_https())->toBeFalse();

	foreach (array('', 'off', 'OFF', '0') as $value) {
		$_SERVER['HTTPS'] = $value;
		expect(cacti_is_https())->toBeFalse();
	}
});

test('a forwarded proto from a trusted proxy is honoured', function () {
	expect(https_behind_proxy('192.0.2.10', array('192.0.2.10')))->toBeTrue();
	expect(https_behind_proxy('192.0.2.10', array('192.0.2.10'), 'HTTPS'))->toBeTrue();
});

test('X-Forwarded-SSL on from a trusted proxy is honoured', function () {
	$GLOBALS['config']['proxy_headers']   = true;
	$GLOBALS['config']['trusted_proxies'] = array('192.0.2.10');
	$_SERVER['REMOTE_ADDR']               = '192.0.2.10';
	$_SERVER['HTTP_X_FORWARDED_SSL']      = 'on';

	expect(cacti_is_https())->toBeTrue();
});

test('the nearest proxy decides a multi-hop forwarded proto', function () {
	expect(https_behind_proxy('192.0.2.10', array('192.0.2.10'), 'http, https'))->toBeTrue();
	expect(https_behind_proxy('192.0.2.10', array('192.0.2.10'), 'https, http'))->toBeFalse();
});

test('a forwarded proto from any other peer is ignored', function () {
	expect(https_behind_proxy('198.51.100.7', array('192.0.2.10')))->toBeFalse();
});

test('X-Forwarded-SSL from any other peer is ignored', function () {
	$GLOBALS['config']['proxy_headers']   = true;
	$GLOBALS['config']['trusted_proxies'] = array('192.0.2.10');
	$_SERVER['REMOTE_ADDR']               = '198.51.100.7';
	$_SERVER['HTTP_X_FORWARDED_SSL']      = 'on';

	expect(cacti_is_https())->toBeFalse();
});

test('an explicit forwarded proto decides over X-Forwarded-SSL', function () {
	$_SERVER['HTTP_X_FORWARDED_SSL'] = 'on';

	expect(https_behind_proxy('192.0.2.10', array('192.0.2.10'), 'http'))->toBeFalse();
});

test('non-string trusted proxy entries are skipped without warnings', function () {
	$raised = array();

	set_error_handler(function ($errno, $errstr) use (&$raised) {
		$raised[] = $errstr;

		return true;
	});

	try {
		$mixed  = https_behind_proxy('192.0.2.10', array(array('192.0.2.10'), null, '192.0.2.10'));
		$nested = https_behind_proxy('192.0.2.10', array(array('192.0.2.10')));
	} finally {
		restore_error_handler();
	}

	expect($mixed)->toBeTrue();
	expect($nested)->toBeFalse();
	expect($raised)->toBe(array());
});

test('an empty trusted proxy list keeps honouring proxy headers from any peer', function () {
	/* 1.2.x already marked the session cookie Secure from these headers
	 * whenever $proxy_headers was enabled; $trusted_proxies only narrows it. */
	expect(https_behind_proxy('198.51.100.7', array()))->toBeTrue();
	expect(https_behind_proxy('198.51.100.7', array(), 'http'))->toBeFalse();
});

test('a forwarded proto is ignored when proxy headers are disabled', function () {
	expect(https_behind_proxy('192.0.2.10', array('192.0.2.10'), 'https', array()))->toBeFalse();
	expect(https_behind_proxy('192.0.2.10', array('192.0.2.10'), 'https', null))->toBeFalse();
});

test('trusted proxies may be CIDR ranges', function () {
	expect(https_behind_proxy('10.20.30.40', array('10.0.0.0/8')))->toBeTrue();
	expect(https_behind_proxy('11.0.0.1', array('10.0.0.0/8')))->toBeFalse();
	expect(https_behind_proxy('192.0.2.130', array('192.0.2.128/25')))->toBeTrue();
	expect(https_behind_proxy('192.0.2.127', array('192.0.2.128/25')))->toBeFalse();
	expect(https_behind_proxy('2001:db8::5', array('2001:db8::/32')))->toBeTrue();
	expect(https_behind_proxy('2001:db9::5', array('2001:db8::/32')))->toBeFalse();
});

test('trusted proxy addresses match in any spelling but never across families', function () {
	expect(https_behind_proxy('0:0:0:0:0:0:0:1', array('::1')))->toBeTrue();
	expect(https_behind_proxy('::ffff:192.0.2.10', array('192.0.2.10')))->toBeFalse();
	expect(https_behind_proxy('192.0.2.10', array('::ffff:192.0.2.10')))->toBeFalse();
});

test('malformed trusted proxy entries match nothing', function () {
	expect(https_behind_proxy('10.0.0.1', array('10.0.0.0/33')))->toBeFalse();
	expect(https_behind_proxy('10.0.0.1', array('10.0.0.0/')))->toBeFalse();
	expect(https_behind_proxy('10.0.0.1', array('not-an-address/8')))->toBeFalse();
	expect(https_behind_proxy('10.0.0.1', array('')))->toBeFalse();
});
