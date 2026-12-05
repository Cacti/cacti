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

test('develop PHP files do not call deprecated curl_close()', function () {
	$root  = dirname(__DIR__, 3);
	$files = [
		'lib/functions.php',
		'tests/integration/HtmxLoaderTest.php',
		'tests/e2e/support_lockout_probe.php',
		'tests/e2e/support_triage_probe.php',
	];

	foreach ($files as $rel) {
		$src = (string) file_get_contents($root . '/' . $rel);
		expect($src)->not->toMatch('/\bcurl_close\s*\(/');
	}
});
