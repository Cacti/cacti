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
 * Runs the unchanged script list of html_common_header() and prints each
 * script it includes with whether it is loaded async.
 *
 *   php HeaderScriptAsyncProbe.php
 */

namespace CactiHeaderScriptAsync;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['header_scripts'] = array();

function get_md5_include_js($path, $async = false) {
	$GLOBALS['header_scripts'][basename($path)] = $async;

	return '';
}

\cacti_fixture_source_block(dirname(__DIR__, 3) . '/lib/html.php', __NAMESPACE__,
	"/^(\tprint get_md5_include_js\('include\/js\/screenfull\.js'.*?\n\tprint get_md5_include_js\('include\/js\/billboard\.js'\);\n)/ms");

print json_encode($GLOBALS['header_scripts']);
