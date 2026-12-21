#!/usr/bin/env php
<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

global $config;

if (!isset($called_by_script_server)) {
	require_once __DIR__ . '/../include/cli_check.php';
	require_once __DIR__ . '/../lib/snmp_table.php';
	array_shift($_SERVER['argv']);
	$_SERVER['argv'][0] = isset($_SERVER['argv'][0]) && ctype_digit($_SERVER['argv'][0]) ? (int) $_SERVER['argv'][0] : 0;
	print ss_f5_table(...$_SERVER['argv']);
} else {
	require_once __DIR__ . '/../lib/snmp_table.php';
}

/** Count and discover the same storable indices, including composite member indices. */
function ss_f5_table(int $host_id = 0, string $table = '', string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	static $catalog = null;

	if ($catalog === null) {
		$json    = file_get_contents(__DIR__ . '/../resource/script_server/f5_tables.json');
		$catalog = is_string($json) ? json_decode($json, true) : [];
		$catalog = is_array($catalog) ? $catalog : [];
	}
	$definition = $catalog[$table] ?? null;

	$suffix     = $cmd === 'get' ? ss_f5_table_suffix($index) : '';

	if (!is_array($definition) || !in_array($cmd, ['index', 'num_indexes', 'query', 'get'], true) || $suffix === null) {
		return $cmd === 'get' ? 'U' : '';
	}
	$columns = $definition['labels'];
	$metrics = [];

	foreach ($definition['metrics'] as $metric) {
		$columns[$metric['field']] = $metric['column'];
		$metrics[$metric['field']] = $metric;
	}

	if (str_ends_with($field, 'Sample')) {
		$field = substr($field, 0, -6);
	}

	if (in_array($cmd, ['get', 'query'], true) && $field !== 'index' && !isset($columns[$field])) {
		return $cmd === 'get' ? 'U' : '';
	}

	if ($reader === null) {
		$host = $host_id > 0 ? db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$host_id]) : [];

		if (!is_array($host) || !$host) {
			return $cmd === 'get' ? 'U' : '';
		}
		$reader = ss_f5_table_reader($host, $suffix);
	}
	$column = $cmd === 'index' || $cmd === 'num_indexes' || $field === 'index' ? $definition['index_column'] : $columns[$field];
	$rows   = $reader($definition['base'] . '.' . $column);
	$rows   = array_filter($rows, static fn ($key): bool => ss_f5_table_key((string) $key) !== null, ARRAY_FILTER_USE_KEY);

	if ($cmd === 'num_indexes') {
		return count($rows);
	}

	foreach ($rows as $key => $value) {
		if ($field === 'index' || $cmd === 'index') {
			$value = ss_f5_table_key((string) $key);
		} elseif (isset($metrics[$field])) {
			$metric = $metrics[$field];
			// Retain integer strings without a float conversion of Counter64 values.
			$digits = is_string($value) ? ltrim($value, '0') : '';
			$limit  = '18446744073709551615';

			if (!is_string($value) || !preg_match('/^[0-9]+$/D', $value) || strlen($digits) > 20 || (strlen($digits) === 20 && strcmp($digits, $limit) > 0) || ($metric['maximum'] !== 'U' && (float) $value > $metric['maximum']) || (float) $value < $metric['minimum']) {
				$value = 'U';
			}
		} else {
			$value = is_string($value) ? str_replace(["\r", "\n", '!'], ' ', $value) : '';
		}
		$rows[$key] = $value;
	}

	if ($cmd === 'get') {
		return $rows[$suffix] ?? 'U';
	}

	foreach ($rows as $key => $value) {
		print ss_f5_table_key((string) $key) . ($cmd === 'index' ? '' : '!' . $value) . PHP_EOL;
	}

	return '';
}

function ss_f5_table_index(string $index): bool {
	return preg_match('/^(0|[1-9][0-9]{0,9})(?:\.(?:0|[1-9][0-9]{0,9}))*$/D', $index) === 1;
}

/**
 * The key Cacti stores for a table index, or null when it cannot be stored.
 * F5 indexes spell out object names one number per character, so names past about
 * 70 characters overflow Cacti's 255 character column. Those are stored as "x" and
 * the hexadecimal form of SNMP's own variable-length encoding, which can be reversed.
 * Hexadecimal keeps keys distinct in a column that ignores letter case.
 */
function ss_f5_table_key(string $suffix): ?string {
	if (!ss_f5_table_index($suffix)) {
		return null;
	}

	if (strlen($suffix) <= 255) {
		return $suffix;
	}
	$bytes = '';

	foreach (explode('.', $suffix) as $part) {
		$number = (int) $part;
		$packed = chr($number & 0x7f);

		while (($number >>= 7) > 0) {
			$packed = chr(($number & 0x7f) | 0x80) . $packed;
		}
		$bytes .= $packed;
	}
	$key = 'x' . bin2hex($bytes);

	return strlen($key) <= 255 ? $key : null;
}

/** The table index for a stored key, or null when no index is stored under that key. */
function ss_f5_table_suffix(string $key): ?string {
	$suffix = $key;

	if (preg_match('/^x((?:[0-9a-f]{2})+)$/D', $key, $match)) {
		$parts  = [];
		$number = 0;

		foreach (str_split($match[1], 2) as $pair) {
			$byte   = (int) hexdec($pair);
			$number = (($number & 0xffffffff) << 7) | ($byte & 0x7f);

			if ($byte < 0x80) {
				$parts[] = $number;
				$number  = 0;
			}
		}
		$suffix = implode('.', $parts);
	}

	return ss_f5_table_key($suffix) === $key ? $suffix : null;
}

/** Indexed polling uses one targeted GET. Discovery alone walks one column. */
function ss_f5_table_reader(array $host, string $index = '', object|false|null $session = null): callable {
	$session ??= cacti_snmp_session_from_host($host);

	return static function (string $oid) use ($session, $index): array {
		if (!is_object($session)) {
			return [];
		}

		if ($index === '') {
			return cacti_snmp_table_reader_from_host([], '', $session)($oid);
		}

		if (!ss_f5_table_index($index)) {
			return [];
		}
		$result = cacti_snmp_session_get($session, [$oid . '.' . $index]);

		foreach (is_array($result) ? $result : [] as $key => $value) {
			if ('.' . ltrim((string) $key, '.') === $oid . '.' . $index && is_string($value)) {
				return [$index => $value];
			}
		}

		return [];
	};
}
