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

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once __DIR__ . '/../../../include/global.php';
require_once __DIR__ . '/../../../lib/functions.php';

// --- get_current_script_name ---

test('get_current_script_name function exists', function (): void {
	expect(function_exists('get_current_script_name'))->toBeTrue();
});

test('get_current_script_name returns a string', function (): void {
	$_SERVER['SCRIPT_NAME']     = '/cacti/index.php';
	$_SERVER['SCRIPT_FILENAME'] = '/var/www/html/cacti/index.php';

	expect(get_current_script_name())->toBeString();
});

test('get_current_script_name returns the basename of the executed file', function (): void {
	$_SERVER['SCRIPT_NAME']     = '/cacti/index.php';
	$_SERVER['SCRIPT_FILENAME'] = '/var/www/html/cacti/index.php';

	expect(get_current_script_name())->toBe('index.php');
});

test('get_current_script_name strips leading path segments', function (): void {
	$_SERVER['SCRIPT_NAME'] = '/var/www/html/cacti/graph_view.php';
	unset($_SERVER['SCRIPT_FILENAME']);

	expect(get_current_script_name())->toBe('graph_view.php');
});

test('get_current_script_name returns empty string when no server vars set', function (): void {
	unset($_SERVER['SCRIPT_NAME'], $_SERVER['SCRIPT_FILENAME']);

	expect(get_current_script_name())->toBe('');
});
