#!/usr/bin/env php
<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

global $config;

if (!isset($called_by_script_server)) {
	require_once __DIR__ . '/../include/cli_check.php';
	require_once __DIR__ . '/../lib/snmp_table.php';
	array_shift($_SERVER['argv']);
	$_SERVER['argv'][0] = isset($_SERVER['argv'][0]) && ctype_digit($_SERVER['argv'][0]) ? (int) $_SERVER['argv'][0] : 0;
	print ss_f5_fan(...$_SERVER['argv']);
} else {
	require_once __DIR__ . '/../lib/snmp_table.php';
}

/** F5-BIGIP-SYSTEM-MIB: zero RPM with good status is explicitly unavailable. */
function ss_f5_fan(int $host_id = 0, string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	$base = '.1.3.6.1.4.1.3375.2.1.3.2.1.2.1.';

	if ($cmd === 'get' && (!preg_match('/^(0|[1-9][0-9]*)$/D', $index) || (float) $index > 32767)) {
		return 'U';
	}

	if (!in_array($cmd, ['index', 'num_indexes', 'query', 'get'], true)) {
		return '';
	}

	if ($reader === null) {
		$host = $host_id > 0 ? db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$host_id]) : [];

		if (!is_array($host) || !$host) {
			return $cmd === 'get' ? 'U' : '';
		}
		$reader = ss_f5_fan_reader($host, $cmd === 'get' ? $index : '');
	}
	$states = $reader($base . '2');

	if ($cmd === 'num_indexes') {
		return count($states);
	}

	if ($cmd === 'index' || ($cmd === 'query' && $field === 'index')) {
		foreach (array_keys($states) as $key) {
			print $key . ($cmd === 'query' ? '!' . $key : '') . PHP_EOL;
		}

		return '';
	}

	if (!in_array($field, ['status', 'speed'], true)) {
		return $cmd === 'get' ? 'U' : '';
	}
	$rows = $field === 'speed' ? $reader($base . '3') : $states;

	foreach ($rows as $key => $value) {
		$state = $states[$key] ?? '';

		if (!is_string($state) || !in_array($state, ['0', '1', '2'], true) ||
			!is_string($value) || !preg_match('/^[0-9]+$/D', $value) || (float) $value > 4294967295 ||
			($field === 'speed' && ($state === '2' || ($state === '1' && (float) $value === 0.0)))) {
			$rows[$key] = 'U';
		}
	}

	if ($cmd === 'get') {
		return $rows[$index] ?? 'U';
	}

	foreach ($rows as $key => $value) {
		print $key . '!' . $value . PHP_EOL;
	}

	return '';
}

/** Batch the related state and speed of one fan; memoization lasts one call. */
function ss_f5_fan_reader(array $host, string $index = '', object|false|null $session = null): callable {
	$session ??= cacti_snmp_session_from_host($host);
	$sample = null;

	return static function (string $oid) use ($session, $index, &$sample): array {
		if (!is_object($session)) {
			return [];
		}

		if ($index === '') {
			return cacti_snmp_table_reader_from_host([], '', $session)($oid);
		}

		if (!preg_match('/^(0|[1-9][0-9]*)$/D', $index) || (float) $index > 32767) {
			return [];
		}

		if ($sample === null) {
			$base   = '.1.3.6.1.4.1.3375.2.1.3.2.1.2.1.';
			$values = cacti_snmp_session_get($session, [$base . '2.' . $index, $base . '3.' . $index]);
			$sample = [];

			foreach (is_array($values) ? $values : [] as $key => $value) {
				$sample['.' . ltrim((string) $key, '.')] = $value;
			}
		}
		$value = $sample[$oid . '.' . $index] ?? null;

		return is_string($value) ? [$index => $value] : [];
	};
}
