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
 * Runs the unchanged GET guard of include/global.php, the block that starts at
 * "check for save actions using GET", for one request and prints the response
 * status and whether the request got past the guard to the page dispatch.
 *
 * argv[1]: JSON {method, script, get, post}
 * argv[2]: optional global.php to read, for a mutation run outside the tree
 */

namespace CactiGetActionGuardProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/csrf_refused_get.php';

$request = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$global  = $argv[2] ?? $root . '/include/global.php';

$_SERVER['REQUEST_METHOD'] = $request['method'];
$_SERVER['SCRIPT_NAME']    = '/cacti/' . $request['script'];
$_GET                      = $request['get'];
$_POST                     = $request['post'];
$_REQUEST                  = array_merge($_GET, $_POST);

function isset_request_var($variable) {
	return isset($_REQUEST[$variable]);
}

function get_nfilter_request_var($variable, $default = '') {
	return $_REQUEST[$variable] ?? $default;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
}

function get_client_addr() {
	return '192.0.2.1';
}

$GLOBALS['dispatched'] = false;

register_shutdown_function(static function () : void {
	print json_encode(array(
		'status'     => http_response_code(),
		'dispatched' => $GLOBALS['dispatched'],
	));
});

cacti_fixture_source_block(
	$global,
	__NAMESPACE__,
	'/(\/\* check for save actions using GET \*\/.*?)\n\t\/\* the page chrome reads tab/s'
);

$GLOBALS['dispatched'] = true;
