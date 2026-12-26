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

declare(strict_types = 1);

use PHPUnit\Framework\ExpectationFailedException;

test('toContainInOrder accepts fragments whose first occurrences are in order', function () {
	expect('guard(); write(); guard();')->toContainInOrder('guard();', 'write();')
		->toContainInOrder('guard', '()', 'write')
		->toContain('write');
});

test('toContainInOrder refuses', function (string $source, array $fragments, string $message) {
	expect(fn () => expect($source)->toContainInOrder(...$fragments))
		->toThrow(ExpectationFailedException::class, $message);
})->with([
	'a missing first fragment' => ['write();', ['guard();', 'write();'], 'Expected fragment is missing: guard();'],
	'a missing last fragment'  => ['guard();', ['guard();', 'write();'], 'Expected fragment is missing: write();'],
	'the reverse order'        => ['write(); guard();', ['guard();', 'write();'], 'Expected this fragment first: guard();'],
	'one fragment twice'       => ['guard();', ['guard();', 'guard();'], 'Expected this fragment first: guard();'],
]);

test('toContainInOrder needs at least two fragments', function () {
	expect('guard();')->toContainInOrder('guard();');
})->throws(InvalidArgumentException::class, 'at least two fragments');
