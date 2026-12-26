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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	require_once __DIR__ . '/../include/cli_check.php';
}
require_once __DIR__ . '/../lib/snmp.php';

function cisco_health_number(mixed $value) : int|float|null {
	if (is_string($value) && strtolower(trim($value)) === 'celsius') {
		return 8;
	}

	// Net-SNMP may retain an enum label when MIBs are installed.
	if (is_string($value) && preg_match('/^[A-Za-z][A-Za-z0-9_-]*\((-?[0-9]+)\)$/D', $value, $match)) {
		$value = $match[1];
	}

	return is_numeric($value) ? 0 + $value : null;
}
function cisco_health_temperature(mixed $value, mixed $scale, mixed $precision, mixed $status, bool $cisco = false) : string {
	if ($status != 1 || !is_numeric($value) || !is_numeric($scale) || !is_numeric($precision)
		|| abs($value + 0) >= 1000000000 || $scale < 1 || $scale > 17 || $precision < -8 || $precision > 9) {
		return 'U';
	}
	// ENTITY-SENSOR-MIB: negative precision denotes accuracy, not decimal places.
	$exponent = $cisco && $scale == 14 ? 18 : ($cisco && $scale == 15 ? 15 : ($scale - 9) * 3);
	$result   = $value * pow(10, $exponent - max(0, $precision));

	return is_finite($result) ? (string)$result : 'U';
}
/** Preserve explicit missing OIDs before Cacti normalizes them to an empty string. */
function cisco_health_unit_response(string $raw) : string {
	if (stripos($raw, 'No Such') !== false) {
		return cisco_health_missing_response($raw);
	}

	$value = format_snmp_string($raw, false);

	// Older binary readers can append Cisco's UNITS text. The QFP unit column
	// remains authoritative; stripping the suffix must not scale a second time.
	return preg_replace('/^([0-9]+)\s+(?:kilo )?bytes$/iD', '$1', $value) ?? 'U';
}
/** Keep absent objects distinct from absent instances and ambiguous SNMPv1 errors. */
function cisco_health_missing_response(string $raw) : string {
	if (stripos($raw, 'No Such Instance') !== false) {
		return 'No Such Instance';
	}

	if (stripos($raw, 'noSuchName') !== false || stripos($raw, 'No Such Name') !== false) {
		return 'No Such Name';
	}

	return 'No Such Object';
}
function cisco_health_qfp_factor(int|float|null $unit) : ?int {
	// Unit 4 is bytes on the verified IOS XE C1100 implementations.
	// Unknown unit codes are not guessed. Legacy MIBs without this column use kB.
	if ($unit === null) {
		return 1024;
	}

	return $unit == 4 ? 1 : null;
}
/** Read HC QFP gauges, falling back only on explicit unsupported responses. */
function cisco_health_qfp_memory(string $base, string $index, string $field, callable $get) : int|float|null {
	$columns           = ['total' => [9, 2, 8], 'used' => [11, 3, 10], 'free' => [13, 4, 12]];
	[$hc, $low, $high] = $columns[$field];
	$raw               = $get($base . $hc . '.' . $index);
	$value             = cisco_health_number($raw);

	if ($value !== null || stripos((string)$raw, 'No Such') === false) {
		return $value;
	}
	$low  = cisco_health_number($get($base . $low . '.' . $index));
	$raw  = $get($base . $high . '.' . $index);
	$high = cisco_health_number($raw);

	if ($high === null && stripos((string)$raw, 'No Such') !== false) {
		$high = 0;
	}

	return $low !== null && $high !== null && $low >= 0 && $low <= 4294967295 && $high >= 0 && $high <= 4294967295
		? $high * 4294967296 + $low : null;
}
function ss_cisco_health(int|string $host_id = 0, string $kind = '', string $cmd = 'index', string $field = '', string $index = '') : string {
	if (!ctype_digit((string)$host_id) || !in_array($kind, ['memory', 'qfp_memory', 'temperature', 'cellular'], true)) {
		return 'U';
	}
	// Share only the immediately adjacent complementary used/free request. A repeat,
	// another resource, discovery, or a delay expires the pair; readings never persist
	// into the next polling pass. Keep at most one host and one pool in memory.
	static $pair = null;
	$key         = (int)$host_id . ':' . $kind . ':' . $index;
	$paired      = $cmd                                      === 'get' && $kind !== 'temperature' && in_array($field, ['used', 'free'], true);
	$reuse       = $paired && $pair !== null && $pair['key'] === $key
		&& $pair['field'] !== $field && hrtime(true) - $pair['time'] < 5000000000;
	$values = $reuse ? $pair['values'] : [];
	$h      = $reuse ? $pair['host'] : null;
	$pair   = null;

	if (!$reuse) {
		$h = db_fetch_row_prepared('SELECT hostname, snmp_community, snmp_version,
		snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase,
		snmp_priv_protocol, snmp_context, snmp_port, snmp_timeout,
		snmp_engine_id, bulk_walk_size
		FROM host WHERE id = ?', [(int)$host_id]);
	}

	if (!is_array($h) || !$h) {
		return 'U';
	}
	// Zero delegates retries to Cacti's SNMP setting, not ICMP availability checks.
	$args = [$h['hostname'], $h['snmp_community'], '', $h['snmp_version'], $h['snmp_username'],
		$h['snmp_password'], $h['snmp_auth_protocol'], $h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
		$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'], 0];
	$engine   = $h['snmp_engine_id'] ?? '';
	$walkSize = max(1, (int)($h['bulk_walk_size'] ?? 10));
	$get      = function ($oid) use ($args, $engine, $kind, &$values) {
		if (!array_key_exists($oid, $values)) {
			$a            = $args;
			$a[2]         = $oid;
			$a[]          = SNMP_POLLER;
			$a[]          = $engine;

			// Preserve missing columns for memory fallbacks and legacy QFP units.
			if ($oid === '.1.3.6.1.4.1.9.9.221.1.1.1.1.3' || $kind === 'cellular' && !str_starts_with($oid, '.1.3.6.1.2.1.47.') || preg_match('/^\.1\.3\.6\.1\.4\.1\.9\.9\.715\.1\.1\.7\.1\.(2|3|4|8|9|10|11|12|13|16)\./', $oid)
				|| preg_match('/^\.1\.3\.6\.1\.4\.1\.9\.9\.48\.1\.1\.1\.(5|6)\./', $oid)
				|| preg_match('/^\.1\.3\.6\.1\.4\.1\.9\.9\.221\.1\.1\.1\.1\.(7|8|17|18|19|20)\./', $oid)) {
				$raw          = cisco_health_snmp_get_raw(...$a, numeric_value: true);
				$values[$oid] = cisco_health_unit_response((string)$raw);
			} else {
				$values[$oid] = cacti_snmp_get(...$a);
			}
		}

		return $values[$oid];
	};
	$walk = function ($oid) use ($args, $engine, $walkSize) {
		$a    = $args;
		$a[2] = $oid;
		$a[]  = $walkSize;
		$a[]  = SNMP_POLLER;
		$a[]  = $engine;
		$rows = cacti_snmp_walk(...$a);
		$out  = [];

		foreach ((array)$rows as $row) {
			$key    = ltrim($row['oid'] ?? '', '.');
			$prefix = ltrim($oid, '.') . '.';

			if (strpos($key, $prefix) === 0) {
				$out[substr($key, strlen($prefix))] = $row['value'];
			}
		}

		return $out;
	};

	$result = cisco_health_query($kind, $cmd, $field, $index, $get, $walk);

	if ($paired && !$reuse) {
		$pair = ['key' => $key, 'field' => $field, 'time' => hrtime(true), 'host' => $h, 'values' => $values];
	}

	return $result;
}

/** Resolve only the resource requested by a combined graph's label field. */
function cisco_health_label(string $kind, string $index, callable $get) : string {
	if (!preg_match('/^[0-9]+(?:\.[0-9]+)*$/D', $index)) {
		return 'U';
	}
	$names = '.1.3.6.1.2.1.47.1.1.1.1.7.';
	$parts = explode('.', $index);

	if ($kind === 'memory') {
		$oid   = count($parts) === 1 ? '.1.3.6.1.4.1.9.9.48.1.1.1.2.' : '.1.3.6.1.4.1.9.9.221.1.1.1.1.3.';
		$label = (string)$get($oid . $index);

		if ($label === '' || $label === 'U' || stripos($label, 'No Such') !== false) {
			return 'U';
		}

		if (count($parts) > 1) {
			$entity = (string)$get($names . $parts[0]);

			if ($entity !== '' && $entity !== 'U' && stripos($entity, 'No Such') === false) {
				$label = $entity . ' / ' . $label;
			}
		}
	} elseif ($kind === 'qfp_memory') {
		$label = (string)$get($names . $parts[0]);

		if ($label !== '' && $label !== 'U' && stripos($label, 'No Such') === false) {
			$type = end($parts);
			$label .= ' / ' . ($type === '1' ? 'DRAM' : 'Resource ' . $type);
		}
	} elseif ($kind === 'temperature') {
		$label = (string)$get($names . $index);
	} else {
		return 'U';
	}

	return $label === '' || $label === 'U' || stripos($label, 'No Such') !== false
		? 'U' : str_replace(["\r", "\n", '!'], ' ', $label);
}

/** Execute one query using injectable SNMP readers; no database state is required here. */
function cisco_health_query(string $kind, string $cmd, string $field, string $index, callable $get, callable $walk) : string {
	if (!in_array($kind, ['memory', 'qfp_memory', 'temperature', 'cellular'], true)) {
		return 'U';
	}

	if ($kind === 'cellular') {
		return cisco_health_cellular($cmd, $field, $index, $get, $walk);
	}

	if ($cmd === 'get' && $field === 'name') {
		return cisco_health_label($kind, $index, $get);
	}
	$mem       = '.1.3.6.1.4.1.9.9.221.1.1.1.1.';
	$qfp       = '.1.3.6.1.4.1.9.9.715.1.1.7.1.';
	$temp      = '.1.3.6.1.2.1.99.1.1.1.';
	$legacyMem = '.1.3.6.1.4.1.9.9.48.1.1.1.';
	$ciscoTemp = '.1.3.6.1.4.1.9.9.91.1.1.1.1.';
	$names     = '.1.3.6.1.2.1.47.1.1.1.1.7.';

	if ($cmd === 'get') {
		if (!preg_match('/^[0-9]+(?:\.[0-9]+)*$/D', $index)) {
			return 'U';
		}

		if ($kind === 'temperature') {
			if ($field !== 'temperature') {
				return 'U';
			}
			$type = $get($temp . '1.' . $index);

			// Try the Cisco table when no standard sensor type is readable.
			if (cisco_health_number($type) === null) {
				$temp = $ciscoTemp;
				$type = $get($temp . '1.' . $index);
			}

			if (cisco_health_number($type)!=8) {
				return 'U';
			}

			return cisco_health_temperature(cisco_health_number($get($temp . '4.' . $index)),
				cisco_health_number($get($temp . '2.' . $index)), cisco_health_number($get($temp . '3.' . $index)),
				cisco_health_number($get($temp . '5.' . $index)), $temp === $ciscoTemp);
		}

		if (!in_array($field, ['used', 'free'], true)) {
			return 'U';
		}

		if ($kind === 'memory') {
			// Legacy pool indexes have one component; enhanced indexes have two.
			if (ctype_digit((string)$index)) {
				if (cisco_health_number($get($legacyMem . '4.' . $index))!=1) {
					return 'U';
				}
				$v = cisco_health_number($get($legacyMem . ($field === 'used' ? '5.' : '6.') . $index));

				return $v !== null && $v >= 0 ? (string)$v : 'U';
			}

			if (cisco_health_number($get($mem . '6.' . $index))!=1) {
				return 'U';
			}
			$raw = $get($mem . ($field === 'used' ? '18.' : '20.') . $index);
			$v   = cisco_health_number($raw);

			// Older enhanced tables expose 32-bit gauges without the HC columns.
			// Fall back only on an explicit missing OID, never on a timeout.
			if ($v === null && stripos((string)$raw, 'No Such') !== false) {
				$low     = cisco_health_number($get($mem . ($field === 'used' ? '7.' : '8.') . $index));
				$rawHigh = $get($mem . ($field === 'used' ? '17.' : '19.') . $index);
				$high    = cisco_health_number($rawHigh);

				if ($high === null && stripos((string)$rawHigh, 'No Such') !== false) {
					$high = 0;
				}

				if ($low !== null && $high !== null && $low >= 0 && $low <= 4294967295 && $high >= 0 && $high <= 4294967295) {
					$v = $high * 4294967296 + $low;
				}
			}

			return $v !== null && $v >= 0 ? (string)$v : 'U';
		}
		$rawUnit = $get($qfp . '16.' . $index);
		$unit    = cisco_health_number($rawUnit);

		// A failed request must not silently change units.
		if ($unit === null && stripos((string)$rawUnit,'No Such') === false) {
			return 'U';
		}
		$factor = cisco_health_qfp_factor($unit);
		$v      = cisco_health_qfp_memory($qfp, $index, $field, $get);

		return $factor !== null && $v !== null && $v >= 0 ? (string)($v * $factor) : 'U';
	}
	$labels        = [];
	$resolve_names = $cmd === 'query' && $field === 'name';

	if ($kind === 'memory') {
		$enhanced = $walk($mem . '3');

		foreach ($enhanced as $idx=>$name) {
			$entity       = explode('.', $idx)[0];
			$entityName   = $resolve_names ? $get($names . $entity) : '';
			$labels[$idx] = trim($entityName . ' / ' . $name, ' /');
		}

		// Do not merge two unrelated index spaces: they may describe the same pools.
		// A GET of the column must report an absent object. NoSuchInstance
		// (supported column, no instance), SNMPv1 noSuchName and failures
		// cannot establish that the enhanced table is unsupported.
		if (!$enhanced && $get($mem . '3') === 'No Such Object') {
			foreach ($walk($legacyMem . '2') as $idx=>$name) {
				if (ctype_digit((string)$idx)) {
					$labels[$idx] = $name;
				}
			}
		}
	} elseif ($kind === 'qfp_memory') {
		$totals = $walk($qfp . '9');

		// Original gauges also identify resources on pre-HC implementations.
		// Confirm a missing HC value by GET; an empty/partial walk may be a timeout.
		foreach ($walk($qfp . '2') as $idx => $total) {
			if (!array_key_exists($idx, $totals)) {
				$totals[$idx] = cisco_health_qfp_memory($qfp, (string)$idx, 'total', $get);
			}
		}

		foreach ($totals as $idx=>$total) {
			$total = cisco_health_unit_response((string)$total);

			if (!is_numeric($total) || $total <= 0) {
				continue;
			}
			$parts        = explode('.', $idx);
			$type         = end($parts);
			$resource     = $type == 1 ? 'DRAM' : 'Resource ' . $type;
			$labels[$idx] = $resolve_names ? $get($names . $parts[0]) . ' / ' . $resource : '';
		}
	} else {
		// Both sensor tables use entPhysicalIndex, so union by index avoids duplicates.
		$types = $walk($temp . '1') + $walk($ciscoTemp . '1');

		foreach ($types as $idx=>$type) {
			if (cisco_health_number($type) === 8) {
				$name         = $resolve_names ? $get($names . $idx) : '';
				$labels[$idx] = $name ?: 'Sensor ' . $idx;
			}
		}
	}

	if ($cmd === 'num_indexes') {
		return (string)count($labels);
	}
	$out = [];

	foreach ($labels as $idx=>$name) {
		if ($cmd === 'index') {
			$out[] = $idx;
		} elseif ($cmd === 'query' && in_array($field,['index', 'name'],true)) {
			$out[] = $idx . '!' . ($field === 'index' ? $idx : str_replace(["\r", "\n", '!'], ' ', $name));
		}
	}

	return implode("\n", $out) . (count($out) ? "\n" : '');
}

/** Keep cellular values in raw MIB units; the graph converts tenths of dB once. */
function cisco_health_cellular(string $cmd, string $field, string $index, callable $get, callable $walk) : string {
	$base = '.1.3.6.1.4.1.9.9.817.1.1.1.1.1.';
	$oids = ['rssi' => '.1.3.6.1.4.1.9.9.661.1.3.4.1.1.1.', 'rsrp' => $base . '1.', 'rsrq' => $base . '2.', 'snr' => $base . '3.'];

	if ($cmd === 'get') {
		if (!ctype_digit($index) || !isset($oids[$field])) {
			return 'U';
		}
		$value = cisco_health_number($get($oids[$field] . $index));

		return $value === null ? 'U' : (string)$value;
	}
	$rows    = $walk($base . '1');
	$indexes = array_filter(array_keys($rows), static fn ($key) => ctype_digit((string)$key));

	if ($cmd === 'num_indexes') {
		return (string)count($indexes);
	}
	$out = [];

	foreach ($indexes as $idx) {
		if ($cmd === 'index') {
			$out[] = $idx;
		} elseif ($cmd === 'query' && in_array($field, ['index', 'name', 'band'], true)) {
			$value = $idx;

			if ($field === 'name') {
				$value = $get('.1.3.6.1.2.1.47.1.1.1.1.7.' . $idx);
			} elseif ($field === 'band') {
				$value = $get($base . '6.' . $idx);
			}
			$out[] = $idx . '!' . str_replace(["\r", "\n", '!'], ' ', (string)$value);
		}
	}

	return implode("\n", $out) . ($out ? "\n" : '');
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	$args = $_SERVER['argv'];
	array_shift($args);
	print ss_cisco_health(...$args);
}

/**
 * Windows pipe reads may block even after stream_set_blocking(false).
 *
 * @param list<string> $command
 */
function cisco_health_binary_get_files(array $command, int|float $timeout, string $version, bool $numeric) : string {
	$stdout = tmpfile();
	$stderr = tmpfile();

	if ($stdout === false || $stderr === false) {
		if (is_resource($stdout)) {
			fclose($stdout);
		}

		if (is_resource($stderr)) {
			fclose($stderr);
		}

		return 'U';
	}
	$process = null;

	try {
		$process = @proc_open($command, [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr], $pipes, null, null, ['bypass_shell' => true]);

		if (!is_resource($process)) {
			return 'U';
		}
		fclose($pipes[0]);
		$deadline = hrtime(true) + max(1, $timeout) * 1000000000;

		while (true) {
			$status   = proc_get_status($process);
			$out_stat = fstat($stdout);
			$err_stat = fstat($stderr);

			if (!$out_stat || !$err_stat || $out_stat['size'] + $err_stat['size'] > 1048576 || hrtime(true) >= $deadline) {
				proc_terminate($process, 9);

				return 'U';
			}

			if (!$status['running']) {
				$exit = $status['exitcode'];

				break;
			}
			usleep(2000);
		}
		$closed  = proc_close($process);
		$process = null;
		rewind($stdout);
		rewind($stderr);

		return cisco_health_binary_response((string)stream_get_contents($stdout, 1048577),
			(string)stream_get_contents($stderr, 1048577), $exit >= 0 ? $exit : $closed, $version, $numeric);
	} finally {
		if (is_resource($process)) {
			proc_close($process);
		}
		fclose($stdout);
		fclose($stderr);
	}
}

/** Run one binary GET, retaining stderr without exposing credentials or changing core. */
function cisco_health_binary_get(array $command, int|float $timeout, string $version, bool $numeric) : string {
	// Both SNMP argument builders can return numeric arguments or keyed arrays.
	$command = array_map('strval', array_values($command));

	if (PHP_OS_FAMILY === 'Windows') {
		return cisco_health_binary_get_files($command, $timeout, $version, $numeric);
	}
	$process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		return 'U';
	}
	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);
	$stdout   = '';
	$stderr   = '';
	$exit     = -1;
	$failed   = false;
	$deadline = hrtime(true) + max(1, $timeout) * 1000000000;

	while (true) {
		$stdout .= (string)stream_get_contents($pipes[1], 65536);
		$stderr .= (string)stream_get_contents($pipes[2], 65536);
		$status = proc_get_status($process);

		// A GET returns one value. Bound both output and total elapsed time.
		if (strlen($stdout) + strlen($stderr) > 1048576 || hrtime(true) >= $deadline) {
			$failed = true;
			proc_terminate($process, 9);

			break;
		}

		if (!$status['running']) {
			$exit = $status['exitcode'];
			$stdout .= (string)stream_get_contents($pipes[1], 65536);
			$stderr .= (string)stream_get_contents($pipes[2], 65536);

			break;
		}
		usleep(2000);
	}
	fclose($pipes[1]);
	fclose($pipes[2]);
	$closed = proc_close($process);

	if ($failed || strlen($stdout) + strlen($stderr) > 1048576) {
		return 'U';
	}

	if ($exit < 0) {
		$exit = $closed;
	}

	return cisco_health_binary_response($stdout, $stderr, $exit, $version, $numeric);
}

/** Classify a completed GET without treating transport errors as missing OIDs. */
function cisco_health_binary_response(string $stdout, string $stderr, int $exit, string $version, bool $numeric) : string {
	// SNMPv1 reports missing columns as an error packet on stderr, unlike v2.
	// Do not allow connection/authentication failures to select legacy gauges.
	if ($numeric && $version === '1' && $exit === 2 && trim($stdout) === ''
		&& preg_match('/^Reason: \(noSuchName\)/m', $stderr)
		&& !preg_match('/timeout|authentication|authorization|no response/i', $stderr)) {
		return 'No Such Name';
	}
	$value = trim(preg_replace('/[\r\n]+/', ' ', $stdout) ?? '');

	return $exit === 0 && $value !== '' && stripos($value . $stderr, 'Timeout') === false ? $value : 'U';
}

/** Numeric reads are local to this collector; shared Cacti SNMP behaviour is unchanged. */
function cisco_health_snmp_get_raw(string $hostname, mixed $community, string $oid, int|string $version, mixed $auth_user = '', mixed $auth_pass = '',
	mixed $auth_proto = '', mixed $priv_pass = '', mixed $priv_proto = '', mixed $context = '',
	mixed $port = 161, mixed $timeout_ms = 500, mixed $retries = 0, mixed $environ = SNMP_POLLER,
	string $engineid = '', int $value_output_format = SNMP_STRING_OUTPUT_GUESS, bool $numeric_value = false) : string {
	global $snmp_error;

	$max_oids   = 1;
	$snmp_error = '';

	if ($oid === '' || !cacti_snmp_options_sanitize($version, $community, $port, $timeout_ms, $retries, $max_oids)) {
		return 'U';
	}

	if (snmp_get_method('get', $version, $context, $engineid, $value_output_format, auth_proto: $auth_proto, priv_proto: $priv_proto) == SNMP_METHOD_PHP) {
		/* make sure snmp* is verbose so we can see what types of data
		we are getting back */
		snmp_set_quick_print(false);

		$timeout_us = max(1, (int) ($timeout_ms * 1000));
		$snmp_value = 'U';

		if (function_exists('snmp_set_enum_print')) {
			snmp_set_enum_print(true);
		}

		// Numeric callers need wire values, not MIB DISPLAY-HINT or UNITS formatting.
		// Preserve explicit unsupported-OID warnings; false alone also means timeout.
		$retrieval = null;

		if ($numeric_value) {
			$retrieval = snmp_get_valueretrieval();
			snmp_set_valueretrieval(SNMP_VALUE_PLAIN);
			$previous_handler = null;
			$previous_handler = set_error_handler(static function ($severity, $message, $file, $line) use (&$snmp_error, &$previous_handler) {
				if (preg_match('/^snmp(?:2_|3_)?get\(/', $message)) {
					$snmp_error = $message;

					return true;
				}

				return $previous_handler ? $previous_handler($severity, $message, $file, $line) : false;
			});
		}

		try {
			if ($version == '1') {
				$snmp_value = @snmpget(snmp_format_agent($hostname, $port), $community, $oid, $timeout_us, $retries);
			} elseif ($version == '2') {
				$snmp_value = @snmp2_get(snmp_format_agent($hostname, $port), $community, $oid, $timeout_us, $retries);
			} else {
				if ($priv_proto == '[None]' || $priv_pass == '') {
					if ($auth_pass == '' || $auth_proto == '[None]') {
						$sec_level   = 'noAuthNoPriv';
					} else {
						$sec_level   = 'authNoPriv';
					}

					$priv_proto = '';
				} else {
					$sec_level = 'authPriv';
				}

				// snmp_get_method() checks protocol support against the running extension.
				$security = [$auth_user, $sec_level, snmp_native_protocol($auth_proto), $auth_pass,
					snmp_native_protocol($priv_proto), $priv_pass];
				$snmp_value = @snmp3_get(snmp_format_agent($hostname, $port), ...$security, object_id: $oid, timeout: $timeout_us, retries: $retries);
			}
		} catch (\Throwable $ex) {
			$snmp_error = $ex->getMessage();
			$snmp_value = false;
		} finally {
			if ($numeric_value) {
				restore_error_handler();
				snmp_set_valueretrieval($retrieval);
			}
		}

		if ($snmp_value === false && $numeric_value && preg_match('/No Such (?:Object|Instance)|noSuchName/i', $snmp_error)) {
			$snmp_value = cisco_health_missing_response($snmp_error);
		}

		if ($snmp_value === false) {
			$reason = cacti_snmp_failure_reason($snmp_error, [$community, $auth_pass, $priv_pass]);
			cacti_log("WARNING: SNMP Error:'$reason', Device:'$hostname', OID:'$oid'", false);
			$snmp_value = 'U';
		}

		return $snmp_value;
	}

	// The core binary reader discards stderr, including SNMPv1 noSuchName.
	$hostname   = cacti_format_ipv6_colon($hostname);

	// net snmp want the timeout in seconds
	$timeout_s = (int) ceil($timeout_ms / 1000);

	// Older branches expose v3 credential arrays but not the full GET builder.
	// Pass arguments directly: a POSIX shell/exec prefix does not run on Windows.
	if (!function_exists('cacti_get_snmp_auth_args') || !function_exists('snmp_format_target_arg')
		|| !function_exists('cacti_snmp_debug_command') || !function_exists('cacti_snmp_command_timeout')) {
		if ($version == '1' || $version == '2') {
			$snmp_auth = ['-c', (string)$community];
			$version   = $version == '2' ? '2c' : '1';
		} elseif ($version == '3') {
			$snmp_auth = snmp_build_v3_cred_args($auth_proto, $auth_user, $auth_pass, $priv_proto, $priv_pass);

			if (!$snmp_auth) {
				return 'U';
			}

			if ($context !== '') {
				$snmp_auth = array_merge($snmp_auth, ['-n', (string)$context]);
			}

			if ($engineid !== '') {
				$snmp_auth = array_merge($snmp_auth, ['-e', (string)$engineid]);
			}
		} else {
			return 'U';
		}
		$target = preg_match('/^(udp6?|tcp6?|unix):/i', $hostname)
			? snmp_format_agent($hostname, $port)
			: $hostname . ':' . (int) $port;
		$command = array_merge([read_config_option('path_snmpget')],
			$numeric_value ? ['-m', '', '-OU'] : [],
			['-Ofntev' . ($value_output_format == SNMP_STRING_OUTPUT_HEX ? 'x' : '')],
			$snmp_auth, ['-v', (string)$version, '-t', (string)$timeout_s,
				'-r', (string)$retries, '--', $target, $oid]);

		return cisco_health_binary_get($command, ($timeout_s * ($retries + 1)) + 2, (string)$version, $numeric_value);
	}

	$snmp_auth = cacti_get_snmp_auth_args($version, $community, $auth_proto, $auth_user,
		$auth_pass, $priv_proto, $priv_pass, $context, $engineid);

	// no valid snmp version has been set, get out
	if (empty($snmp_auth)) {
		return 'U';
	}

	$binary = read_config_option('path_snmpget');
	$args   = array_merge(['-Ofntev' . ($value_output_format == SNMP_STRING_OUTPUT_HEX ? 'x' : '')],
		$snmp_auth, ['-v', $version, '-t', (string) $timeout_s, '-r', (string) $retries, '--',
		snmp_format_target_arg($hostname, $port), $oid]);

	if ($numeric_value) {
		$args = array_merge(['-m', '', '-OU'], $args);
	}

	cacti_snmp_debug_command($binary, $args);

	return cisco_health_binary_get(array_merge([$binary], $args),
		cacti_snmp_command_timeout($timeout_s, $retries), (string)$version, $numeric_value);
}
