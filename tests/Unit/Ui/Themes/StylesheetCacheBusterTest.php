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

// update_hash.php gives every stylesheet import the MD5 of the file it names.
test('every stylesheet cache buster matches the file it imports', function () {
	$themes = dirname(__DIR__, 4) . '/include/themes';
	$stale  = [];
	$found  = 0;

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($themes, FilesystemIterator::SKIP_DOTS)) as $file) {
		if (strtolower($file->getExtension()) !== 'css') {
			continue;
		}

		preg_match_all('/@import (?:url\()?[\'"]([^\'"?]+)\?([0-9a-f]{32})/', file_get_contents($file->getPathname()), $imports, PREG_SET_ORDER);

		foreach ($imports as [, $target, $hash]) {
			$found++;

			if (md5_file($file->getPath() . '/' . $target) !== $hash) {
				$stale[] = substr($file->getPathname(), strlen($themes) + 1) . ': ' . $target;
			}
		}
	}

	expect($found)->toBeGreaterThan(0)
		->and($stale)->toBe([]);
});
