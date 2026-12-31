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
 * get_current_page() must name the script that actually ran, even when the
 * request carries a trailing path segment. These tests assert the returned
 * string only; they drive no HTTP.
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'get_current_page', 'CurrentPageResolution');

afterEach(function () {
	unset($_SERVER['SCRIPT_NAME'], $_SERVER['SCRIPT_FILENAME'], $_SERVER['PHP_SELF']);
});

it('names the executed file when SCRIPT_NAME carries extra path info', function () {
	$_SERVER['SCRIPT_NAME']     = '/cacti/graph_view.php/extra.php';
	$_SERVER['SCRIPT_FILENAME'] = '/var/www/html/cacti/graph_view.php';
	unset($_SERVER['PHP_SELF']);

	expect(CurrentPageResolution\get_current_page())->toBe('graph_view.php');
});

it('names the page normally when the request has no extra path info', function () {
	$_SERVER['SCRIPT_NAME']     = '/cacti/graph_view.php';
	$_SERVER['SCRIPT_FILENAME'] = '/var/www/html/cacti/graph_view.php';
	unset($_SERVER['PHP_SELF']);

	expect(CurrentPageResolution\get_current_page())->toBe('graph_view.php');
});

it('still returns the full SCRIPT_NAME path when basename is false', function () {
	$_SERVER['SCRIPT_NAME']     = '/cacti/graph_view.php';
	$_SERVER['SCRIPT_FILENAME'] = '/var/www/html/cacti/graph_view.php';

	expect(CurrentPageResolution\get_current_page(false))->toBe('/cacti/graph_view.php');
});
