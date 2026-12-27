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

// Pest resolves relative paths in tests/Pest.php from include/tests. A binding
// that matches no directory is dropped without an error, so check them here.
test('tests/Pest.php binds the shared test case to unit tests', function () {
	expect($this)->toBeInstanceOf(Cacti\Tests\Helpers\CactiTestCase::class);
});

test('every path in tests/Pest.php is absolute and names a test directory or file', function () {
	$source = file_get_contents(dirname(__DIR__, 2) . '/Pest.php');

	preg_match_all('/->in\(([^;]+)\);/', $source, $calls);

	$targets = explode(', ', implode(', ', $calls[1]));

	expect($targets)->not->toBe([''])
		->each->toMatch("/^__DIR__ \. '\/[^']+'$/");

	foreach ($targets as $target) {
		$path = dirname(__DIR__, 2) . substr($target, strlen("__DIR__ . '"), -1);

		expect(is_dir($path) || is_file($path))->toBeTrue($path . ' does not exist');
	}
});
