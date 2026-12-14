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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

test('double-quoted arguments reach RRDtool unchanged', function (string $command, string $expected): void {
	expect(rrdtool_prepare_stdin_command($command))->toBe($expected);
})->with([
	'double quotes'               => ['graph - --title="Router A"', 'graph - --title="Router A"'],
	'apostrophe, double quoted'   => ['graph - --title="Site\'s link" --width=100', 'graph - --title="Site\'s link" --width=100'],
	'windows path'                => ['info "C:\\rra\\x.rrd"', 'info "C:\\rra\\x.rrd"'],
	'apostrophe, single quoted'   => ["graph - --title='Site'\\''s link'", 'graph - --title="Site\'s link"'],
	'double quote, single quoted' => ['graph - --title=\'a "b" c\'', 'graph - --title="a "\'"\'"b"\'"\'" c"']
]);
