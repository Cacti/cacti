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
		. "; requires PHP 8.1 or later\n"
		. "requires the thold plugin\n"
		. "compat = 1.3.0\r"
		. "longname = Flow = View\n"
		. "author\n";

	expect(plugin_parse_info_string($content))->toBe([
		'name'     => 'flowview',
		'compat'   => '1.3.0',
		'longname' => 'Flow = View',
	]);
});

test('remote plugin INFO parsing handles edge cases', function ($content, $expected) {
	expect(plugin_parse_info_string($content))->toBe($expected);
})->with([
	'hash comment'      => ["# author = nobody\nauthor = Cacti", ['author' => 'Cacti']],
	'indented line'     => ["\t  compat = 1.3.0  ", ['compat' => '1.3.0']],
	'empty value'       => ['email = ', ['email' => '']],
	'missing key'       => ['= value', []],
	'duplicate key'     => ["author = a\nauthor = b", ['author' => 'b']],
	'mixed case key'    => ['LongName = Foo', ['longname' => 'Foo']],
	'double quoted'     => ['longname = "Foo Bar"', ['longname' => 'Foo Bar']],
	'single quoted'     => ["longname = 'Foo'", ['longname' => 'Foo']],
	'unbalanced quotes' => ['longname = "Foo', ['longname' => '"Foo']],
]);

test('remote plugin INFO fields map to plugin_available columns', function () {
	$content = "[info]\nlongname = FlowView\nauthor = The Cacti Group\n"
		. "homepage = https://www.cacti.net\ncompat = 1.3.0\nrequires = thold:1.0\n";

	expect(plugin_info_remote_fields($content))->toBe([
		'compat'      => '1.3.0',
		'requires'    => 'thold:1.0',
		'description' => 'FlowView',
		'webpage'     => 'https://www.cacti.net',
		'author'      => 'The Cacti Group',
	]);

	expect(plugin_info_remote_fields(''))->toBe([
		'compat'      => '',
		'requires'    => '',
		'description' => '',
		'webpage'     => '',
		'author'      => '',
	]);
});
