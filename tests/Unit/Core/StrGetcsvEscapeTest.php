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
 * PHP 8.4 deprecates calling str_getcsv() without $escape. The color CSV
 * import and the Basic Auth map file pass '\\', the value PHP has always
 * defaulted to, so a backslash before a quote inside a quoted field still
 * keeps that quote in the field. Both production functions are loaded
 * unchanged into this namespace with stubs that keep the real signatures.
 */

namespace CactiStrGetcsvEscapeTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function read_config_option($config_name, $force = false) {
	return $GLOBALS['str_getcsv_escape_fixture']['options'][$config_name] ?? '';
}

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['str_getcsv_escape_fixture']['log'][] = $string;
}

function isset_request_var($variable) {
	return false;
}

if (!function_exists(__NAMESPACE__ . '\\get_basic_auth_username')) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/auth.php', 'get_basic_auth_username', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/color.php', 'color_import_processor', __NAMESPACE__);
}

/**
 * Run $callback and return its result with the deprecations it raised.
 */
function with_deprecations(callable $callback) : array {
	$deprecations = array();

	set_error_handler(function (int $severity, string $message) use (&$deprecations) : bool {
		if ($severity === E_DEPRECATED) {
			$deprecations[] = $message;
		}

		return true;
	});

	try {
		$result = $callback();
	} finally {
		restore_error_handler();
	}

	return array($result, $deprecations);
}

beforeEach(function () {
	$this->mapfile = tempnam(sys_get_temp_dir(), 'cacti-basic-map-');

	file_put_contents($this->mapfile, "EXAMPLE\\\\alice,alice\nbob,\"svc\\\"x\"\n");

	$GLOBALS['str_getcsv_escape_fixture'] = array(
		'options' => array('auth_method' => 2, 'path_basic_mapfile' => $this->mapfile),
		'log'     => array(),
	);

	unset($_SERVER['REMOTE_USER'], $_SERVER['REDIRECT_REMOTE_USER'], $_SERVER['PHP_AUTH_USER']);
});

afterEach(function () {
	unlink($this->mapfile);

	unset($_SERVER['REMOTE_USER'], $GLOBALS['str_getcsv_escape_fixture']);
});

test('the Basic Auth map file maps a domain account without a CSV deprecation', function () {
	$_SERVER['REMOTE_USER'] = 'EXAMPLE\\alice';

	[$username, $deprecations] = with_deprecations(fn () => get_basic_auth_username());

	expect($username)->toBe('alice')
		->and($deprecations)->toBe(array());
});

test('the Basic Auth map file keeps a backslash-escaped quote inside a quoted field', function () {
	$_SERVER['REMOTE_USER'] = 'bob';

	[$username, $deprecations] = with_deprecations(fn () => get_basic_auth_username());

	expect($username)->toBe('svc\\"x')
		->and($deprecations)->toBe(array());
});

test('the color CSV import keeps a backslash-escaped quote inside a quoted field', function () {
	$lines = array("name,hex\n", "\"Sky \\\"blue\\\"\",ZZZZZZ\n");

	[$result, $deprecations] = with_deprecations(fn () => color_import_processor($lines));

	expect($result)->toBe(array(
		'<b>HEADER LINE PROCESSED OK</b>:  <br>Columns found where: (name, hex)<br>',
		'<strong>INSERT SKIPPED, INVALID HEX:</strong> (ZZZZZZ,Sky \\&quot;blue\\&quot;)',
	))->and($deprecations)->toBe(array());
});
