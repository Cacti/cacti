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

declare(strict_types = 1);

/*
 * Probe for tests/Unit/Core/Cli/CliFlagsTest.php. cacti_cli_flags() calls
 * exit(), so it runs in its own process. Arguments: a JSON list of the script
 * arguments and a JSON list of the extra allowed flags. The verdict is printed
 * from a shutdown function, after the exit. A third argument 'raw' skips the
 * verdict so the caller sees the real exit status and output.
 */

require_once dirname(__DIR__, 3) . '/lib/cli_flags.php';

$arguments = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$allowed   = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
$flags     = null;
$exited    = true;

if (($argv[3] ?? '') !== 'raw') {
	ob_start();

	register_shutdown_function(static function () use (&$flags, &$exited) : void {
		$output = (string) ob_get_clean();

		print json_encode(['flags' => $flags, 'exited' => $exited, 'output' => $output], JSON_THROW_ON_ERROR);

		// The exit status of the last exit() wins; report the probe itself as fine.
		exit(0);
	});
}

$flags  = cacti_cli_flags($arguments, $allowed, static function () : void {
	print 'HELP' . PHP_EOL;
}, static function () : void {
	print 'VERSION' . PHP_EOL;
});
$exited = false;
