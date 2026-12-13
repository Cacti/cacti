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
 * Runs the real csrf_require_post() or csrf_redirect_refused_get() for one
 * request in its own process, because both can end the request with exit.
 * include/csrf.php is loaded from its fixed checked-in path, with csrf-magic
 * disabled as it is outside the web server.  argv[1] is JSON
 * {"call": "require_post"|"redirect", "server": {...}, "get": {...}}; it only
 * selects one of the two direct calls below and fills $_SERVER and $_GET.
 * Prints {"status", "reached"} on shutdown.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root   = dirname(__DIR__, 2);
$config = array(
	'include_path' => $root . '/include',
	'library_path' => $root . '/lib',
	'url_path'     => '/',
	'is_web'       => false,
);

require_once $root . '/include/csrf.php';

$scenario = json_decode(isset($argv[1]) ? $argv[1] : '{}', true, 512, JSON_THROW_ON_ERROR);

$_SERVER = isset($scenario['server']) ? $scenario['server'] : array();
$_GET    = isset($scenario['get']) ? $scenario['get'] : array();

$GLOBALS['probe_reached'] = false;

http_response_code(200);

register_shutdown_function(static function () {
	print json_encode(array(
		'status'  => http_response_code(),
		'reached' => $GLOBALS['probe_reached'],
	));
});

if (isset($scenario['call']) && $scenario['call'] === 'require_post') {
	csrf_require_post();
} else {
	csrf_redirect_refused_get();
}

$GLOBALS['probe_reached'] = true;
