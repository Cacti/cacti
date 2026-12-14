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
 * Automation tests a script server data input by running the script from the
 * command line. PHP defines a function wrapped in if (!function_exists()) only
 * when that statement runs, so the command line call must come after them.
 */

test('a script run from the command line calls its function after every helper is defined', function () {
	$late = array();

	foreach (glob(dirname(__DIR__, 3) . '/scripts/*.php') as $file) {
		$source = file_get_contents($file);
		$entry  = strpos($source, "call_user_func_array('");

		if ($entry === false) {
			continue;
		}

		if (preg_match('/^if \(!function_exists\(/m', $source, $match, PREG_OFFSET_CAPTURE, $entry)) {
			$late[] = basename($file);
		}
	}

	expect($late)->toBe(array());
});
