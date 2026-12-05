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

test('host.php must pass explicit escape to fputcsv() (Mutation Protection)', function () {
	$hostSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/host.php');

	expect($hostSrc)->not->toMatch('/fputcsv\([^,]+,[^,)]+\)/');
	expect($hostSrc)->toContain('array_diff_key($h, $credentials)');
});
