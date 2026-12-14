<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// display no errors
error_reporting(0);

if (!isset($called_by_script_server)) {
	include(__DIR__ . '/../include/cli_check.php');
	array_shift($_SERVER['argv']);
	print call_user_func_array(ss_mikrotik_wrcount(...), $_SERVER['argv']);
}

/**
 * Return the number of wireless registrations seen on a MikroTik device in the last 20 minutes.
 *
 * @param int|string $host_id The Cacti host id
 *
 * @return string The registration count, U when the plugin is not installed
 */
function ss_mikrotik_wrcount($host_id = 0) {
	// the table only exists when the mikrotik plugin is installed
	if (!db_table_exists('plugin_mikrotik_wireless_registrations', false)) {
		return 'U';
	}

	$wrs = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_mikrotik_wireless_registrations
		WHERE host_id = ?
		AND UNIX_TIMESTAMP(last_seen) > UNIX_TIMESTAMP()-1200',
		[(int) $host_id]);

	return is_numeric($wrs) ? (string) $wrs : 'U';
}
