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
 * The page scripts call the table drag and drop, zoom and color picker plugins
 * as soon as they run, so html_common_header() must not load them async.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('the plugins page scripts call at once are not loaded async', function () {
	$scripts = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/HeaderScriptAsyncProbe.php');

	expect($scripts)->toMatchArray(array(
		'jquery.tablednd.js'    => false,
		'jquery.zoom.js'        => false,
		'jquery.colorpicker.js' => false,
		'jquery.hotkeys.js'     => true,
	));
});
