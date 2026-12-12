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

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';

test('remote plugin INFO parsing ignores lines without a delimiter', function () {
	$content = "[info]\r\n"
		. "name = flowview\r\n"
		. "; requires nothing special\n"
		. "requires the thold plugin\n"
		. "compat = 1.3.0\n"
		. "longname = Flow = View\n"
		. "author\n";

	expect(plugin_parse_info_string($content))->toBe([
		'name'     => 'flowview',
		'compat'   => '1.3.0',
		'longname' => 'Flow = View',
	]);
});
