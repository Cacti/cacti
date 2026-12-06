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

test('1.2.31 theme security, accessibility, and JS fixes do not regress (Mutation Protection)', function () {
	$themes = dirname(__DIR__, 2) . '/include/themes';

	$midJs = (string) file_get_contents($themes . '/midwinter/main.js');
	expect($midJs)->toContain('function midwinterEscape(');
	expect($midJs)->toContain("window.open('https://cacti.net', '_blank', 'noopener,noreferrer')");
	expect($midJs)->not->toContain("toggleFullscreen('')");
	expect($midJs)->not->toContain("getDocumentAttribute('data-theme-state')");

	$pawJs = (string) file_get_contents($themes . '/paw/main.js');
	expect($pawJs)->not->toContain('</a></div>');
	expect($pawJs)->toContain(".css('font-size', '20px')");

	$classicJs = (string) file_get_contents($themes . '/classic/main.js');
	expect($classicJs)->not->toContain('$(window).unbind().resize(');
});
