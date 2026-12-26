#!/usr/bin/env php
<?php
declare(strict_types = 1);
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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

global $config;

if (!isset($called_by_script_server)) {
	require_once __DIR__ . '/../include/cli_check.php';
	require_once __DIR__ . '/../lib/snmp_table.php';
	array_shift($_SERVER['argv']);
	$_SERVER['argv'][0] = isset($_SERVER['argv'][0]) && ctype_digit($_SERVER['argv'][0]) ? (int) $_SERVER['argv'][0] : 0;
	print ss_cisco_cpu(...$_SERVER['argv']);
} else {
	require_once __DIR__ . '/../lib/snmp_table.php';
}

/**
 * CISCO-PROCESS-MIB CPU indices are not persistent across reboots. Offer
 * automatic graphs only when a unique, positive cpmCPUTotalPhysicalIndex can
 * identify the component. Manual graphs retain Cacti's native index policy.
 */
function ss_cisco_cpu(int $host_id = 0, string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	$base = '.1.3.6.1.4.1.9.9.109.1.1.1.1.';
	$oids = ['physicalIndex' => $base . '2', 'oneMinute' => $base . '7', 'fiveMinutes' => $base . '8'];

	if ($reader === null) {
		$host = $host_id > 0 ? db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$host_id]) : [];

		if (!is_array($host) || !$host) {
			return $cmd === 'get' ? 'U' : '';
		}
		$reader = cacti_snmp_table_reader_from_host($host, $cmd === 'get' ? $index : '');
	}

	if ($cmd === 'index' || $cmd === 'num_indexes' || ($cmd === 'query' && $field === 'index')) {
		$indices = array_keys($reader($oids['physicalIndex']));

		if ($cmd === 'num_indexes') {
			return count($indices);
		}

		foreach ($indices as $key) {
			print $key . ($cmd === 'query' ? '!' . $key : '') . "\n";
		}

		return '';
	}

	if ($field === 'eligible' && $cmd === 'query') {
		$physical = $reader($oids['physicalIndex']);
		$counts   = array_count_values(array_filter($physical, 'is_string'));

		foreach ($physical as $key => $value) {
			$eligible = is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value) && (float) $value <= 2147483647 && ($counts[$value] ?? 0) === 1;
			print $key . '!' . ($eligible ? '1' : '0') . "\n";
		}

		return '';
	}

	if (!isset($oids[$field]) || !in_array($cmd, ['query', 'get'], true)) {
		return $cmd === 'get' ? 'U' : '';
	}
	$rows = $reader($oids[$field]);

	foreach ($rows as $key => $value) {
		if (!is_string($value) || !preg_match('/^[0-9]+$/D', $value) || (float) $value > ($field === 'physicalIndex' ? 2147483647 : 100)) {
			$rows[$key] = 'U';
		}
	}

	if ($cmd === 'get') {
		return $rows[$index] ?? 'U';
	}

	foreach ($rows as $key => $value) {
		print $key . '!' . $value . "\n";
	}

	return '';
}
