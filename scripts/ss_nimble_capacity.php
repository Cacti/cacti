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
	print ss_nimble_capacity(...$_SERVER['argv']);
} else {
	require_once __DIR__ . '/../lib/snmp_table.php';
}

/** Arrays report configured size and logical usage in MiB, but data and snapshot usage in bytes. All are returned in bytes. */
function ss_nimble_capacity(int $host_id = 0,string $cmd = 'index',string $field = '',string $index = '',?callable $reader = null):mixed {
	$base   = '.1.3.6.1.4.1.37447.1.2.1.';
	$fields = ['configured'=>[4, 5], 'logicalUsed'=>[6, 7], 'dataUsed'=>[52, 53], 'snapshotUsed'=>[54, 55]];

	if (!in_array($cmd,['index', 'query', 'get', 'num_indexes'],true) ||
		(in_array($cmd,['query', 'get'],true) && !isset($fields[$field]) && !in_array($field,['index', 'identity', 'volumeId', 'name', 'label'],true))) {
		return $cmd === 'get' ? 'U' : '';
	}
	$physical = '';

	if ($cmd === 'get') {
		if (!preg_match('/^((?:0|[1-9][0-9]*))-([a-f0-9]{64})$/D',$index,$parts) || !ss_nimble_capacity_word($parts[1])) {
			return 'U';
		}
		$physical = $parts[1];
	}

	if ($reader === null) {
		$host = $host_id > 0 ? db_fetch_row_prepared('SELECT * FROM host WHERE id = ?',[$host_id]) : [];

		if (!is_array($host) || !$host) {
			return $cmd === 'get' ? 'U' : '';
		}
		$reader = ss_nimble_capacity_reader($host,$physical,$fields[$field] ?? []);
	}
	$ids    = $reader($base . '2');
	$names  = $reader($base . '3');
	$online = $reader($base . '10');
	$rows   = [];
	$counts = [];

	foreach ($ids as $raw=>$id) {
		$raw  = (string)$raw;
		$name = $names[$raw] ?? null;

		if (!ss_nimble_capacity_word($raw) || !ss_nimble_capacity_word($id) || !is_string($name) || $name === '' || strlen($name) > 255 || str_contains($name,"\0") || ($online[$raw] ?? '') !== '1') {
			continue;
		}
		$identity                     = hash('sha256',$id . "\0" . $name);
		$counts[$identity]            = ($counts[$identity] ?? 0) + 1;
		$rows[$raw . '-' . $identity] = ['identity'=>$identity, 'volumeId'=>$id, 'name'=>$name, 'label'=>$id . ' / ' . $name, 'physical'=>$raw];
	}
	$rows = array_filter($rows,static fn (array $row):bool =>$counts[$row['identity']] === 1);

	if ($cmd === 'num_indexes') {
		return count($rows);
	}
	$low  = isset($fields[$field]) ? $reader($base . $fields[$field][0]) : [];
	$high = isset($fields[$field]) ? $reader($base . $fields[$field][1]) : [];
	$out  = [];

	foreach ($rows as $key=>$row) {
		if ($cmd === 'index' || $field === 'index') {
			$out[$key] = $key;
		} elseif (isset($fields[$field])) {
			$out[$key] = ss_nimble_capacity_words($low[$row['physical']] ?? null,$high[$row['physical']] ?? null,in_array($field,['configured', 'logicalUsed'],true) ? 20 : 0);
		} else {
			$out[$key] = trim(preg_replace('/[!\x00-\x1f\x7f]/',' ',$row[$field]) ?? '');
		}
	}

	if ($cmd === 'get') {
		return $out[$index] ?? 'U';
	}

	foreach ($out as $key=>$value) {
		print $key . ($cmd === 'index' ? '' : '!' . $value) . PHP_EOL;
	}

	return '';
}

function ss_nimble_capacity_word(mixed $value):bool {
	return (is_int($value) || is_string($value)) && preg_match('/^(0|[1-9][0-9]*)$/D',(string)$value) === 1 && strlen((string)$value) <= 10 && (float)$value <= 4294967295;
}

/** Decimal strings avoid signed-integer overflow, floating-point rounding, and new extensions. $shift scales by a power of two. */
function ss_nimble_capacity_words(mixed $low,mixed $high,int $shift = 0):string {
	if (!ss_nimble_capacity_word($low) || !ss_nimble_capacity_word($high)) {
		return 'U';
	}
	$value = (string)$high;

	for ($i = 0; $i < 32; $i++) {
		$value = ss_nimble_capacity_add($value,$value);
	}

	$value = ss_nimble_capacity_add($value,(string)$low);

	for ($i = 0; $i < $shift; $i++) {
		$value = ss_nimble_capacity_add($value,$value);
	}

	return $value;
}

/** Internal addition of validated nonnegative decimal strings, with single-digit carries. */
function ss_nimble_capacity_add(string $left,string $right):string {
	$out   = '';
	$carry = 0;
	$a     = strrev($left);
	$b     = strrev($right);

	for ($i = 0,$length = max(strlen($a),strlen($b)); $i < $length || $carry; $i++) {
		$total = (int)($a[$i] ?? '0') + (int)($b[$i] ?? '0') + $carry;
		$out   = (string)($total % 10) . $out;
		$carry = intdiv($total,10);
	}

	return ltrim($out,'0') ?: '0';
}

/** Bounded sample GETs include current identity, online state and both required words. */
function ss_nimble_capacity_reader(array $host,string $physical = '',array $value_columns = [],object|false|null $session = null):callable {
	$session ??= cacti_snmp_session_from_host($host);
	$sample = null;

	return static function (string $oid) use ($session,$physical,$value_columns,&$sample):array {
		if (!is_object($session)) {
			return [];
		}

		if ($physical === '') {
			return cacti_snmp_table_reader_from_host([],'',$session)($oid);
		}

		if (!ss_nimble_capacity_word($physical)) {
			return [];
		}

		if ($sample === null) {
			$columns = [2, 3, 10];

			foreach ($value_columns as $column) {
				if (in_array($column,[4, 5, 6, 7, 52, 53, 54, 55],true)) {
					$columns[] = $column;
				}
			}
			$oids   = array_map(static fn (int $column):string =>'.1.3.6.1.4.1.37447.1.2.1.' . $column . '.' . $physical,$columns);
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
