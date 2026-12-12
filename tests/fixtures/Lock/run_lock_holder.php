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
 * Takes the run lock the way a data collector run does, in the tree it is
 * started from, and holds it, for the run lock behaviour tests.
 *
 *   php run_lock_holder.php NAME HOLD_SECONDS
 *
 * Prints ACQUIRED and holds the lock for HOLD_SECONDS; or BUSY and exits 3
 * when another run holds it; or REFUSED and exits 4 when no lock can be
 * taken safely.
 */

require dirname(__DIR__, 3) . "/include/cli_check.php";
require_once CACTI_PATH_LIBRARY . "/poller.php";

$held = cacti_run_lock($argv[1]);

if ($held === null) {
	print "REFUSED\n";

	exit(4);
}

if ($held === false) {
	print "BUSY\n";

	exit(3);
}

print "ACQUIRED\n";

sleep((int) $argv[2]);

$held->release();

print "RELEASED\n";
