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

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/utility.php';

// support.php returns early under the test-bootstrap gate, so only its function
// declarations load here.
require_once dirname(__DIR__, 4) . '/support.php';

/**
 * Permission keys can embed table names taken from the database user's grants,
 * so the support page must HTML-escape them along with the database name.
 */
test('show_database_permissions escapes permission keys and database names', function () {
	ob_start();
	show_database_permissions([
		'cacti<b>' => [
			'SELECT ON <script>alert(1)</script>' => true,
			'INSERT'                              => false,
		],
	]);
	$html = ob_get_clean();

	expect($html)
		->not->toContain('<script>')
		->not->toContain('cacti<b>')
		->toContain('SELECT ON &lt;script&gt;alert(1)&lt;/script&gt;')
		->toContain('cacti&lt;b&gt;')
		->toContain('INSERT');
});
