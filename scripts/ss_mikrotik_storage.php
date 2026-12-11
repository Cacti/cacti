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
	print call_user_func_array(ss_mikrotik_storage(...), $_SERVER['argv']);
}

/**
 * Data query backend for resource/script_server/mikrotik_storage.xml.
 *
 * Storage entries (main memory, system disk and any added disks) are indexed
 * by their hrStorageIndex.
 *
 * @param int|string $host_id The Cacti host id
 * @param string     $cmd     One of index, num_indexes, query or get
 * @param string     $object  The query field for query and get
 * @param string     $index   The storage index for get
 *
 * @return string The value for get and num_indexes, otherwise empty
 */
function ss_mikrotik_storage($host_id, $cmd = 'index', $object = '', $index = '') {
	// the table only exists when the mikrotik plugin is installed
	if (!db_table_exists('plugin_mikrotik_storage', false)) {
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
		foreach (ss_mikrotik_storage_rows($host_id) as $row) {
			print $row['storageIndex'] . PHP_EOL;
		}
	} elseif ($cmd == 'num_indexes') {
		return (string) cacti_sizeof(ss_mikrotik_storage_rows($host_id));
	} elseif ($cmd == 'query') {
		if (in_array($object, ['storageIndex', 'storageDescription'], true)) {
			foreach (ss_mikrotik_storage_rows($host_id) as $row) {
				print $row['storageIndex'] . '!' . $row[$object] . PHP_EOL;
			}
		}
	} elseif ($cmd == 'get') {
		return ss_mikrotik_storage_getvalue($host_id, $index, $object);
	}

	return '';
}

/**
 * Return the size or the used space of a storage entry in bytes.
 *
 * @param int|string $host_id The Cacti host id
 * @param string     $index   The storage index
 * @param string     $object  storageSize or storageUsed
 *
 * @return string The bytes, U when there is no data
 */
function ss_mikrotik_storage_getvalue($host_id, $index, $object) {
	$columns = [
		'storageSize' => 'size',
		'storageUsed' => 'used',
	];

	if (!isset($columns[$object])) {
		return 'U';
	}

	$row = db_fetch_row_prepared('SELECT `' . $columns[$object] . '` AS value, allocationUnits
		FROM plugin_mikrotik_storage
		WHERE host_id = ?
		AND `index` = ?
		AND present = 1',
		[(int) $host_id, $index]);

	// the plugin stores 0 allocation units until the device reports them
	if (!isset($row['value'], $row['allocationUnits']) || !is_numeric($row['value']) || !is_numeric($row['allocationUnits']) || $row['allocationUnits'] <= 0) {
		return 'U';
	}

	// sizes are counted in allocation units, which RouterOS reports as 1024 bytes
	return (string) ($row['value'] * $row['allocationUnits']);
}

/**
 * Return the storage entries of a device, ordered by index.
 *
 * @param int|string $host_id The Cacti host id
 *
 * @return array<int, array<string, mixed>>
 */
function ss_mikrotik_storage_rows($host_id) {
	$rows = db_fetch_assoc_prepared('SELECT `index` AS storageIndex, description AS storageDescription
		FROM plugin_mikrotik_storage
		WHERE host_id = ?
		ORDER BY `index`',
		[(int) $host_id]);

	return cacti_sizeof($rows) ? $rows : [];
}
