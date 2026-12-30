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
 * A scheduled task that registers itself the way Cacti's cron scripts do,
 * run against the staged tree by the task registration behaviour tests.
 *
 *   php register_task.php HOLD_SECONDS
 *
 * Prints ADMITTED and holds its registration for HOLD_SECONDS before
 * unregistering, or prints REFUSED and exits 1.
 */

require dirname(__DIR__, 3) . '/include/cli_check.php';
require_once CACTI_PATH_LIBRARY . '/poller.php';

if (!register_process_start('lock-bdd', 'master', 0, 300)) {
	print "REFUSED\n";

	exit(1);
}

print "ADMITTED\n";

sleep((int) $argv[1]);

unregister_process('lock-bdd', 'master', 0);

print "DONE\n";
