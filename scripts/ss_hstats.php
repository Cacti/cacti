#!/usr/bin/env php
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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

error_reporting(0);

if (!isset($called_by_script_server)) {
	include_once(__DIR__ . '/../include/cli_check.php');

	array_shift($_SERVER['argv']);

	print call_user_func_array('ss_hstats', $_SERVER['argv']);
}

/**
 * Handles the ss hstats. Used as part of Cacti's scripts functionality.
 *
 * @param int $host_id The host ID.
 * @param string $stat The stat.
 *
 * @return string The resulting string.
 */
function ss_hstats($host_id = 0, $stat = '') {
	$allowed_columns = array(
		'polling_time'  => 'polling_time',
		'min_time'      => 'min_time',
		'max_time'      => 'max_time',
		'cur_time'      => 'cur_time',
		'avg_time'      => 'avg_time',
		'uptime'        => 'snmp_sysUpTimeInstance',
		'failed_polls'  => 'failed_polls',
		'availability'  => 'availability',
	);

	if (!isset($allowed_columns[$stat])) {
		return '0';
	}

	$column = $allowed_columns[$stat];

	if ($host_id > 0) {
		$value = db_fetch_cell_prepared("SELECT $column
			FROM host
			WHERE id = ?",
			array($host_id));

		/* a device that never reported an uptime has none, not one of zero */
		if ($stat == 'uptime' && (string) $value === '0') {
			return 'U';
		}

		return ($value == '' ? 'U' : $value);
	}

	return '0';
}
