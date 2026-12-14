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
	print call_user_func_array(ss_mikrotik_health_sensors(...), $_SERVER['argv']);
}

/**
 * Data query backend for resource/script_server/mikrotik_health_sensors.xml.
 *
 * RouterOS 7 reports health as a list of named gauges (for example
 * cpu-temperature, fan1-speed or psu1-voltage), which the plugin stores in
 * plugin_mikrotik_health_sensors.  Each sensor is indexed by its name, so a
 * device gets a graph for every sensor it has.
 *
 * @param int|string $host_id The Cacti host id
 * @param string     $cmd     One of index, num_indexes, query or get
 * @param string     $object  The query field for query and get
 * @param string     $index   The sensor name for get
 *
 * @return string The value for get and num_indexes, otherwise empty
 */
function ss_mikrotik_health_sensors($host_id, $cmd = 'index', $object = '', $index = '') {
	// the table only exists with plugin schema 3.4 and later
	if (!db_table_exists('plugin_mikrotik_health_sensors', false)) {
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
		foreach (ss_mikrotik_health_sensors_rows($host_id) as $row) {
			print $row['sensorName'] . PHP_EOL;
		}
	} elseif ($cmd == 'num_indexes') {
		return (string) cacti_sizeof(ss_mikrotik_health_sensors_rows($host_id));
	} elseif ($cmd == 'query') {
		if (in_array($object, ['sensorName', 'sensorUnit'], true)) {
			foreach (ss_mikrotik_health_sensors_rows($host_id) as $row) {
				print $row['sensorName'] . '!' . $row[$object] . PHP_EOL;
			}
		}
	} elseif ($cmd == 'get') {
		if ($object != 'sensorValue') {
			return 'U';
		}

		$value = db_fetch_cell_prepared('SELECT value
			FROM plugin_mikrotik_health_sensors
			WHERE host_id = ?
			AND name = ?
			AND present = 1',
			[$host_id, $index]);

		return is_numeric($value) ? (string) $value : 'U';
	}

	return '';
}

/**
 * Return the health sensors of a device, ordered by name.
 *
 * @param int|string $host_id The Cacti host id
 *
 * @return array<int, array<string, mixed>>
 */
function ss_mikrotik_health_sensors_rows($host_id) {
	$rows = db_fetch_assoc_prepared('SELECT name AS sensorName, unit AS sensorUnit
		FROM plugin_mikrotik_health_sensors
		WHERE host_id = ?
		ORDER BY name',
		[(int) $host_id]);

	return cacti_sizeof($rows) ? $rows : [];
}
