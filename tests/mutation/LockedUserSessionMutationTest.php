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

test('auth_login.php must start session before regenerating after cacti_session_destroy (Mutation Protection)', function () {
	$src = (string) file_get_contents(dirname(__DIR__, 2) . '/auth_login.php');

	expect($src)->not->toMatch('/cacti_session_destroy\(\);\s*cacti_session_start\(true\)/');
	expect($src)->toMatch('/cacti_session_destroy\(\);\s*cacti_session_start\(\);\s*cacti_session_regenerate\(\);/');
});
