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
 * Runs csrf_redirect_refused_get() for one request in its own process,
 * because a redirect ends the request with exit.  The helper is loaded from
 * its fixed checked-in path; argv[1] is JSON that only fills $_SERVER and
 * $_GET.  Prints {"status", "reached"} on shutdown.
 */

require_once dirname(__DIR__, 2) . '/include/csrf_refused_get.php';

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

csrf_redirect_refused_get();

$GLOBALS['probe_reached'] = true;
