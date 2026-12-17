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
 * With Web Basic authentication the map file is read on every request.
 * Reading it must not raise a PHP message for an ordinary line, a line with
 * one column, or under PHP 8.4, where str_getcsv() wants its escape argument.
 */

namespace BasicAuthMapFileTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'get_basic_auth_username', __NAMESPACE__);

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

$GLOBALS['basic_map_file'] = '';
$GLOBALS['basic_map_log']  = [];

function is_trusted_proxy() : bool {
	return false;
}

function read_config_option(string $name) : mixed {
	return $name == 'path_basic_mapfile' ? $GLOBALS['basic_map_file'] : '';
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
	$GLOBALS['basic_map_log'][] = $message;
}

/**
 * Map a server-supplied username through a map file.
 *
 * @param string $remote_user The REMOTE_USER value.
 * @param string $map         The map file contents.
 *
 * @return array The mapped username and the PHP messages raised on the way.
 */
function basic_map_lookup(string $remote_user, string $map) : array {
	$GLOBALS['basic_map_file'] = tempnam(sys_get_temp_dir(), 'cacti-map-');
	file_put_contents($GLOBALS['basic_map_file'], $map);

	$previous               = $_SERVER['REMOTE_USER'] ?? null;
	$_SERVER['REMOTE_USER'] = $remote_user;
	$messages               = [];

	set_error_handler(function (int $level, string $message) use (&$messages) : bool {
		$messages[] = $message;

		return true;
	});

	try {
		$username = get_basic_auth_username();
	} finally {
		restore_error_handler();
		unlink($GLOBALS['basic_map_file']);

		if ($previous === null) {
			unset($_SERVER['REMOTE_USER']);
		} else {
			$_SERVER['REMOTE_USER'] = $previous;
		}
	}

	return [$username, $messages];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('basic_map_log');
});

beforeEach(function () : void {
	$GLOBALS['basic_map_log'] = [];
	$_SESSION[SESS_USER_ID]   = 1;
});

test('a mapped account is returned without a PHP message', function () : void {
	expect(basic_map_lookup('jsmith', "other,o\n\njsmith, john \n"))->toBe(['john', []]);
});

test('a line with one column is read without a PHP message', function () : void {
	expect(basic_map_lookup('jsmith', "lonely\njsmith,john\n"))->toBe(['john', []]);
});

test('a quoted column keeps its comma', function () : void {
	expect(basic_map_lookup('smith, j', "\"smith, j\",john\n"))->toBe(['john', []]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
