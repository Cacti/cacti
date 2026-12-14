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

test('a newtheme value that is not an installed theme drops the cached theme', function ($requested) {
	$previous = [$_SESSION, $_REQUEST];

	try {
		$_SESSION['selected_theme'] = 'dark';
		$_REQUEST['newtheme']       = $requested;
		cacti_apply_newtheme_request();
		expect($_SESSION)->not->toHaveKey('selected_theme');
	} finally {
		[$_SESSION, $_REQUEST] = $previous;
	}
})->with(['1', '../themes/modern', '../../../tmp/modern', [['modern']]]);

test('an installed theme name switches the session theme', function () {
	$previous = [$_SESSION, $_REQUEST];

	try {
		$_SESSION['selected_theme'] = 'dark';
		$_REQUEST['newtheme']       = 'modern';
		cacti_apply_newtheme_request();
		expect($_SESSION['selected_theme'])->toBe('modern');
	} finally {
		[$_SESSION, $_REQUEST] = $previous;
	}
});

test('without a theme change request the cached theme stays', function () {
	$previous = [$_SESSION, $_REQUEST];

	try {
		unset($_REQUEST['newtheme']);
		$_SESSION['selected_theme'] = 'dark';
		cacti_apply_newtheme_request();
		expect($_SESSION['selected_theme'])->toBe('dark');
	} finally {
		[$_SESSION, $_REQUEST] = $previous;
	}
});
