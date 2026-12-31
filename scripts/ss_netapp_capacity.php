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
	print ss_netapp_capacity(...$_SERVER['argv']);
} else {
	require_once __DIR__ . '/../lib/snmp_table.php';
}

/** NETAPP-MIB cluster dfTable: capacity Counter64 objects are gauges in KBytes. */
function ss_netapp_capacity(int $host_id = 0, string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	$base     = '.1.3.6.1.4.1.789.1.5.4.1.';
	$fields   = ['total'=>29, 'used'=>30, 'free'=>31];
	$metadata = ['identity', 'filesystem', 'vserver', 'label'];

	if (!in_array($cmd,['index', 'query', 'get', 'num_indexes'],true) ||
		(in_array($cmd,['query', 'get'],true) && $field !== 'index' && !isset($fields[$field]) && !in_array($field,$metadata,true))) {
		return $cmd === 'get' ? 'U' : '';
	}
	$physical = '';

	if ($cmd === 'get') {
		if (!preg_match('/^([1-9][0-9]{0,9})-([a-f0-9]{64})$/D',$index,$parts) || (float)$parts[1] > 2147483647) {
			return 'U';
		}
		$physical = $parts[1];
	}

	if ($reader === null) {
		$host = $host_id > 0 ? db_fetch_row_prepared('SELECT * FROM host WHERE id = ?',[$host_id]) : [];

		if (!is_array($host) || !$host) {
			return $cmd === 'get' ? 'U' : '';
		}
		$reader = ss_netapp_capacity_reader($host,$physical,isset($fields[$field]) ? $fields[$field] : null);
	}
	// Cluster-only metadata is deliberately required. Missing node-only views cannot establish validity.
	$names      = $reader($base . '2');
	$svms       = $reader($base . '34');
	$online     = $reader($base . '35');
	$available  = $reader($base . '36');
	$indices    = $cmd === 'get' ? [$physical=>$physical] : $reader($base . '1');
	$rows       = [];
	$seen       = [];
	$duplicates = [];

	foreach ($indices as $raw => $unused) {
		$raw  = (string)$raw;
		$name = $names[$raw] ?? null;
		$svm  = $svms[$raw] ?? null;

		if (!preg_match('/^[1-9][0-9]{0,9}$/D',$raw) || (float)$raw > 2147483647 ||
			!is_string($name) || $name === '' || !is_string($svm) ||
			strlen($name) > 4096 || strlen($svm) > 4096 || str_contains($name,"\0") || str_contains($svm,"\0") ||
			($online[$raw] ?? '') !== '1' || ($available[$raw] ?? '') !== '1') {
			continue;
		}
		$identity = hash('sha256',$svm . "\0" . $name);
		$key      = $raw . '-' . $identity;

		if (isset($seen[$identity])) {
			$duplicates[] = $identity;
		}
		$seen[$identity] = true;
		$rows[$key]      = ['identity'=>$identity, 'filesystem'=>$name, 'vserver'=>$svm, 'label'=>$svm . ' / ' . $name, 'physical'=>$raw];
	}

	foreach ($rows as $key=>$row) {
		if (in_array($row['identity'],$duplicates,true)) {
			unset($rows[$key]);
		}
	}

	if ($cmd === 'num_indexes') {
		return count($rows);
	}
	$values = isset($fields[$field]) ? $reader($base . $fields[$field]) : [];
	$out    = [];

	foreach ($rows as $key=>$row) {
		if ($cmd === 'index' || $field === 'index') {
			$out[$key] = $key;
		} elseif (isset($fields[$field])) {
			$value     = $values[$row['physical']] ?? '';
			$out[$key] = is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D',$value) &&
				(strlen($value) < 20 || (strlen($value) === 20 && strcmp($value,'18446744073709551615') <= 0)) ? $value : 'U';
		} else {
			$out[$key] = trim(preg_replace('/[!\x00-\x1f\x7f]/',' ',$row[$field]) ?? '');
		}
	}

	if ($cmd === 'get') {
		// A reused dfIndex returns U until native reindex finds the original stable name.
		return $out[$index] ?? 'U';
	}

	foreach ($out as $key=>$value) {
		print $key . ($cmd === 'index' ? '' : '!' . $value) . PHP_EOL;
	}

	return '';
}

/** One bounded GET batch per sample; discovery walks only the five required dfTable columns. */
function ss_netapp_capacity_reader(array $host, string $physical = '', ?int $value_column = null, object|false|null $session = null): callable {
	$session ??= cacti_snmp_session_from_host($host);
	$sample = null;

	return static function (string $oid) use ($session,$physical,$value_column,&$sample): array {
		if (!is_object($session)) {
			return [];
		}

		if ($physical === '') {
			return cacti_snmp_table_reader_from_host([], '', $session)($oid);
		}

		if (!preg_match('/^[1-9][0-9]{0,9}$/D',$physical) || (float)$physical > 2147483647) {
			return [];
		}

		if ($sample === null) {
			$base    = '.1.3.6.1.4.1.789.1.5.4.1.';
			$columns = [2, 34, 35, 36];

			if ($value_column !== null && in_array($value_column,[29, 30, 31],true)) {
				$columns[] = $value_column;
			}
			$oids   = array_map(static fn (int $column): string => $base . $column . '.' . $physical,$columns);
			$values = cacti_snmp_session_get($session,$oids);
			$sample = [];

			foreach (is_array($values) ? $values : [] as $key=>$value) {
				$sample['.' . ltrim((string)$key,'.')] = $value;
			}
		}
		$value = $sample[$oid . '.' . $physical] ?? null;

		return is_string($value) ? [$physical=>$value] : [];
	};
}
