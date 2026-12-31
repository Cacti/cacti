<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

/**
 * Read a bounded scalar from the Linux sysfs ABI. Missing or unsupported stays absent.
 * Hardware and hotplug state can change between two reads.
 * @phpstan-impure
 */
function infiniband_sysfs_scalar(string $path): ?string {
	$stream = @fopen($path, 'rb');

	if (!is_resource($stream)) {
		return null;
	}

	try {
		$value = stream_get_contents($stream, 257);

		return is_string($value) && strlen($value) <= 256 ? trim($value) : null;
	} finally {
		fclose($stream);
	}
}

/** Return canonical unsigned 64-bit decimal without floating point conversion. */
function infiniband_sysfs_counter(?string $value): ?string {
	if (!is_string($value) || !preg_match('/^[0-9]{1,20}$/D', $value)) {
		return null;
	}
	$value = ltrim($value, '0');
	$value = $value === '' ? '0' : $value;

	return strlen($value) < 20 || strcmp($value, '18446744073709551615') <= 0 ? $value : null;
}

/** Sysfs traffic values are four-octet units. Preserve integer precision beyond PHP_INT_MAX. */
function infiniband_sysfs_bytes(string $words): string {
	$out   = '';
	$carry = 0;

	for ($i = strlen($words) - 1; $i >= 0; $i--) {
		$value = ((int) $words[$i]) * 4 + $carry;
		$out   = (string) ($value % 10) . $out;
		$carry = intdiv($value, 10);
	}

	return ($carry ? (string) $carry : '') . $out;
}

/** @return list<string> */
function infiniband_sysfs_entries(string $root): array {
	if (!is_dir($root) || !is_readable($root)) {
		throw new RuntimeException('InfiniBand sysfs directory unavailable');
	}
	$entries = [];
	$count   = 0;

	foreach (new DirectoryIterator($root) as $entry) {
		if (++$count > 1024) {
			throw new RuntimeException('InfiniBand directory limit exceeded');
		}

		if (!$entry->isDot() && $entry->isDir() && preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D', $entry->getFilename())) {
			$entries[] = $entry->getFilename();
		}
	}
	sort($entries);

	return $entries;
}

/**
 * Collect one read-only local CA snapshot; never walk or query remote fabric nodes.
 * GUID is rechecked after all port reads so a rebind cannot attach old counters to a new HCA.
 */
function infiniband_sysfs_collect(string $root = '/sys/class/infiniband', ?int $now = null, ?callable $read = null): string {
	$now ??= time();
	$read ??= 'infiniband_sysfs_scalar';
	$ports         = [];
	$bad           = [];
	$count         = 0;
	$counter_paths = ['tx_bytes' => 'port_xmit_data', 'rx_bytes' => 'port_rcv_data', 'tx_packets' => 'port_xmit_packets', 'rx_packets' => 'port_rcv_packets', 'rx_errors' => 'port_rcv_errors', 'tx_discards' => 'port_xmit_discards', 'link_down' => 'link_downed', 'link_recovery' => 'link_error_recovery', 'symbol_errors' => 'symbol_error', 'tx_wait' => 'port_xmit_wait'];

	foreach (infiniband_sysfs_entries($root) as $device) {
		$base      = $root . '/' . $device;
		$guid_raw  = $read($base . '/node_guid');
		$node_type = $read($base . '/node_type');
		$guid      = strtolower(str_replace(':', '', $guid_raw ?? ''));

		if ($node_type !== '1: CA' || !preg_match('/^[a-f0-9]{16}$/D', $guid) || trim($guid, '0') === '' || !is_dir($base . '/ports')) {
			continue;
		}
		$pending = [];

		foreach (infiniband_sysfs_entries($base . '/ports') as $port) {
			if (!preg_match('/^[1-9][0-9]{0,2}$/D', $port) || (int) $port > 255) {
				continue;
			}

			if (++$count > 256) {
				throw new RuntimeException('InfiniBand port limit exceeded');
			}
			$path = $base . '/ports/' . $port;

			if ($read($path . '/link_layer') !== 'InfiniBand') {
				continue;
			}
			$labels = '{guid="' . $guid . '",port="' . $port . '"}';
			$lines  = ['cacti_infiniband_port_info{guid="' . $guid . '",port="' . $port . '",device="' . $device . '",link_layer="InfiniBand",node_type="CA"} 1', 'cacti_infiniband_collected_seconds' . $labels . ' ' . $now];

			foreach (['state' => ['state', 5], 'physical_state' => ['phys_state', 7]] as $field => [$file, $max]) {
				$value = $read($path . '/' . $file);

				if (is_string($value) && preg_match('/^([1-9]): [A-Za-z_ ]+$/D', $value, $match) && (int) $match[1] <= $max) {
					$lines[] = 'cacti_infiniband_' . $field . $labels . ' ' . $match[1];
				}
			}

			foreach ($counter_paths as $field => $file) {
				$value = infiniband_sysfs_counter($read($path . '/counters/' . $file));

				if ($value !== null) {
					if ($field === 'tx_bytes' || $field === 'rx_bytes') {
						$value = infiniband_sysfs_bytes($value);
					}
					$lines[] = 'cacti_infiniband_' . $field . '_total' . $labels . ' ' . $value;
				}
			}

			if ($read($path . '/link_layer') === 'InfiniBand') {
				$pending[$guid . ':' . $port] = implode("\n", $lines) . "\n";
			}
		}

		$identity_after = [$read($base . '/node_guid'), $read($base . '/node_type')];

		if ($identity_after !== [$guid_raw, $node_type]) {
			continue;
		}

		foreach ($pending as $identity => $text) {
			if (isset($ports[$identity])) {
				$bad[$identity] = true;
			}
			$ports[$identity] = $text;
		}
	}

	return implode('', array_diff_key($ports, $bad));
}
