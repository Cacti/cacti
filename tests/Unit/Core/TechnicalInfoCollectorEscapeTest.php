<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

test('utilities.php escapes Data Collector names on Technical Info (#8985)', function () : void {
	$source = file_get_contents(dirname(__DIR__, 3) . '/utilities.php');
	expect($source)->not->toBeFalse()
		->and($source)->not->toContain("GROUP_CONCAT(\n\t\t\t\tCONCAT")
		->and($source)->toContain("html_escape(\$poller['name'])")
		->and($source)->toContain("html_escape(\$poller['processes'])")
		->and($source)->toContain("html_escape(\$poller['threads'])");
});
