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
 * this server.  When the server is addressed by an IP address, a ref naming
 * any other host must be refused like every other invalid ref.  The unchanged
 * validation block from auth_changepassword.php runs with fixed name
 * resolution, so no lookup leaves the test.
 */

namespace CactiChangePasswordRefFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['change_password_ref'];
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function gethostbyname($host) {
	$known = array('cacti.example.test' => '192.0.2.10', 'other.example.test' => '198.51.100.7');

	return isset($known[$host]) ? $known[$host] : $host;
}

function dns_get_record($host, $type = 0) {
	return array();
}

function ref_is_valid($ref) {
	$GLOBALS['change_password_ref'] = $ref;
	$_SERVER['SERVER_NAME']         = '192.0.2.10';
	$_SERVER['SERVER_ADDR']         = '192.0.2.10';

	$left = \cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/auth_changepassword.php',
		__NAMESPACE__,
		"/^if \\(isset_request_var\\('ref'\\)\\) \\{\\n(.*?)^\\tif \\(!\\\$valid\\) \\{/ms"
	);

	return $left['valid'];
}

test('a ref naming another host is refused when the server is addressed by IP', function () {
	expect(ref_is_valid('https://other.example.test/x'))->toBeFalse()
		->and(ref_is_valid('https://198.51.100.7/x'))->toBeFalse()
		->and(ref_is_valid('//other.example.test/x'))->toBeFalse();
});

test('a relative ref and a ref naming this server are accepted', function () {
	expect(ref_is_valid('graph_view.php?action=tree'))->toBeTrue()
		->and(ref_is_valid('https://192.0.2.10/cacti/graph_view.php'))->toBeTrue()
		->and(ref_is_valid('https://cacti.example.test/cacti/graph_view.php'))->toBeTrue();
});

test('a ref carrying credentials is refused', function () {
	expect(ref_is_valid('https://user:secret@192.0.2.10/cacti/'))->toBeFalse();
});
