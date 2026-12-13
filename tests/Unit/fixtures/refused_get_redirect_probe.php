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
 * Every file is loaded from its fixed checked-in path.  argv[1] is JSON
 * {"call": "require_post"|"redirect", "server": {...}, "get": {...}}; it only
 * selects one of the two direct calls below and fills $_SERVER and $_GET.
 * Prints {"status", "reached"} on shutdown.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

$root = dirname(__DIR__, 3);

require_once $root . '/include/global_constants.php';
require_once $root . '/include/vendor/autoload.php';

define('CACTI_WEB', true);
define('CACTI_PATH_LIBRARY', $root . '/lib');
define('CACTI_PATH_INCLUDE', $root . '/include');
define('CACTI_PATH_URL', '/');

require_once $root . '/include/csrf.php';

$scenario = json_decode($argv[1] ?? '{}', true, 512, JSON_THROW_ON_ERROR);

$_SERVER = $scenario['server'] ?? [];
$_GET    = $scenario['get'] ?? [];

$GLOBALS['probe_reached'] = false;

http_response_code(200);

register_shutdown_function(static function () : void {
	print json_encode([
		'status'  => http_response_code(),
		'reached' => $GLOBALS['probe_reached'],
	]);
});

if (($scenario['call'] ?? '') === 'require_post') {
	csrf_require_post();
} else {
	csrf_redirect_refused_get();
}

$GLOBALS['probe_reached'] = true;
