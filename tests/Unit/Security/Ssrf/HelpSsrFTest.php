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
 * Tests for SSRF hardening in help.php.
 *
 * help.php no longer fetches documentation on the server. It reduces the page
 * parameter to a bare file name and hands the browser a www.cacti.net/docs
 * URL, or a file under the local docs folder, so there is no outbound request
 * to steer.
 */

$helpPath = __DIR__ . '/../../../../help.php';

test('help.php reduces the page parameter to a bare file name', function () use ($helpPath) {
	$contents = file_get_contents($helpPath);

	expect($contents)->toContain("\$page = preg_replace('/[^A-Za-z0-9_.\\-]/', '', basename(get_request_var('page')));")
		->and($contents)->toContain("\$page = preg_replace('/\\.(html|md)\$/i', '', \$page);");
});

test('help.php makes no server-side request and links the documentation site directly', function () use ($helpPath) {
	$contents = file_get_contents($helpPath);

	expect($contents)->not->toContain('cacti_http(')
		->and($contents)->not->toMatch('/file_get_contents\(|curl_|fopen\(|stream_context_create\(|fsockopen\(/')
		->and($contents)->toContain("'location' => 'https://www.cacti.net/docs/' . \$page . '.html'");
});

test('help.php only serves local documentation from the docs folder', function () use ($helpPath) {
	$contents = file_get_contents($helpPath);

	expect($contents)->toContain("file_exists(\$config['base_path'] . '/docs/' . \$page . '.html')")
		->and($contents)->toContain("file_exists(\$config['base_path'] . '/docs/' . \$page . '.md')");
});
