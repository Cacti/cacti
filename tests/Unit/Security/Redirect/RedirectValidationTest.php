<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 4) . '/lib/html_utility.php';

beforeEach(function () {
	global $_CACTI_REQUEST;

	/* the action of the current request is part of a graph view address */
	$this->request_state = array($_REQUEST, $_CACTI_REQUEST);
	unset($_REQUEST['action'], $_CACTI_REQUEST['action']);
});

afterEach(function () {
	global $_CACTI_REQUEST;

	[$_REQUEST, $_CACTI_REQUEST] = $this->request_state;
});

test('validate_redirect_url allows safe local URLs', function () {
	expect(validate_redirect_url('index.php'))->toBe('index.php');
	expect(validate_redirect_url('/graph_view.php?id=1'))->toBe('/graph_view.php?id=1');
	expect(validate_redirect_url('host.php'))->toBe('host.php');
});

test('validate_redirect_url falls back to the default for a URL sent as an array', function () {
	expect(validate_redirect_url(array('host.php'), 'graphs_new.php'))->toBe('graphs_new.php')
		->and(validate_redirect_url(null, 'host.php'))->toBe('host.php');
});

test('validate_redirect_url adds only a graph view mode to a graph view address', function ($action, $expected) {
	if ($action !== null) {
		$_REQUEST['action'] = $action;
	}

	expect(validate_redirect_url('/graph_view.php?page=2'))->toBe($expected);
})->with(array(
	'no action'           => array(null, '/graph_view.php?page=2'),
	'empty action'        => array('', '/graph_view.php?page=2'),
	'login form'          => array('login', '/graph_view.php?page=2'),
	'another page action' => array('changepassword', '/graph_view.php?page=2'),
	'list of actions'     => array(array('tree'), '/graph_view.php?page=2'),
	'tree'                => array('tree', '/graph_view.php?page=2&action=tree'),
	'tree content'        => array('tree_content', '/graph_view.php?page=2&action=tree_content'),
	'list'                => array('list', '/graph_view.php?page=2&action=list'),
	'preview'             => array('preview', '/graph_view.php?page=2&action=preview'),
));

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
