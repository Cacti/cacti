<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in start of script_server.php, up to error_reporting(0),
 * under the SAPI name given on the command line, and prints the response code
 * it set and the start-up calls it made. php_sapi_name(), http_response_code()
 * and the signal and error functions are stubs.
 *
 *   php ScriptServerWebGuardProbe.php fpm-fcgi|cli
 */

namespace CactiScriptServerWebGuardFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

$probe = array('sapi' => $argv[1], 'status' => null, 'calls' => array());

function php_sapi_name() {
	return $GLOBALS['probe']['sapi'];
}

function http_response_code($code) {
	$GLOBALS['probe']['status'] = $code;
}

function pcntl_async_signals($on) {
	$GLOBALS['probe']['calls'][] = 'pcntl_async_signals';
}

function posix_getppid() {
	$GLOBALS['probe']['calls'][] = 'posix_getppid';

	return 1;
}

function pcntl_signal(...$arguments) {
	$GLOBALS['probe']['calls'][] = 'pcntl_signal';
}

function error_reporting($level) {
	$GLOBALS['probe']['calls'][] = 'error_reporting';
}

register_shutdown_function(static function () : void {
	print json_encode(array('status' => $GLOBALS['probe']['status'], 'calls' => array_values(array_unique($GLOBALS['probe']['calls']))));
});

\cacti_fixture_source_block(
	$root . '/script_server.php',
	__NAMESPACE__,
	'~^\*/\n(.*?^error_reporting\(0\);)~ms'
);
