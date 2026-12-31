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
	$_SERVER['argv'][0] = isset($_SERVER['argv'][0]) && ctype_digit($_SERVER['argv'][0]) ? (int)$_SERVER['argv'][0] : 0;
	print ss_server_sensor(...$_SERVER['argv']);
} else {
	require_once __DIR__ . '/../lib/snmp_table.php';
}

/**
 * Read CPQHLTH-MIB and IDRAC-MIB temperature tables without dropping the chassis index.
 * Existing package RRDs retain their original units; these new queries store Celsius.
 * CPQHLTH-MIB reports an undetermined HPE temperature as -1 (or -99), which is unknown, not a reading.
 */
function ss_server_sensor(int $host_id = 0, string $profile = '', string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	$profiles = [
		'hpe_temperature'  => ['base' => '.1.3.6.1.4.1.232.6.2.6.8.1.', 'fields' => ['temperature' => 4, 'status' => 6, 'locale' => 3, 'name' => 8]],
		'dell_temperature' => ['base' => '.1.3.6.1.4.1.674.10892.5.4.700.20.1.', 'fields' => ['temperature' => 6, 'status' => 5, 'type' => 7, 'name' => 8]]
	];
	$definition = $profiles[$profile] ?? null;

	if ($definition === null || !in_array($cmd, ['index', 'num_indexes', 'query', 'get'], true) ||
		(in_array($cmd, ['query', 'get'], true) && !in_array($field, ['index', 'identity', 'chassis'], true) && !isset($definition['fields'][$field]))) {
		return $cmd === 'get' ? 'U' : '';
	}
	$physical = '';

	if ($cmd === 'get') {
		if (!preg_match('/^([0-9]+\.[0-9]+)-([a-f0-9]{64})$/D', $index, $parts) || !ss_server_sensor_index($parts[1], $profile)) {
			return 'U';
		}
		$physical = $parts[1];
	}

	if ($reader === null) {
		$host = $host_id > 0 ? db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$host_id]) : [];

		if (!is_array($host) || !$host) {
			return $cmd === 'get' ? 'U' : '';
		}
		$reader = ss_server_sensor_reader($host, $profile, $physical, $definition['fields'][$field] ?? null);
	}
	$base       = $definition['base'];
	$names      = $reader($base . '8');
	$locales    = $profile === 'hpe_temperature' ? $reader($base . '3') : [];
	$indices    = $cmd     === 'get' ? [$physical => $physical] : $reader($base . '2');
	$rows       = [];
	$seen       = [];
	$duplicates = [];

	foreach ($indices as $raw => $unused) {
		$raw    = (string) $raw;
		$name   = $names[$raw] ?? null;
		$locale = $profile === 'hpe_temperature' ? ($locales[$raw] ?? null) : '';

		// HPE agents may leave the location name empty, and iLO 4 omits the column. The sensor
		// is real, so name it from its chassis.index, which also keeps its identity stable.
		if ($profile === 'hpe_temperature' && ($name === null || (is_string($name) && trim($name) === ''))) {
			$name = 'Sensor ' . $raw;
		}

		if (!ss_server_sensor_index($raw, $profile) || !is_string($name) || trim($name) === '' || strlen($name) > 4096 || str_contains($name, "\0") ||
			!is_string($locale) || ($profile === 'hpe_temperature' && (!preg_match('/^[1-9][0-9]{0,9}$/D', $locale) || (float) $locale > 2147483647))) {
			continue;
		}
		$identity = hash('sha256', $profile . "\0" . explode('.', $raw)[0] . "\0" . $locale . "\0" . $name);

		if (isset($seen[$identity])) {
			$duplicates[$identity] = true;
		}
		$seen[$identity]              = true;
		$rows[$raw . '-' . $identity] = ['raw' => $raw, 'identity' => $identity, 'chassis' => explode('.', $raw)[0], 'name' => $name, 'locale' => $locale];
	}

	foreach ($rows as $key => $row) {
		if (isset($duplicates[$row['identity']])) {
			unset($rows[$key]);
		}
	}

	if ($cmd === 'num_indexes') {
		return count($rows);
	}
	$values = isset($definition['fields'][$field]) && $field !== 'name' && $field !== 'locale' ? $reader($base . $definition['fields'][$field]) : [];
	$types  = $profile === 'dell_temperature' && $field === 'temperature' ? $reader($base . '7') : [];
	$out    = [];

	foreach ($rows as $key => $row) {
		if ($cmd === 'index' || $field === 'index') {
			$value = $key;
		} elseif (in_array($field, ['identity', 'name', 'locale', 'chassis'], true)) {
			$value = trim(preg_replace('/[!\x00-\x1f\x7f]/', ' ', $row[$field]) ?? '');
		} else {
			$value = $values[$row['raw']] ?? '';

			if (!is_string($value) || !preg_match('/^-?(0|[1-9][0-9]*)$/D', $value) || (float) $value < -2147483648 || (float) $value > 2147483647) {
				$value = 'U';
			} elseif ($field === 'temperature') {
				$value = $profile === 'hpe_temperature' ? (in_array($value, ['-1', '-99'], true) ? 'U' : $value) :
					(in_array($types[$row['raw']] ?? '', ['1', '2', '3'], true) ? (string) ((int) $value / 10) : 'U');
			} elseif ($field === 'status') {
				$allowed = $profile === 'hpe_temperature' ? ['1', '2', '3', '4'] : ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10'];
				$value   = in_array($value, $allowed, true) ? $value : 'U';
			}
		}
		$out[$key] = $value;
	}

	if ($cmd === 'get') {
		return $out[$index] ?? 'U';
	}

	foreach ($out as $key => $value) {
		print $key . ($cmd === 'index' ? '' : '!' . $value) . PHP_EOL;
	}

	return '';
}

/** Metadata and a selected value share one bounded GET batch during indexed polling. */
function ss_server_sensor_reader(array $host, string $profile, string $physical = '', ?int $column = null, object|false|null $session = null): callable {
	$session ??= cacti_snmp_session_from_host($host);
	$sample = null;

	return static function (string $oid) use ($session, $profile, $physical, $column, &$sample): array {
		if (!is_object($session)) {
			return [];
		}

		if ($physical === '') {
			return cacti_snmp_table_reader_from_host([], '', $session)($oid);
		}

		if (!ss_server_sensor_index($physical, $profile)) {
			return [];
		}

		if ($sample === null) {
			$hpe     = $profile === 'hpe_temperature';
			$base    = $hpe ? '.1.3.6.1.4.1.232.6.2.6.8.1.' : '.1.3.6.1.4.1.674.10892.5.4.700.20.1.';
			$columns = $hpe ? [8, 3] : [8];

			if ($column !== null) {
				$columns[] = $column;
			}

			if (!$hpe && $column === 6) {
				$columns[] = 7;
			}
			$oids   = array_map(static fn (int $number): string => $base . $number . '.' . $physical, array_unique($columns));
			$values = cacti_snmp_session_get($session, $oids);
			$sample = [];

			foreach (is_array($values) ? $values : [] as $key => $value) {
				$sample['.' . ltrim((string) $key, '.')] = $value;
			}
		}
		$value = $sample[$oid . '.' . $physical] ?? null;

		return is_string($value) ? [$physical => $value] : [];
	};
}

/** Both tables use chassis and sensor; HPE allows chassis zero, Dell ObjectRange is 1..128. */
function ss_server_sensor_index(string $index, string $profile = ''): bool {
	if (!preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $index)) {
		return false;
	}

	foreach (explode('.', $index) as $part) {
		if (strlen($part) > 10 || (float)$part > 2147483647 || ($profile === 'dell_temperature' && ((int)$part < 1 || (int)$part > 128))) {
			return false;
		}
	}

	return true;
}
