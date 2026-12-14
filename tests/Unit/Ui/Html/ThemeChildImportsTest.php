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

/*
 * A child theme names its parent in three places: the `parent` file that
 * get_theme_paths() reads, the @import in main.css and the include in
 * rrdtheme.php. Only the first is read by PHP, so these checks keep the other
 * two in step with it. The child's own stylesheets must carry the md5 of the
 * file they load, because browsers cache the imported sheet by that URL. The
 * parent import is checked structurally instead: it must name the declared
 * parent's main.css and carry a cache buster, but the value is not compared,
 * so a parent change does not fail this test. include/themes/midwinter/update_hash.php
 * refreshes it for every child in one run.
 */

/**
 * Lists the theme directories that declare a parent theme.
 *
 * @return array<string, array{string}> Dataset of theme name => [theme name]
 */
function theme_child_imports_children() : array {
	$children = [];

	foreach (glob(dirname(__DIR__, 4) . '/include/themes/*/parent') as $file) {
		$theme            = basename(dirname($file));
		$children[$theme] = [$theme];
	}

	return $children;
}

test('child theme imports carry the md5 of the stylesheets the child ships', function (string $theme) {
	$dir    = dirname(__DIR__, 4) . '/include/themes/' . $theme;
	$parent = trim(file_get_contents($dir . '/parent'));

	preg_match_all('/@import\s+(?:url\(\s*)?[\'"]([^\'"?]+)\?([0-9a-f]{32})[\'"]/', file_get_contents($dir . '/main.css'), $imports, PREG_SET_ORDER);

	expect($imports)->not->toBeEmpty();

	$own = 0;

	foreach ($imports as [, $path, $hash]) {
		expect(is_file($dir . '/' . $path))->toBeTrue($theme . ' imports missing ' . $path);

		if ($path === '../' . $parent . '/main.css') {
			continue;
		}

		$own++;

		expect($hash)->toBe(md5_file($dir . '/' . $path), $theme . '/main.css has a stale hash for ' . $path);
	}

	expect($own)->toBeGreaterThan(0);
})->with(theme_child_imports_children());

test('child theme imports its declared parent ahead of its own stylesheets', function (string $theme) {
	$dir    = dirname(__DIR__, 4) . '/include/themes/' . $theme;
	$parent = trim(file_get_contents($dir . '/parent'));
	$css    = file_get_contents($dir . '/main.css');

	expect(is_file(dirname($dir) . '/' . $parent . '/main.css'))->toBeTrue($theme . ' names a parent without a main.css');
	expect(is_file(dirname($dir) . '/' . $parent . '/parent'))->toBeFalse($theme . ' parent must not itself inherit');

	preg_match_all('/@import\s+(?:url\(\s*)?[\'"]([^\'"?]+)(?:\?[0-9a-f]{32})?[\'"]/', $css, $imports);

	// The child's palette must load after the parent's so that, at equal specificity, it wins.
	expect($imports[1][0])->toBe('../' . $parent . '/main.css');
	expect(count($imports[1]))->toBeGreaterThan(1);
	expect($css)->toMatch('/@import \'\.\.\/' . preg_quote($parent, '/') . '\/main\.css\?[0-9a-f]{32}\'/');
})->with(theme_child_imports_children());

test('child palettes override the parent instead of repeating it', function (string $theme) {
	$themes = dirname(__DIR__, 4) . '/include/themes/';
	$parent = trim(file_get_contents($themes . $theme . '/parent'));
	$read   = static function (string $file) : array {
		$palette = [];

		preg_match_all('/(\[data-theme-color=\'(?:dark|light)\'\])\s*\{(.*?)\n\}/s', file_get_contents($file), $blocks, PREG_SET_ORDER);

		foreach ($blocks as [, $selector, $body]) {
			preg_match_all('/^\s*([\w-]+)\s*:\s*(.*?);\s*$/m', $body, $declarations, PREG_SET_ORDER);

			foreach ($declarations as [, $name, $value]) {
				$palette[$selector][$name] = trim($value);
			}
		}

		return $palette;
	};

	$child      = $read($themes . $theme . '/css/pre/colors.css');
	$inherited  = $read($themes . $parent . '/css/pre/colors.css');

	expect($child)->not->toBeEmpty();

	foreach ($child as $selector => $declarations) {
		foreach ($declarations as $name => $value) {
			expect(($inherited[$selector][$name] ?? null) === $value)->toBeFalse($theme . ' repeats the parent value of ' . $name . ' in ' . $selector);
		}
	}
})->with(theme_child_imports_children());

test('child theme stylesheet and graph colors load the declared parent', function (string $theme) {
	$dir    = dirname(__DIR__, 4) . '/include/themes/' . $theme;
	$parent = trim(file_get_contents($dir . '/parent'));

	expect(file_get_contents($dir . '/main.css'))->toContain('@import \'../' . $parent . '/main.css?');
	expect(file_get_contents($dir . '/rrdtheme.php'))->toContain('include __DIR__ . \'/../' . $parent . '/rrdtheme.php\';');
})->with(theme_child_imports_children());
