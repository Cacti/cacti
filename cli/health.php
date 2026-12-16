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

use Cacti\Clock\Clock;

php_sapi_name() !== 'cli' && exit(1);

// Only the protocol below goes to stdout. A plugin may print a diagnostic.
ob_start(static fn (): string => '', 4096);

require_once __DIR__ . '/../include/cli_check.php';
require_once CACTI_PATH_LIBRARY . '/CactiHealth.php';

try {
	$arguments = array_slice($_SERVER['argv'], 1);

	if ($arguments === ['--help'] || $arguments === ['-h']) {
		fwrite(STDOUT, "Usage: php cli/health.php [--refresh]\nRead the current collector's observations as JSON. Use --refresh from a scheduled task.\n");

		exit(0);
	}

	$registry = CactiHealth::registry();

	if (($arguments[0] ?? null) === '--worker') {
		foreach (array_slice($arguments, 1, 16) as $id) {
			$start   = hrtime(true);
			$reason  = $registry->probe($id);
			$elapsed = (int) ((hrtime(true) - $start) / 1e6);
			fwrite(STDOUT, json_encode([$id, $reason, Clock::get()->now()->getTimestamp(), $elapsed], JSON_THROW_ON_ERROR) . PHP_EOL);
		}

		exit(0);
	}

	if ($arguments === ['--refresh']) {
		if (!$registry->refresh()) {
			throw new RuntimeException();
		}
	} elseif ($arguments !== []) {
		fwrite(STDERR, "Usage: php cli/health.php [--refresh]\n");

		exit(2);
	}

	fwrite(STDOUT, json_encode($registry->results(), JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (Throwable) {
	fwrite(STDERR, "Health observations unavailable.\n");

	exit(1);
}
