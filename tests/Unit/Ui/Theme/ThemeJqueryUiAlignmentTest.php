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

function read_theme_jquery_ui_css(string $theme): string {
	$path = dirname(__DIR__, 4) . "/include/themes/$theme/jquery-ui.css";

	expect(is_file($path))->toBeTrue("Missing jquery-ui.css for theme [$theme]");

	$css = file_get_contents($path);

	expect($css)->not->toBeFalse();

	return $css;
}

test('all in-tree theme jquery ui bundles are aligned to 1.14.x', function () {
	$themes = array_map('basename', glob(dirname(__DIR__, 4) . '/include/themes/*', GLOB_ONLYDIR));

	expect(count($themes))->toBeGreaterThanOrEqual(10)
		->and($themes)->toContain('modern', 'midwinter');

	foreach ($themes as $theme) {
		$css = read_theme_jquery_ui_css($theme);

		expect($css)->toMatch('/jQuery UI - v1\.14\./', $theme)
			->and($css)->not->toContain('jQuery UI - v1.12.1');
	}
});



test('midwinter keeps its custom select overrides in valid css', function () {
	$folder = dirname(__DIR__, 4) . '/include/themes/midwinter';
	$css    = file_get_contents($folder . '/jquery-ui.midwinter.css');

	expect($css)->toContain('.ui-multiselect, .ui-multiselect-button, .ui-selectmenu-button {')
		->and($css)->toContain('background: var(--background-progress);')
		->and(file_get_contents($folder . '/main.css'))->toContain("@import url('jquery-ui.midwinter.css")
		// nested rules and unbalanced braces are dropped by a browser
		->and($css)->not->toMatch('/&[:.]/')
		->and(substr_count($css, '{'))->toBe(substr_count($css, '}'))
		->and($css)->not->toContain('-webkit-tap-highlight-color: 1px solid');
});
