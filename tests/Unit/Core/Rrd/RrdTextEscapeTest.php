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

test('graph text keeps its alignment codes, formats and markup', function (string $text, string $escaped): void {
	expect(rrdtool_escape_string($text))->toBe($escaped);
})->with([
	'newline code'     => ['Current\n', 'Current\n'],
	'left code'        => ['Left\l', 'Left\l'],
	'right code'       => ['Right\r', 'Right\r'],
	'justify code'     => ['Justify\j', 'Justify\j'],
	'tab code'         => ['a\tb', 'a\tb'],
	'colon'            => ['Total In: ', 'Total In\: '],
	'escaped colon'    => ['a\:b', 'a\\\\:b'],
	'inner backslash'  => ['C:\data', 'C\:\data'],
	'percent'          => ['5% %8.2lf %s', '5% %8.2lf %s'],
	'markup'           => ['<b>In</b> &amp; out', '<b>In</b> &amp; out'],
	'drive path'       => ['D:/rra/x.rrd', 'D\:/rra/x.rrd']
]);

test('a final backslash cannot join the text to the next option', function (): void {
	expect(rrdtool_escape_string('In\\'))->toBe('In&#92;')
		->and(rrdtool_escape_string('In\\   '))->toBe('In&#92;   ')
		->and(rrdtool_escape_string('In\\\\'))->toBe('In\\&#92;');
});

test('GPRINT text is escaped only when the preset supplies the conversion', function (): void {
	expect(rrdtool_escape_gprint_text('50% of: ', '%8.2lf %s'))->toBe('50%% of\: ')
		->and(rrdtool_escape_gprint_text('50%% of ', '%8.2lf %s'))->toBe('50%% of ')
		->and(rrdtool_escape_gprint_text('%6.1lf', ''))->toBe('%6.1lf');
});

test('a preset without a conversion of its own leaves the one in the text alone', function () : void {
	expect(rrdtool_escape_gprint_text('Load %5.1lf', ' %%'))->toBe('Load %5.1lf')
		->and(rrdtool_escape_gprint_text('Load %5.1lf', ' %s'))->toBe('Load %5.1lf')
		->and(rrdtool_escape_gprint_text('Load %5.1lf', ' %S%%'))->toBe('Load %5.1lf')
		->and(rrdtool_escape_gprint_text('50% ', '%%%5.1lf'))->toBe('50%% ')
		->and(rrdtool_escape_gprint_text('50% ', '%H:%M:strftime'))->toBe('50%% ');
});

test('a time format uses %s and %S as conversions', function () : void {
	expect(rrdtool_escape_gprint_text('a%sb', '%S:strftime'))->toBe('a%%sb')
		->and(rrdtool_escape_gprint_text('a%sb', '%s:strftime'))->toBe('a%%sb')
		->and(rrdtool_escape_gprint_text('a%sb', '%S:valstrftime'))->toBe('a%%sb')
		->and(rrdtool_escape_gprint_text('a%sb', '%S:valstrfduration'))->toBe('a%%sb');
});
