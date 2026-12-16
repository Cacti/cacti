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
 * help.php hands the browser a www.cacti.net/docs address and makes no
 * request of its own, so a page name cannot steer a server-side fetch.
 */

$helpPath = __DIR__ . '/../../../../help.php';

test('help.php makes no server-side request for a help page', function () use ($helpPath) {
	$contents = file_get_contents($helpPath);

	expect($contents)->not->toContain('file_get_contents(');
	expect($contents)->not->toContain('cacti_http(');
	expect($contents)->not->toContain('curl_');
});
