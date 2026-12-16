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
 * The legacy debounce settings hold the windows the Admin Notifications
 * migration moves, so no earlier step of the 1.3.0 upgrade may delete them.
 */

test('only the Admin Notifications migration removes legacy debounce settings', function () {
	$source    = file_get_contents(dirname(__DIR__, 3) . '/install/upgrades/1_3_0.php');
	$start     = strpos($source, 'function upgrade_admin_notifications_1_3_0()');
	$migration = substr($source, $start);
	$end       = strpos($migration, "\n}\n");
	$elsewhere = substr($source, 0, $start) . substr($migration, $end);

	expect($start)->not->toBeFalse()
		->and($source)->toContain('upgrade_admin_notifications_1_3_0();')
		->and(preg_match('/DELETE\s+FROM\s+settings[^;]*debounce/i', $elsewhere))->toBe(0);
});
