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

beforeEach(function () : void {
	$this->saved_server = $_SERVER;
});

afterEach(function () : void {
	$_SERVER = $this->saved_server;
});

it('names the executed file', function (string $script_name, string $script_filename, string $page) : void {
	$_SERVER['SCRIPT_NAME']     = $script_name;
	$_SERVER['SCRIPT_FILENAME'] = $script_filename;

	expect(CurrentPageResolution\get_current_page())->toBe($page);
})->with([
	'plain page'                        => ['/cacti/graph_view.php', '/var/www/html/cacti/graph_view.php', 'graph_view.php'],
	'extra path info in SCRIPT_NAME'    => ['/cacti/graph_view.php/extra.php', '/var/www/html/cacti/graph_view.php', 'graph_view.php'],
	'plugin page'                       => ['/cacti/plugins/monitor/monitor.php', '/var/www/html/cacti/plugins/monitor/monitor.php', 'monitor.php'],
	'plugin stored outside the webroot' => ['/cacti/plugins/monitor/monitor.php', '/opt/plugins/monitor/monitor.php', 'monitor.php'],
	'directory index'                   => ['/cacti/index.php', '/var/www/html/cacti/index.php', 'index.php'],
	'command line script'               => ['cli/add_device.php', 'cli/add_device.php', 'add_device.php'],
]);

it('falls back to SCRIPT_NAME when the server names no file', function (?string $script_filename) : void {
	$_SERVER['SCRIPT_NAME'] = '/cacti/graph_view.php';

	if ($script_filename === null) {
		unset($_SERVER['SCRIPT_FILENAME']);
	} else {
		$_SERVER['SCRIPT_FILENAME'] = $script_filename;
	}

	expect(CurrentPageResolution\get_current_page())->toBe('graph_view.php');
})->with(['unset' => [null], 'empty' => ['']]);

it('still returns the full SCRIPT_NAME path when basename is false', function () : void {
	$_SERVER['SCRIPT_NAME']     = '/cacti/graph_view.php';
	$_SERVER['SCRIPT_FILENAME'] = '/var/www/html/cacti/graph_view.php';

	expect(CurrentPageResolution\get_current_page(false))->toBe('/cacti/graph_view.php');
});
