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

test('CSV parsers and exporters must not regress to unquoted output or implicit str_getcsv escape (Mutation Protection)', function () {
	$root = dirname(__DIR__, 2);

	expect((string) file_get_contents($root . '/lib/functions.php'))->not->toContain('ltrim($value, " \t\n\r\0\x0B")');
	expect((string) file_get_contents($root . '/lib/auth.php'))->not->toMatch('/str_getcsv\(\s*\$r\s*\)/');
	expect((string) file_get_contents($root . '/color.php'))->not->toContain("str_getcsv(\$color_line, ',', '\"', '\\\\')");
	expect((string) file_get_contents($root . '/automation_devices.php'))->not->toContain("\$host['\$h']");
});
