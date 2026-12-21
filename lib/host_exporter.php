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

require_once __DIR__ . '/exporter.php';

function host_exporter_profiles(): array {
	static $profiles = null;

	if ($profiles === null) {
		$raw      = file_get_contents(__DIR__ . '/../resource/telemetry/host_profiles.json');
		$decoded  = is_string($raw) ? json_decode($raw, true) : null;
		$profiles = is_array($decoded) ? $decoded : [];
	}

	return $profiles;
}

/** @return array<string, string> */
function host_exporter_empty_row(array $fields): array {
	$row = [];

	foreach (array_keys($fields) as $field) {
		if (is_string($field)) {
			$row[$field] = 'U';
		}
	}

	return $row;
}

function host_exporter_metadata(string $value): string {
	$value = preg_replace('/[!\x00-\x1f\x7f]/', ' ', $value) ?? '';

	return preg_match('//u', $value) ? mb_strcut($value, 0, 255, 'UTF-8') : '';
}

/** @return array<string, array<string, string>> */
function host_exporter_parse(string $text, string $profile, ?float $now = null): array {
	$now ??= microtime(true);
	$definition = host_exporter_profiles()[$profile] ?? null;

	if (!is_array($definition)) {
		return [];
	}
	$accepted = array_fill_keys(['node_disk_info', 'container_start_time_seconds'], true);
	$metrics  = [];

	foreach ($definition['fields'] as $key => $fact) {
		$accepted[$fact['metric']] = true;
		$metrics[$fact['metric']]  = $key;
	}
	$samples = cacti_exporter_samples($text, $accepted);

	if ($samples === null) {
		return [];
	}

	if ($profile !== 'cadvisor' && array_filter($samples, static fn (array $sample): bool => $sample['timestamp'] !== null)) {
		return [];
	}

	if ($profile === 'node_host') {
		return host_exporter_node_host($samples);
	}
	$metadata   = [];
	$bad        = [];
	$identities = [];

	foreach ($samples as $sample) {
		$l = $sample['labels'];

		if ($profile === 'node_disk' && $sample['metric'] === 'node_disk_info') {
			$device = $l['device'] ?? '';
			$wwn    = strtolower($l['wwn'] ?? '');

			if (!preg_match('/^nvme[0-9]+n[0-9]+$/D', $device) || !preg_match('/^(?:0x|eui\.|uuid\.)[0-9a-f-]{16,128}$/D', $wwn) || !preg_match('/[1-9a-f]/', preg_replace('/^(?:0x|eui\.|uuid\.)/', '', $wwn) ?? '')) {
				continue;
			}
			$id       = $device;
			$identity = $wwn;
			$row      = ['name' => host_exporter_metadata(($l['model'] ?? $device) . ' ' . ($l['serial'] ?? '')), 'identity' => $wwn];
		} elseif ($profile === 'cadvisor' && $sample['metric'] === 'container_start_time_seconds') {
			$id = $l['id'] ?? '';

			if (($l['image'] ?? '') === '' || !preg_match('/(?:^|[\/:\-])([0-9a-f]{64})(?:\.scope)?$/D', $id, $container) || cacti_exporter_nonnegative($sample['value']) === 'U' || (float) $sample['value'] <= 0 || (float) $sample['value'] > $now + 5) {
				continue;
			}
			$identity = $container[1] . ':' . sprintf('%.6F', (float) $sample['value']);
			$row      = ['name' => host_exporter_metadata($l['name'] ?? $container[1]), 'identity' => $identity];
		} else {
			continue;
		}

		if (isset($metadata[$id]) || isset($identities[$identity])) {
			$bad[$id] = true;

			if (isset($identities[$identity])) {
				$bad[$identities[$identity]] = true;
			}
		}
		$identities[$identity] = $id;
		$row['index']          = hash('sha256', $profile . ':' . $identity);
		$metadata[$id]         = $row;

		if (count($metadata) > 256) {
			return [];
		}
	}
	$rows = [];
	$seen = [];

	foreach ($metadata as $id => $meta) {
		if (!isset($bad[$id])) {
			$rows[$meta['index']] = array_merge(host_exporter_empty_row($definition['fields']), $meta);
		}
	}

	foreach ($samples as $sample) {
		$l     = $sample['labels'];
		$id    = $l[$profile === 'node_disk' ? 'device' : 'id'] ?? '';
		$index = $metadata[$id]['index'] ?? '';
		$field = $metrics[$sample['metric']] ?? null;

		if (!isset($rows[$index]) || !is_string($field)) {
			continue;
		}

		if (isset($seen[$index][$field])) {
			$rows[$index][$field] = 'U';

			continue;
		}
		$seen[$index][$field] = true;

		if ($profile === 'cadvisor' && $field !== 'memory_limit') {
			$stamp = $sample['timestamp'];

			if (!is_string($stamp) || !preg_match('/^[0-9]{1,15}$/D', $stamp) || (float) $stamp / 1000 < $now - 60 || (float) $stamp / 1000 > $now + 5) {
				continue;
			}
		}
		$value                = cacti_exporter_nonnegative($sample['value']);
		$rows[$index][$field] = $definition['fields'][$field]['native_type'] === 'integer' ? (cacti_exporter_integer_string($value) ?? 'U') : $value;
	}
	ksort($rows);

	return $rows;
}

/** @return array<string, array<string, string>> */
function host_exporter_node_host(array $samples): array {
	$row         = host_exporter_empty_row(host_exporter_profiles()['node_host']['fields']);
	$cpu         = [];
	$memory_seen = [];

	foreach ($samples as $sample) {
		if ($sample['metric'] === 'node_cpu_seconds_total') {
			$id   = $sample['labels']['cpu'] ?? '';
			$mode = $sample['labels']['mode'] ?? '';

			if (!preg_match('/^(0|[1-9][0-9]{0,4})$/D', $id) || !preg_match('/^[a-z_]+$/D', $mode)) {
				return [];
			}
			$cpu[$id][$mode] = isset($cpu[$id][$mode]) ? 'U' : cacti_exporter_nonnegative($sample['value']);
		} else {
			$key = match ($sample['metric']) {
				'node_memory_MemTotal_bytes' => 'memory_total', 'node_memory_MemAvailable_bytes' => 'memory_available', default => ''
			};

			if ($key !== '') {
				$row[$key]         = isset($memory_seen[$key]) || cacti_exporter_nonnegative($sample['value']) === 'U' ? 'U' : (cacti_exporter_integer_string($sample['value']) ?? 'U');
				$memory_seen[$key] = true;
			}
		}
	}

	if ($cpu) {
		$row['cpu_count'] = (string) count($cpu);

		// Average the counters: a sum would gain a CPU's whole history when that
		// CPU comes back online. One CPU cannot gain more than one second per
		// second, so the data source maximum then rejects any such jump.
		foreach (['idle', 'user', 'system'] as $mode) {
			$total = 0.0;

			foreach ($cpu as $states) {
				if (!isset($states[$mode]) || $states[$mode] === 'U') {
					$total = NAN;

					break;
				}
				$total += (float) $states[$mode];
			}
			$serialized          = is_finite($total) ? json_encode($total / count($cpu)) : false;
			$row['cpu_' . $mode] = is_string($serialized) ? $serialized : 'U';
		}
	}

	if (!$cpu && $row['memory_total'] === 'U' && $row['memory_available'] === 'U') {
		return [];
	}
	$index = hash('sha256', 'node_host');
	$row += ['index' => $index, 'name' => 'Host resources', 'identity' => 'host'];

	return [$index => $row];
}
