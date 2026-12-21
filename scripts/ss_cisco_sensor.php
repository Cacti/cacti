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
	$called_by_script_server = true;
	require_once __DIR__ . '/../lib/snmp_table.php';
	require_once __DIR__ . '/ss_entity_sensor.php';
	array_shift($_SERVER['argv']);
	$_SERVER['argv'][0] = isset($_SERVER['argv'][0]) && ctype_digit($_SERVER['argv'][0]) ? (int) $_SERVER['argv'][0] : 0;
	print ss_cisco_sensor(...$_SERVER['argv']);
} else {
	require_once __DIR__ . '/../lib/snmp_table.php';
	require_once __DIR__ . '/ss_entity_sensor.php';
}

/** CISCO-ENTITY-SENSOR-MIB has a separate table and reverses the exa/peta enum values. */
function ss_cisco_sensor(int $host_id = 0, string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	$valid_index = static fn (string $key): bool => preg_match('/^[1-9][0-9]*$/D', $key) === 1 && (float) $key <= 2147483647;
	$oids        = ss_entity_sensor_oids();

	foreach (['type' => 1, 'scale' => 2, 'precision' => 3, 'value' => 4, 'status' => 5] as $key => $column) {
		$oids[$key] = '.1.3.6.1.4.1.9.9.91.1.1.1.1.' . $column;
	}
	unset($oids['units']);
	$fields = ['index', 'type', 'scale', 'precision', 'status', 'value', 'descr', 'name', 'base_units', 'eligible', 'value_volts_ac', 'value_volts_dc', 'value_amperes', 'value_watts', 'value_hertz', 'value_celsius', 'value_humidity', 'value_rpm', 'value_flow', 'value_truth', 'value_dbm'];

	if (!in_array($cmd, ['index', 'num_indexes', 'query', 'get'], true)) {
		return '';
	}

	if (($cmd === 'get' && !$valid_index($index)) || (in_array($cmd, ['get', 'query'], true) && !in_array($field, $fields, true))) {
		return $cmd === 'get' ? 'U' : '';
	}

	if ($reader === null) {
		$host = $host_id > 0 ? db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$host_id]) : [];

		if (!is_array($host) || !$host) {
			return $cmd === 'get' ? 'U' : '';
		}
		$reader = ss_cisco_sensor_reader($host, $cmd === 'get' ? $index : '');
	}
	$normalized = static function (string $oid) use ($reader, $valid_index, $oids): array {
		$rows = array_filter($reader($oid), static fn ($key): bool => $valid_index((string) $key), ARRAY_FILTER_USE_KEY);

		if ($oid === $oids['scale']) {
			foreach ($rows as $key => $value) {
				if ($value === '14') {
					$rows[$key] = '15';
				} elseif ($value === '15') {
					$rows[$key] = '14';
				}
			}
		}

		return $rows;
	};

	if ($cmd === 'num_indexes') {
		return count($normalized($oids['type']));
	}

	if ($cmd === 'index') {
		foreach (array_keys($normalized($oids['type'])) as $key) {
			print $key . PHP_EOL;
		}

		return '';
	}
	// CISCO-ENTITY-SENSOR-MIB adds type 14 (dBm, negative values are normal); RFC 3433 has none
	$rows = ss_entity_sensor_field($normalized, $oids, $field, [14 => 'dbm|dBm']);

	if ($cmd === 'get') {
		return $rows[$index] ?? 'U';
	}

	foreach ($rows as $key => $value) {
		print $key . '!' . $value . PHP_EOL;
	}

	return '';
}

/** Read only one component during polling; batch its five required numeric columns. */
function ss_cisco_sensor_reader(array $host, string $index = '', object|false|null $session = null): callable {
	$session ??= cacti_snmp_session_from_host($host);
	$sample = null;

	return static function (string $oid) use ($session, $index, &$sample): array {
		if (!is_object($session)) {
			return [];
		}

		if ($index === '') {
			return cacti_snmp_table_reader_from_host([], '', $session)($oid);
		}

		if (preg_match('/^[1-9][0-9]*$/D', $index) !== 1 || (float) $index > 2147483647) {
			return [];
		}

		if ($sample === null) {
			$oids = [];

			foreach (range(1, 5) as $column) {
				$oids[] = '.1.3.6.1.4.1.9.9.91.1.1.1.1.' . $column . '.' . $index;
			}
			$sample = [];
			$values = cacti_snmp_session_get($session, $oids);

			foreach (is_array($values) ? $values : [] as $key => $value) {
				$sample['.' . ltrim((string) $key, '.')] = $value;
			}
		}
		$key = $oid . '.' . $index;

		if (!array_key_exists($key, $sample) && !str_starts_with($oid, '.1.3.6.1.4.1.9.9.91.')) {
			$values = cacti_snmp_session_get($session, [$key]);

			foreach (is_array($values) ? $values : [] as $name => $value) {
				$sample['.' . ltrim((string) $name, '.')] = $value;
			}
		}
		$value = $sample[$key] ?? null;

		return is_string($value) ? [$index => $value] : [];
	};
}
