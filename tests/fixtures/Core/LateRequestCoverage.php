<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * auto_prepend_file for a CLI script that cleans up in a shutdown function.
 * RequestCoverage.php writes the coverage from a shutdown function as well, so
 * it is loaded from the first shutdown function, which runs it after the ones
 * the script registered, and their lines are measured too.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

if (function_exists('xdebug_start_code_coverage')) {
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
}

register_shutdown_function(static function () : void {
	register_shutdown_function(static function () : void {
		require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
	});
});
