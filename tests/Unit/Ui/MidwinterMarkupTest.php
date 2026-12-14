<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Links of the midwinter theme are closed once, and the color of preformatted
 * text is one that the theme defines.
 */

test('the midwinter theme has valid links and text colors', function () {
	$theme = dirname(__DIR__, 3) . '/include/themes/midwinter';
	$core  = file_get_contents($theme . '/css/media/core.css');
	$all   = '';

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($theme, FilesystemIterator::SKIP_DOTS)) as $file) {
		if ($file->getExtension() == 'css') {
			$all .= file_get_contents($file->getPathname());
		}
	}

	expect(file_get_contents($theme . '/main.js'))->not->toContain('</>');

	preg_match('/^pre \{\s*color: var\((--[a-z-]+)\);/m', $core, $matches);

	expect($matches)->toHaveCount(2)
		->and($all)->toMatch('/' . preg_quote($matches[1], '/') . '\s*:/');
});
