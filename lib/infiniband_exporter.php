<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

require_once __DIR__ . '/exporter.php';

function infiniband_exporter_profiles(): array {
	static $profiles = null;

	if ($profiles === null) {
		$raw      = file_get_contents(__DIR__ . '/../resource/telemetry/infiniband_profiles.json');
		$data     = is_string($raw) ? json_decode($raw, true) : null;
		$profiles = is_array($data) ? $data : [];
	}

	return $profiles;
}

/** Parse only GUID-bound custom snapshot samples, never join live device-name counters. */
function infiniband_exporter_parse(string $text, string $profile, ?float $now = null): array {
	$now ??= microtime(true);
	$definition = infiniband_exporter_profiles()[$profile] ?? null;

	if (!is_array($definition)) {
		return [];
	}
	$metrics = [];

	foreach ($definition['fields'] as $field => $fact) {
		$metrics[$fact['metric']] = $field;
	}
	$samples = cacti_exporter_samples($text, array_fill_keys(array_merge(array_keys($metrics), ['cacti_infiniband_port_info', 'cacti_infiniband_collected_seconds']), true));

	if ($samples === null || array_filter($samples, static fn (array $sample): bool => $sample['timestamp'] !== null)) {
		return [];
	}
	$metadata = [];
	$stamps   = [];
	$bad      = [];
	$devices  = [];

	foreach ($samples as $sample) {
		$l    = $sample['labels'];
		$guid = $l['guid'] ?? '';
		$port = $l['port'] ?? '';

		if (!preg_match('/^[a-f0-9]{16}$/D', $guid) || trim($guid, '0') === '' || !preg_match('/^[1-9][0-9]{0,2}$/D', $port) || (int) $port > 255) {
			continue;
		}
		$id = $guid . ':' . $port;

		if ($sample['metric'] === 'cacti_infiniband_collected_seconds') {
			if (isset($stamps[$id])) {
				$bad[$id] = true;
			}
			$stamps[$id] = cacti_exporter_integer($sample['value']) && cacti_exporter_nonnegative($sample['value']) !== 'U' && (float) $sample['value'] >= $now - 60 && (float) $sample['value'] <= $now + 5;
		} elseif ($sample['metric'] === 'cacti_infiniband_port_info') {
			$device = $l['device'] ?? '';

			if (($l['link_layer'] ?? '') !== 'InfiniBand' || ($l['node_type'] ?? '') !== 'CA' || $sample['value'] !== '1' || !preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D', $device)) {
				continue;
			}
			$alias = $device . ':' . $port;

			if (isset($metadata[$id]) || isset($devices[$alias])) {
				$bad[$id] = true;

				if (isset($devices[$alias])) {
					$bad[$devices[$alias]] = true;
				}
			}
			$metadata[$id]   = $device;
			$devices[$alias] = $id;
		}
	}

	if (count($metadata) > 256) {
		return [];
	}
	$rows  = [];
	$index = [];

	foreach ($metadata as $id => $device) {
		if (isset($bad[$id]) || !($stamps[$id] ?? false)) {
			continue;
		}
		$key        = hash('sha256', 'infiniband:' . $id);
		$row        = array_fill_keys(array_keys($definition['fields']), 'U');
		$rows[$key] = $row + ['index' => $key, 'identity' => $id, 'name' => $device . ' GUID ' . $id];
		$index[$id] = $key;
	}
	$seen = [];

	foreach ($samples as $sample) {
		$id    = ($sample['labels']['guid'] ?? '') . ':' . ($sample['labels']['port'] ?? '');
		$key   = $index[$id] ?? '';
		$field = $metrics[$sample['metric']] ?? '';

		if (!isset($rows[$key]) || $field === '') {
			continue;
		}
		$maximum            = in_array($field, ['tx_bytes', 'rx_bytes'], true) ? '73786976294838206460' : '18446744073709551615';
		$value              = cacti_exporter_integer_string($sample['value'], $maximum) ?? 'U';
		$fact               = $definition['fields'][$field];
		$rows[$key][$field] = isset($seen[$key][$field]) || cacti_exporter_nonnegative($value) === 'U' || (float) $value < $fact['min'] || ($fact['max'] !== null && (float) $value > $fact['max']) ? 'U' : $value;
		$seen[$key][$field] = true;
	}
	ksort($rows);

	return $rows;
}
