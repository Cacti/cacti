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
 * html_escape() always returns a string: null and the empty string give the
 * empty string, other values keep their encoding, including the grave accent
 * and an entity that is already encoded.
 */

test('null and the empty string escape to the empty string', function (mixed $input) {
	expect(html_escape($input))->toBe('');
})->with([null, '']);

test('html_escape without an argument returns the empty string', function () {
	expect(html_escape())->toBe('');
});

test('other values keep their encoding', function (string $input, string $expected) {
	expect(html_escape($input))->toBe($expected);
})->with([
	'markup'              => ["<b id='x'>", '&lt;b id=&apos;x&apos;&gt;'],
	'grave accent'        => ['a`b', 'a&#96;b'],
	'already encoded'     => ['Tom &amp; Jerry', 'Tom &amp; Jerry'],
	'zero'                => ['0', '0'],
]);
