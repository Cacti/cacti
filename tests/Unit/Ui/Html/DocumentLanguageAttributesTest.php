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
 * Every page shell Cacti prints declares the document language and direction
 * of the active locale on its <html> element, so a screen reader and a
 * right-to-left locale see them on the realtime graph error pages and the
 * login failure page as well as on the main shells. This walks the shipped PHP
 * files so a new page that prints a bare <html> fails.
 *
 * lib/reports.php only strips the tag from a report body and does not print
 * a page shell.
 */

test('every shipped page shell declares lang and dir on its html element', function () {
	$root    = dirname(__DIR__, 4);
	$skipped = ['include/vendor', 'tests', 'plugins', 'locales', 'lib/reports.php'];
	$bare    = [];
	$files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

	foreach ($files as $file) {
		$path = substr($file->getPathname(), strlen($root) + 1);

		if ($file->getExtension() !== 'php') {
			continue;
		}

		foreach ($skipped as $prefix) {
			if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
				continue 2;
			}
		}

		foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
			if (is_array($token) && in_array($token[0], [T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
				&& preg_match('/<html(?![a-z])(?![^>]*\blang=)/i', $token[1]) === 1) {
				$bare[] = $path . ':' . $token[2];
			}
		}
	}

	expect($bare)->toBe([]);
});
