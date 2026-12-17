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
 * Runs against the database of include/config.php, and replaces its
 * admin_notifications tables, so it only runs when
 * CACTI_ADMIN_NOTIFICATIONS_DB_TEST=1 names a scratch database.
 */

test('Admin Notifications patterns, debounce, register, discover and migrate against MariaDB', function () {
	if (getenv('CACTI_ADMIN_NOTIFICATIONS_DB_TEST') !== '1') {
		$this->markTestSkipped('Set CACTI_ADMIN_NOTIFICATIONS_DB_TEST=1 to run against a scratch Cacti database.');
	}

	$probe = dirname(__DIR__) . '/Fixtures/Core/AdminNotifications/AdminNotificationsProbe.php';

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1', $output, $status);

	expect(implode("\n", $output))->toContain('ALL PASSED')
		->and($status)->toBe(0);
});
