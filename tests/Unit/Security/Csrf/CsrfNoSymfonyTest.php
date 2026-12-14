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
 * CSRF protection is Cacti's own code in lib/Csrf.  Nothing outside the
 * Composer tree may reach for the Symfony security components again, or the
 * packages could not be dropped from composer.json.
 */

$root = dirname(__DIR__, 4);

test('no PHP source outside include/vendor uses the Symfony security components', function () use ($root) {
	// Built from parts so this file does not match itself.
	$needles = ['Symfony' . '\\Component\\Security\\', 'Symfony' . '\\\\Component\\\\Security\\\\'];
	$found   = [];
	$scanned = 0;

	$files = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
			fn (SplFileInfo $file) : bool => !in_array($file->getFilename(), ['.git', 'node_modules', 'vendor', 'cache', 'log', 'rra'], true)
		)
	);

	foreach ($files as $file) {
		if ($file->getExtension() !== 'php') {
			continue;
		}

		$scanned++;
		$source = (string) file_get_contents($file->getPathname());

		foreach ($needles as $needle) {
			if (stripos($source, $needle) !== false) {
				$found[] = substr($file->getPathname(), strlen($root) + 1);
			}
		}
	}

	expect($scanned)->toBeGreaterThan(1000)
		->and($found)->toBe([]);
});

test('the CSRF library loads its own classes without Composer', function () use ($root) {
	$library = (string) file_get_contents($root . '/lib/csrf.php');

	foreach (glob($root . '/lib/Csrf/*.php') as $file) {
		expect($library)->toContain("require_once __DIR__ . '/Csrf/" . basename($file) . "';");
	}
});

test('the CSRF library does not mention Symfony at all', function () use ($root) {
	$files = [...glob($root . '/lib/Csrf/*.php'), $root . '/lib/csrf.php'];

	expect(count($files))->toBeGreaterThan(5);

	foreach ($files as $file) {
		expect(stripos((string) file_get_contents($file), 'sym' . 'fony'))->toBeFalse();
	}
});
