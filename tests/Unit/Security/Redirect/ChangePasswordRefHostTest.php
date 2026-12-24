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
 * The Change Password page accepts a "ref" that is relative or that names
 * this server, by the host the request was sent to or by a name the server is
 * known or configured by.  A ref naming any other host must be refused like
 * every other invalid ref.  The unchanged validation block from
 * auth_changepassword.php runs with fixed server names, and any name lookup
 * is recorded so the test can prove the ref host is never resolved.
 */

namespace CactiChangePasswordRefFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['change_password_ref'];
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function read_config_option($name) {
	return $name == 'base_url' ? $GLOBALS['change_password_base_url'] : '';
}

function gethostname() {
	return 'cacti-poller01';
}

function gethostbyname($host) {
	$GLOBALS['change_password_lookups'][] = $host;

	return $host;
}

function dns_get_record($host, $type = 0) {
	$GLOBALS['change_password_lookups'][] = $host;

	return array();
}

/* the server is reached by IP on 443 unless a case says otherwise */
function ref_is_valid($ref, array $server = array(), $base_url = 'https://cacti.example.test/cacti/') {
	$saved = $_SERVER;

	$GLOBALS['change_password_ref']      = $ref;
	$GLOBALS['change_password_base_url'] = $base_url;

	unset($_SERVER['HTTP_HOST']);
	$_SERVER = array_merge($_SERVER, array(
		'SERVER_NAME' => '192.0.2.10',
		'SERVER_ADDR' => '192.0.2.10',
		'SERVER_PORT' => '443',
	), $server);

	try {
		$left = \cacti_fixture_source_block(
			dirname(__DIR__, 4) . '/auth_changepassword.php',
			__NAMESPACE__,
			"/^if \\(isset_request_var\\('ref'\\)\\) \\{\\n(.*?)^\\tif \\(!\\\$valid\\) \\{/ms"
		);
	} finally {
		$_SERVER = $saved;
	}

	return $left['valid'];
}

test('a ref naming another host is refused when the server is addressed by IP', function () {
	expect(ref_is_valid('https://other.example.test/x'))->toBeFalse()
		->and(ref_is_valid('https://198.51.100.7/x'))->toBeFalse()
		->and(ref_is_valid('//other.example.test/x'))->toBeFalse()
		->and(ref_is_valid('https://cacti.example.test.other.example.test/x'))->toBeFalse()
		->and(ref_is_valid('https://cacti-poller01.other.example.test/x'))->toBeFalse();
});

test('a relative ref and a ref naming this server are accepted', function () {
	expect(ref_is_valid('graph_view.php?action=tree'))->toBeTrue()
		->and(ref_is_valid('/cacti/graph_view.php'))->toBeTrue()
		->and(ref_is_valid('https://192.0.2.10/cacti/graph_view.php'))->toBeTrue()
		->and(ref_is_valid('https://cacti.example.test/cacti/graph_view.php'))->toBeTrue();
});

test('a ref naming the server by hostname is accepted when the request used its IP, and the reverse', function () {
	$by_ip = array('HTTP_HOST' => '192.0.2.10');

	expect(ref_is_valid('https://cacti.example.test/cacti/graph_view.php', $by_ip))->toBeTrue()
		->and(ref_is_valid('https://CACTI.Example.Test./cacti/', $by_ip))->toBeTrue()
		->and(ref_is_valid('https://cacti-poller01/cacti/', $by_ip, ''))->toBeTrue()
		->and(ref_is_valid('https://192.0.2.10/cacti/', array('HTTP_HOST' => 'cacti.example.test', 'SERVER_NAME' => 'cacti.example.test')))->toBeTrue()
		->and(ref_is_valid('https://monitor.example.test/cacti/', array('HTTP_HOST' => 'monitor.example.test:8443', 'SERVER_PORT' => '80'), ''))->toBeTrue()
		->and(ref_is_valid('https://cacti.example.test/cacti/', $by_ip, ''))->toBeFalse();
});

test('a ref naming this server on a port it is not reached on is refused', function () {
	expect(ref_is_valid('https://cacti.example.test:443/cacti/'))->toBeTrue()
		->and(ref_is_valid('http://cacti.example.test:80/cacti/'))->toBeTrue()
		->and(ref_is_valid('https://cacti.example.test:8443/cacti/', array('HTTP_HOST' => 'cacti.example.test:8443')))->toBeTrue()
		->and(ref_is_valid('https://cacti.example.test:8080/cacti/'))->toBeFalse()
		->and(ref_is_valid('https://192.0.2.10:22/'))->toBeFalse();
});

test('a ref carrying credentials, another scheme, a backslash or a line break is refused', function () {
	expect(ref_is_valid('https://user:secret@192.0.2.10/cacti/'))->toBeFalse()
		->and(ref_is_valid('javascript:alert(1)'))->toBeFalse()
		->and(ref_is_valid('JavaScript://cacti.example.test/%0aalert(1)'))->toBeFalse()
		->and(ref_is_valid('data:text/html,x'))->toBeFalse()
		->and(ref_is_valid('https:other.example.test'))->toBeFalse()
		->and(ref_is_valid('///other.example.test/x'))->toBeFalse()
		->and(ref_is_valid('/\\other.example.test/x'))->toBeFalse()
		->and(ref_is_valid('https://cacti.example.test\\@other.example.test/'))->toBeFalse()
		->and(ref_is_valid("graph_view.php\r\nLocation: https://other.example.test/"))->toBeFalse()
		->and(ref_is_valid(' //other.example.test/x'))->toBeFalse();
});

test('the ref host is never resolved', function () {
	$GLOBALS['change_password_lookups'] = array();

	ref_is_valid('https://other.example.test/x');
	ref_is_valid('https://cacti.example.test/cacti/');

	expect($GLOBALS['change_password_lookups'])->toBe(array());
});