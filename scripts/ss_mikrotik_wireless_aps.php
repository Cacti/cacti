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
	print call_user_func_array(ss_mikrotik_wireless_aps(...), $_SERVER['argv']);
}

/**
 * Data query backend for resource/script_server/mikrotik_wireless_aps.xml.
 *
 * Wireless interfaces (access points) are indexed by their interface index.
 *
 * @param int|string $host_id The Cacti host id
 * @param string     $cmd     One of index, num_indexes, query or get
 * @param string     $object  The query field for query and get
 * @param string     $index   The access point index for get
 *
 * @return string The value for get and num_indexes, otherwise empty
 */
function ss_mikrotik_wireless_aps($host_id, $cmd = 'index', $object = '', $index = '') {
	// the table only exists when the mikrotik plugin is installed
	if (!db_table_exists('plugin_mikrotik_wireless_aps', false)) {
		if ($cmd == 'num_indexes') {
			return '0';
		}

		if ($cmd == 'get') {
			return 'U';
		}

		return '';
	}

	$host_id = (int) $host_id;

	if ($cmd == 'index') {
		foreach (ss_mikrotik_wireless_aps_rows($host_id) as $row) {
			print $row['apIndex'] . PHP_EOL;
		}
	} elseif ($cmd == 'num_indexes') {
		return (string) cacti_sizeof(ss_mikrotik_wireless_aps_rows($host_id));
	} elseif ($cmd == 'query') {
		if (in_array($object, ['apIndex', 'apSSID', 'apBSSID', 'apBand'], true)) {
			foreach (ss_mikrotik_wireless_aps_rows($host_id) as $row) {
				print $row['apIndex'] . '!' . $row[$object] . PHP_EOL;
			}
		}
	} elseif ($cmd == 'get') {
		return ss_mikrotik_wireless_aps_getvalue($host_id, $index, $object);
	}

	return '';
}

/**
 * Return a value of a wireless access point.
 *
 * @param int|string $host_id The Cacti host id
 * @param string     $index   The access point interface index
 * @param string     $object  The data query output field, e.g. apClientCount
 *
 * @return string The value, U when there is no data
 */
function ss_mikrotik_wireless_aps_getvalue($host_id, $index, $object) {
	$columns = [
		'apClientCount'     => 'apClientCount',
		'apAuthClientCount' => 'apAuthClientCount',
		'apNoiseFloor'      => 'apNoiseFloor',
		'apOverallTxCCQ'    => 'apOverallTxCCQ',
		'apTxRate'          => 'apTxRate',
		'apRxRate'          => 'apRxRate',
		'apFreq'            => 'apFreq',
	];

	if (!isset($columns[$object])) {
		return 'U';
	}

	$value = db_fetch_cell_prepared('SELECT `' . $columns[$object] . '`
		FROM plugin_mikrotik_wireless_aps
		WHERE host_id = ?
		AND `index` = ?
		AND present = 1',
		[(int) $host_id, $index]);

	return is_numeric($value) ? (string) $value : 'U';
}

/**
 * Return the access points of a device, ordered by interface index.
 *
 * @param int|string $host_id The Cacti host id
 *
 * @return array<int, array<string, mixed>>
 */
function ss_mikrotik_wireless_aps_rows($host_id) {
	$rows = db_fetch_assoc_prepared('SELECT `index` AS apIndex, apSSID, apBSSID, apBand
		FROM plugin_mikrotik_wireless_aps
		WHERE host_id = ?
		ORDER BY `index`',
		[(int) $host_id]);

	return cacti_sizeof($rows) ? $rows : [];
}
