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

const SNMP_POLLER = 1;

$snmp_value = null;

/**
 * Returns the faked SNMP value.
 *
 * @return mixed The value set by the probe.
 */
function cacti_snmp_get() : mixed {
	global $snmp_value;

	return $snmp_value;
}

/**
 * Returns a fixed allocation unit size of 4096 bytes.
 *
 * @return string The allocation unit.
 */
function db_fetch_cell_prepared() : string {
	return '4096';
}

/**
 * Pretends no plugin handled the hook.
 *
 * @return mixed The input unchanged.
 */
function api_plugin_hook_function(string $hook, mixed $data = null) : mixed {
	return $data;
}

/**
 * Returns the size of an array probe value.
 *
 * @return int Number of elements.
 */
function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

// The script includes lib/snmp.php, which would redeclare the fake above, so
// load it without its includes.
$source = file_get_contents(dirname(__DIR__, 2) . '/scripts/ss_host_disk.php');
$source = preg_replace('/^#!.*\n<\?php/', '', $source);
$source = preg_replace('/^\s*include_once\(.*\);$/m', '', $source);

$called_by_script_server = true;

eval($source);

$auth    = '2:161:500:3:10:0:public';
$results = [];

foreach (['-1', '-2147483648', '-2147483647', '2147483647', '5'] as $snmp_value) {
	$results[$snmp_value] = ss_host_disk('localhost', 1, $auth, 'get', 'total', '1');
}

print json_encode($results);
