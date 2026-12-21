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

/** @return array<string, array<string, mixed>> */
function gpu_exporter_profiles(): array {
	static $profiles = null;

	if ($profiles === null) {
		$raw      = file_get_contents(__DIR__ . '/../resource/telemetry/gpu_profiles.json');
		$decoded  = is_string($raw) ? json_decode($raw, true) : null;
		$profiles = is_array($decoded) ? $decoded : [];
	}

	return $profiles;
}

/** The GPU entry points retain their existing settings and provider contract. */
function gpu_exporter_validate_config(array $config): bool {
	return cacti_exporter_validate_config($config);
}

function gpu_exporter_fetch(array $config): ?string {
	return cacti_exporter_fetch($config);
}

function gpu_exporter_labels(string $text): ?array {
	return cacti_exporter_labels($text);
}

function gpu_exporter_configuration(int $host_id, string $profile, int $poller_id, ?callable $lookup = null): ?array {
	return isset(gpu_exporter_profiles()[$profile]) ? cacti_exporter_configuration($host_id, $profile, $poller_id, 'path_gpu_exporter_', $lookup) : null;
}

/** @return array<string, array<string, string>> */
function gpu_exporter_parse(string $text, string $profile): array {
	$definition = gpu_exporter_profiles()[$profile] ?? null;

	if (!is_array($definition) || strlen($text) > 4194304 || ($text !== '' && !str_ends_with($text, "\n"))) {
		return [];
	}
	$fields  = $definition['fields'];
	$metrics = [];

	foreach ($fields as $field => $fact) {
		$metrics[$fact['metric']] = $field;
	}
	$rows       = [];
	$seen       = [];
	$identities = [];
	$conflicts  = [];
	$samples    = cacti_exporter_samples($text, $metrics);

	if ($samples === null) {
		return [];
	}

	foreach ($samples as $sample) {
		if ($sample['timestamp'] !== null) {
			return [];
		}
		$labels = $sample['labels'];
		// GPU instance numbers can be reused after MIG reconfiguration. Only
		// physical UUIDs are admitted until a stable MIG identity is verified.
		$uuid = $labels['UUID'] ?? '';
		$host = $labels['Hostname'] ?? '';

		if (!preg_match('/^GPU-[a-zA-Z0-9-]{1,128}$/D', $uuid) || $host === '' || strlen($host) > 255 ||
			preg_match('/[\x00-\x1f\x7f]/', $host) || isset($labels['GPU_I_ID']) || isset($labels['GPU_CI_ID'])) {
			continue;
		}
		$index    = hash('sha256', $host . "\0" . $uuid);
		$identity = [$labels['gpu'] ?? '', $labels['modelName'] ?? ''];

		if (isset($identities[$index]) && $identities[$index] !== $identity) {
			$conflicts[$index] = true;
		}
		$identities[$index] = $identity;

		if (!isset($rows[$index])) {
			if (count($rows) >= 256) {
				return [];
			}
			$model                 = $labels['modelName'] ?? $uuid;
			$model                 = preg_replace('/[!\x00-\x1f\x7f]/', ' ', $model) ?? $uuid;
			$rows[$index]          = array_fill_keys(array_keys($fields), 'U');
			$rows[$index]['index'] = $index;
			$rows[$index]['name']  = preg_match('//u', $model) ? mb_strcut($model, 0, 255, 'UTF-8') : $uuid;
			$rows[$index]['uuid']  = $uuid;
		}
		$field = $metrics[$sample['metric']];

		if (isset($seen[$index][$field])) {
			// Workload-labelled duplicates must not be summed or selected at random.
			$rows[$index][$field] = 'U';

			continue;
		}
		$seen[$index][$field] = true;
		$value                = $sample['value'];

		if (!preg_match('/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $value) || !is_finite((float) $value)) {
			continue;
		}
		$number = (float) $value;

		// Select the sentinel convention from the actual DCGM scalar field type.
		$integer = $fields[$field]['native_type'] === 'int64';

		if ($integer) {
			$canonical = cacti_exporter_integer_string($value);

			if ($canonical === null) {
				continue;
			}
			$value = $canonical;
		}
		$digits = ltrim($value, '+0');
		$blank  = $integer
			? (!str_starts_with($value, '-') && (strlen($digits) > 19 || (strlen($digits) === 19 && strcmp($digits, '9223372036854775792') >= 0)))
			: $number >= 140737488355328.0;

		if ($blank || ($integer && !cacti_exporter_integer($value)) || $number < $fields[$field]['min'] ||
			($fields[$field]['max'] !== null && $number > $fields[$field]['max'])) {
			continue;
		}
		$rows[$index][$field] = $integer ? $value : cacti_exporter_decimal($value);
	}

	foreach (array_keys($conflicts) as $index) {
		unset($rows[$index]);
	}
	ksort($rows);

	return $rows;
}

/** Keep the NVIDIA cache behavior while sharing bounded transport with host collectors. */
final class CactiGpuExporterSnapshots extends CactiExporterSnapshots {
	public function __construct(callable $configuration, callable $fetch) {
		parent::__construct($configuration, $fetch, 'gpu_exporter_parse', 'gpu_exporter_profiles');
	}
}
