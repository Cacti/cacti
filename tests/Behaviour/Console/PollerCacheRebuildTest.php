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
 * cli/rebuild_poller_cache.php reads the console flags; its scenarios run the
 * script against MariaDB in tests/integration/Console. This file records the
 * defect found there, which predates the console change.
 */

it('rebuilds one device\'s cache in a child process started with --host-id', function (): void {
	// Given a device with data sources
	// When the child process is started with --type=child --host-id=N
	// Then it rebuilds that device's poller items and marks it with a dot
})->skip('https://github.com/Cacti/cacti/issues/9291 cli/rebuild_poller_cache.php:243 the child filters the host/data_local join on a bare "id", which MariaDB rejects as ambiguous, so the child rebuilds nothing');
