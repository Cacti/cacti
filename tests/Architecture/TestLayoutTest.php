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

/**
 * Paths of every file below one test directory, relative to tests/.
 *
 * @return list<string>
 */
function cacti_test_layout_files(string $directory): array {
	$tests = dirname(__DIR__);
	$paths = [];

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tests . '/' . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
		$paths[] = substr($file->getPathname(), strlen($tests) + 1);
	}

	return $paths;
}

// Pest collects only *Test.php, so a test file with another name never runs.
test('every PHP file in a suite directory is named like a test', function (string $directory) {
	$php = array_filter(cacti_test_layout_files($directory), fn (string $path): bool => str_ends_with($path, '.php'));

	expect($php)->not->toBeEmpty()
		->each->toEndWith('Test.php');
})->with(['Architecture', 'Behaviour', 'Coverage', 'Integration', 'Unit']);

test('suite folders use PascalCase', function (string $directory) {
	expect(cacti_test_layout_files($directory))
		->each->toMatch('#^(?:[A-Z][A-Za-z0-9]*/)+[^/]+$#');
})->with(['Architecture', 'Behaviour', 'Coverage', 'Integration', 'Unit']);

test('unit tests sit in a category folder', function () {
	expect(cacti_test_layout_files('Unit'))
		->each->toMatch('#^Unit/[^/]+/#');
});
