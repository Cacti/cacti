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
	print ss_cisco_memory(...$_SERVER['argv']);
} else {
	require_once __DIR__ . '/../lib/snmp_table.php';
}

/** @return array<string,string> CISCO-ENHANCED-MEMPOOL-MIB columns. */
function ss_cisco_memory_oids(): array {
	$base = '.1.3.6.1.4.1.9.9.221.1.1.1.1.';

	return ['name' => $base . '3', 'valid' => $base . '6', 'used' => $base . '18', 'free' => $base . '20'];
}

/**
 * Read CounterBasedGauge64 byte values, never rates. A false cempMemPoolValid
 * makes the pool's usage unavailable, including a reported numeric zero.
 * The composite entPhysicalIndex.poolIndex is retained throughout discovery.
 */
function ss_cisco_memory(int $host_id = 0, string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	$oids = ss_cisco_memory_oids();

	if ($reader === null) {
		$host = $host_id > 0 ? db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$host_id]) : [];

		if (!is_array($host) || !$host) {
			return $cmd === 'get' ? 'U' : '';
		}
		$reader = ss_cisco_memory_reader($host, $cmd === 'get' ? $index : '');
	}

	if ($cmd === 'index' || $cmd === 'num_indexes') {
		$indices = array_keys($reader($oids['name']));

		if ($cmd === 'num_indexes') {
			return count($indices);
		}

		foreach ($indices as $key) {
			print $key . "\n";
		}

		return '';
	}

	if ($cmd === 'query' && $field === 'index') {
		foreach (array_keys($reader($oids['name'])) as $key) {
			print $key . '!' . $key . "\n";
		}

		return '';
	}

	if (!isset($oids[$field]) || !in_array($cmd, ['query', 'get'], true)) {
		return $cmd === 'get' ? 'U' : '';
	}
	$rows = $reader($oids[$field]);

	if ($field === 'used' || $field === 'free') {
		$valid = $reader($oids['valid']);

		foreach ($rows as $key => $value) {
			if (($valid[$key] ?? '') !== '1' || !is_string($value) || !preg_match('/^[0-9]+$/D', $value)) {
				$rows[$key] = 'U';
			}
		}
	}

	if ($field === 'name') {
		// a line break or "!" in a device's text would read as another row
		$rows = array_map(static fn ($name): string => is_scalar($name) ? trim(preg_replace('/[!\x00-\x1f\x7f]/', ' ', (string) $name) ?? '') : '', $rows);
	}

	if ($cmd === 'get') {
		return $rows[$index] ?? 'U';
	}

	foreach ($rows as $key => $value) {
		print $key . '!' . $value . "\n";
	}

	return '';
}

/** Batch related pool columns for indexed polls; discovery uses normal table reads. */
function ss_cisco_memory_reader(array $host, string $index = '', ?object $session = null): callable {
	if ($index === '') {
		return cacti_snmp_table_reader_from_host($host, '', $session);
	}
	$session ??= cacti_snmp_session_from_host($host);
	$sample = null;

	return static function (string $oid) use ($session, $index, &$sample): array {
		if (!is_object($session) || !preg_match('/^[0-9]+[.][0-9]+$/D', $index)) {
			return [];
		}

		if ($sample === null) {
			$oids      = ss_cisco_memory_oids();
			$requested = [];

			foreach (['valid', 'used', 'free'] as $field) {
				$requested[] = $oids[$field] . '.' . $index;
			}
			$values = cacti_snmp_session_get($session, $requested);
			$sample = [];

			foreach (is_array($values) ? $values : [] as $key => $value) {
				if (is_scalar($value)) {
					$sample['.' . ltrim((string) $key, '.')] = (string) $value;
				}
			}
		}

		return isset($sample[$oid . '.' . $index]) ? [$index => $sample[$oid . '.' . $index]] : [];
	};
}
