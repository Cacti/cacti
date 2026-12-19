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
 */

/**
 * Parse Prometheus / OpenMetrics text exposition into normalized samples.
 *
 * @return list<array{name: string, labels: array<string, string>, value: string, timestamp: ?string}>
 */
function telemetry_parse_openmetrics(string $body) : array {
	$samples = [];

	foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $rawLine) {
		$line = trim($rawLine);

		if ($line === '' || str_starts_with($line, '#')) {
			continue;
		}

		if (preg_match('/^([a-zA-Z_:][a-zA-Z0-9_:]*)(?:\{([^}]*)\})?\s+(\S+)(?:\s+(\S+))?$/', $line, $m) !== 1) {
			continue;
		}

		$labels = [];

		if ($m[2] !== '') {
			if (preg_match_all('/([a-zA-Z_][a-zA-Z0-9_]*)\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/', $m[2], $lm, PREG_SET_ORDER)) {
				foreach ($lm as $pair) {
					$labels[$pair[1]] = stripcslashes($pair[2]);
				}
			}
		}

		$samples[] = [
			'name'      => $m[1],
			'labels'    => $labels,
			'value'     => $m[3],
			'timestamp' => isset($m[4]) && $m[4] !== '' ? $m[4] : null,
		];
	}

	return $samples;
}

/**
 * Select a metric value from parsed OpenMetrics samples, returning 'U' on missing or non-numeric values.
 *
 * @param list<array{name: string, labels: array<string, string>, value: string, timestamp: ?string}> $samples
 * @param array<string, string>                                                                       $labelMatch
 */
function telemetry_select_metric(array $samples, string $metricName, array $labelMatch = []) : string {
	foreach ($samples as $sample) {
		if ($sample['name'] !== $metricName) {
			continue;
		}

		$matched = true;

		foreach ($labelMatch as $key => $expected) {
			if (($sample['labels'][$key] ?? null) !== $expected) {
				$matched = false;

				break;
			}
		}

		if (!$matched) {
			continue;
		}

		$val = $sample['value'];

		if (!is_numeric($val)) {
			return 'U';
		}

		return $val;
	}

	return 'U';
}

/**
 * Scrape an OpenMetrics /metrics endpoint and return the selected metric value (or 'U').
 *
 * @param array<string, string> $labelMatch
 * @param array<string, mixed>  $options
 */
function telemetry_scrape_openmetrics(string $url, string $metricName, array $labelMatch = [],
	array $options = [], ?callable $fetcher = null) : string {
	$parts  = parse_url(trim($url));
	$scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
	$host   = is_array($parts) ? trim((string) ($parts['host'] ?? ''), '[]') : '';

	if ($parts === false || !in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
		throw new InvalidArgumentException('Invalid OpenMetrics target URL.');
	}

	$allowPrivate = (bool) ($options['allow_private'] ?? false);

	if (!$allowPrivate) {
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
				throw new InvalidArgumentException('OpenMetrics target URL must not target a private or reserved IP.');
			}
		} else {
			$resolved = gethostbynamel($host);

			if ($resolved === false || $resolved === []) {
				throw new RuntimeException(sprintf("Unable to resolve OpenMetrics host '%s'.", $host));
			}

			foreach ($resolved as $ip) {
				if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
					throw new InvalidArgumentException('OpenMetrics target URL resolved to a private or reserved IP.');
				}
			}
		}
	}

	$fetcher ??= static function (string $target, int $timeout) : string {
		if (!function_exists('curl_init')) {
			return '';
		}

		$ch = curl_init($target);

		if ($ch === false) {
			return '';
		}

		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => min($timeout, 5),
		]);

		$body   = curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

		return (is_string($body) && $status >= 200 && $status < 300) ? $body : '';
	};

	$body = (string) $fetcher($url, max(1, min(30, (int) ($options['timeout'] ?? 5))));

	if (trim($body) === '') {
		return 'U';
	}

	return telemetry_select_metric(telemetry_parse_openmetrics($body), $metricName, $labelMatch);
}

/**
 * Ingest normalized telemetry samples (e.g. from gNMI collector) into poller_output.
 *
 * @param list<array{local_data_id: int, rrd_name: string, time: string, output: string}> $samples
 */
function telemetry_ingest_samples(array $samples, mixed $dbConn = false) : int {
	$rows = [];

	foreach ($samples as $sample) {
		$localDataId = (int) $sample['local_data_id'];
		$rrdName     = trim($sample['rrd_name']);
		$time        = trim($sample['time']);
		$output      = trim($sample['output']);

		if ($localDataId <= 0 || $rrdName === '' || $time === '' || $output === '') {
			continue;
		}

		$rows[] = [$localDataId, $rrdName, $time, $output];
	}

	if ($rows === []) {
		return 0;
	}

	$ok = db_insert_batch(
		'poller_output',
		['local_data_id', 'rrd_name', 'time', 'output'],
		$rows,
		200,
		true,
		[],
		false,
		$dbConn
	);

	return $ok ? count($rows) : 0;
}
