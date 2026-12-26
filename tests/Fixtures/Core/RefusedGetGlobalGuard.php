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

namespace Cacti\Test\RefusedGetGlobalGuard;

/*
 * Runs the unchanged $bad_actions loop from include/global.php, in place and
 * with its line numbers, for a browser reload of host.php?action=save.  The
 * loop must redirect to the bare script with a 303 before the action could
 * run.  Takes no arguments; every file comes from its fixed checked-in path.
 * Prints {"status", "reached", "logged"} on shutdown and exits non-zero when
 * the guard did not redirect.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require_once $root . '/include/csrf_refused_get.php';

$GLOBALS['guard_reached'] = false;
$GLOBALS['guard_logged']  = [];

function cacti_log(string $message, bool $output = false, string $facility = '') : void {
	$GLOBALS['guard_logged'][] = $message;
}

function get_client_addr() : string {
	return '192.0.2.10';
}

$_SERVER = [
	'REQUEST_METHOD'      => 'GET',
	'SCRIPT_NAME'         => '/cacti/host.php',
	'REQUEST_URI'         => '/cacti/host.php?action=save&id=1',
	'HTTP_ACCEPT'         => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
	'HTTP_SEC_FETCH_MODE' => 'navigate',
	'HTTP_SEC_FETCH_DEST' => 'document',
];
$_GET  = ['action' => 'save', 'id' => '1'];
$_POST = [];

http_response_code(200);

register_shutdown_function(static function () : void {
	$status = http_response_code();

	print json_encode([
		'status'  => $status,
		'reached' => $GLOBALS['guard_reached'],
		'logged'  => count($GLOBALS['guard_logged']),
	]);

	if ($status !== 303 || $GLOBALS['guard_reached'] || count($GLOBALS['guard_logged']) !== 1) {
		exit(1);
	}
});

\cacti_fixture_source_block(
	$root . '/include/global.php',
	__NAMESPACE__,
	'/^(\t\tforeach \(\$bad_actions as \$bad\) \{\n.*?\n\t\t\}\n)/ms',
	['bad_actions' => ['save'], 'action' => 'save', 'filename' => 'host.php']
);

$GLOBALS['guard_reached'] = true;
