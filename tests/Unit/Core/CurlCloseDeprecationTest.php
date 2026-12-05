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

test('lib/functions.php does not call deprecated curl_close()', function () {
	$src = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/functions.php');

	expect($src)->not->toMatch('/\bcurl_close\s*\(/');
});
