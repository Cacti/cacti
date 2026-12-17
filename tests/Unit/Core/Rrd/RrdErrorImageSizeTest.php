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

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('dejavu_paths');
});

test('the error image has the requested size, or its own when that cannot be drawn', function (mixed $width, mixed $height, array $size): void {
	$GLOBALS['dejavu_paths'] = [];

	$image = getimagesizefromstring(rrdtool_create_error_image('ERROR: sample', $width, $height));

	expect([$image[0], $image[1]])->toBe($size);
})->with([
	'requested'   => ['300', '100', [300, 100]],
	'scaled'      => [212.5, 62.5, [212, 62]],
	'default'     => ['', '', [450, 200]],
	'zero'        => ['0', '0', [450, 200]],
	'negative'    => ['-5', '100', [450, 200]],
	'not numeric' => ['wide', '100', [450, 200]],
	'too large'   => ['1000000', '1000000', [450, 200]]
]);

test('a file error is shown without control characters', function (): void {
	expect(rrdtool_parse_error("ERROR: opening '/missing/a.rrd': No such file or directory"))->not->toMatch('/[\x00-\x09\x0b-\x1f]/');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
