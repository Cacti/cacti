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

/** The largest OpenMetrics response, in bytes, that a scrape reads and parses. */
const TELEMETRY_OPENMETRICS_MAX_BYTES = 8388608;

/** The longest data source name that poller_output.rrd_name holds. */
const TELEMETRY_RRD_NAME_MAX_LENGTH = 19;

/** The longest value that the shipped poller_output.output column holds. */
const TELEMETRY_OUTPUT_MAX_LENGTH = 512;

/**
 * Parse Prometheus / OpenMetrics text exposition into normalized samples.
 *
 * A line that does not parse is skipped. An exemplar after the value or
 * timestamp is ignored. The samples are produced one at a time: an array of
 * every sample in the largest accepted response takes about 1 GB.
 *
 * @return Generator<int, array{name: string, labels: array<string, string>, value: string, timestamp: ?string}>
 */
function telemetry_parse_openmetrics(string $body) : Generator {
	$length = strlen($body);

	// a CRLF ending gives an empty line, which is skipped
	for ($pos = 0; $pos < $length; $pos += $end + 1) {
		$end  = strcspn($body, "\r\n", $pos);
		$line = trim(substr($body, $pos, $end));

		if ($line === '' || str_starts_with($line, '#')) {
			continue;
		}

		$sample = telemetry_parse_openmetrics_line($line);

		if ($sample !== null) {
			yield $sample;
		}
	}
}

/**
 * Parse one sample line, or return null when it is malformed.
 *
 * @return ?array{name: string, labels: array<string, string>, value: string, timestamp: ?string}
 */
function telemetry_parse_openmetrics_line(string $line) : ?array {
	if (preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*/', $line, $m) !== 1) {
		return null;
	}

	$name   = $m[0];
	$pos    = strlen($name);
	$labels = [];

	if (($line[$pos] ?? '') === '{') {
		$labels = telemetry_parse_openmetrics_labels($line, $pos);

		if ($labels === null) {
			return null;
		}
	}

	// the value must be separated from the name or the label set
	if (!in_array($line[$pos] ?? '', [' ', "\t"], true)) {
		return null;
	}

	// only the value and the timestamp are used, so the rest stays in one piece
	$tokens = preg_split('/[ \t]+/', trim(substr($line, $pos)), 3) ?: [];
	$value  = $tokens[0] ?? '';

	// a value that starts with '{' is a label set after a space, which is malformed
	if ($value === '' || $value[0] === '#' || $value[0] === '{') {
		return null;
	}

	$timestamp = $tokens[1] ?? null;

	if ($timestamp === '#') {
		$timestamp = null;
	} elseif ($timestamp !== null && !is_numeric($timestamp)) {
		return null;
	}

	return [
		'name'      => $name,
		'labels'    => $labels,
		'value'     => $value,
		'timestamp' => $timestamp,
	];
}

/**
 * Read the label set that starts at $pos, which holds '{', and move $pos past
 * its closing brace. Only \\, \" and \n are unescaped in a value; any other
 * backslash is kept as written.
 *
 * @return ?array<string, string> null when the label set is malformed
 */
function telemetry_parse_openmetrics_labels(string $line, int &$pos) : ?array {
	$labels = [];
	$length = strlen($line);
	$pos++;

	while (true) {
		$pos += strspn($line, " \t", $pos);

		if (($line[$pos] ?? '') === '}') {
			$pos++;

			return $labels;
		}

		if (preg_match('/[a-zA-Z_][a-zA-Z0-9_]*/A', $line, $m, 0, $pos) !== 1) {
			return null;
		}

		$key  = $m[0];
		$pos += strlen($key);
		$pos += strspn($line, " \t", $pos);

		if (($line[$pos] ?? '') !== '=') {
			return null;
		}

		$pos++;
		$pos += strspn($line, " \t", $pos);

		if (($line[$pos] ?? '') !== '"') {
			return null;
		}

		$pos++;
		$value  = '';
		$closed = false;

		while ($pos < $length) {
			$char = $line[$pos];

			if ($char === '"') {
				$closed = true;
				$pos++;

				break;
			}

			if ($char === '\\' && $pos + 1 < $length) {
				$next   = $line[$pos + 1];
				$value .= match ($next) {
					'\\'    => '\\',
					'"'     => '"',
					'n'     => "\n",
					default => '\\' . $next,
				};
				$pos += 2;

				continue;
			}

			$value .= $char;
			$pos++;
		}

		if (!$closed) {
			return null;
		}

		$labels[$key] = $value;
		$pos += strspn($line, " \t", $pos);

		if (($line[$pos] ?? '') === ',') {
			$pos++;
		} elseif (($line[$pos] ?? '') !== '}') {
			return null;
		}
	}
}

/**
 * Select a metric value from parsed OpenMetrics samples.
 *
 * Returns 'U' when no series matches, when the value is not numeric, and when
 * more than one series matches, which is logged because the label match is
 * then too loose to pick one.
 *
 * @param iterable<array{name: string, labels: array<string, string>, value: string, timestamp: ?string}> $samples
 * @param array<string, string>                                                                           $labelMatch
 */
function telemetry_select_metric(iterable $samples, string $metricName, array $labelMatch = []) : string {
	$matches = 0;
	$value   = '';

	foreach ($samples as $sample) {
		if ($sample['name'] !== $metricName) {
			continue;
		}

		foreach ($labelMatch as $key => $expected) {
			if (($sample['labels'][$key] ?? null) !== $expected) {
				continue 2;
			}
		}

		$matches++;
		$value = $sample['value'];
	}

	if ($matches > 1) {
		cacti_log(sprintf("WARNING: OpenMetrics metric '%s' matches %d series; add labels to select one", $metricName, $matches), false, 'POLLER');

		return 'U';
	}

	return is_numeric($value) ? $value : 'U';
}

/**
 * Scrape an OpenMetrics /metrics endpoint and return the selected metric value (or 'U').
 *
 * The request goes through cacti_http(), so it gets the same address checks,
 * address pinning and redirect refusal as every other outbound request. A
 * failed request, or a response over TELEMETRY_OPENMETRICS_MAX_BYTES, is
 * logged and returns 'U'.
 *
 * @param array<string, string> $labelMatch
 * @param array<string, mixed>  $options    'timeout' (seconds, 1 to 30, default 5) and
 *                                          'private_network_origins' (passed to cacti_http())
 * @param ?callable             $fetcher    replaces cacti_http() in tests
 */
function telemetry_scrape_openmetrics(string $url, string $metricName, array $labelMatch = [],
	array $options = [], ?callable $fetcher = null) : string {
	$fetcher ??= 'cacti_http';

	$response = $fetcher('GET', trim($url), [
		'timeout'                 => max(1, min(30, (int) ($options['timeout'] ?? 5))),
		'max_bytes'               => TELEMETRY_OPENMETRICS_MAX_BYTES,
		'private_network_origins' => array_values((array) ($options['private_network_origins'] ?? [])),
	]);

	$body  = (string) ($response['body'] ?? '');
	$error = (string) ($response['error'] ?? '');

	// cacti_http() stops reading at max_bytes; this covers a fetcher that does not
	if (strlen($body) > TELEMETRY_OPENMETRICS_MAX_BYTES) {
		$error = 'Response exceeds ' . TELEMETRY_OPENMETRICS_MAX_BYTES . ' bytes';
	} elseif (empty($response['success']) && $error === '') {
		$error = 'HTTP ' . (int) ($response['status'] ?? 0);
	}

	if ($error !== '') {
		cacti_log(sprintf("WARNING: OpenMetrics scrape failed for '%s': %s", cacti_http_origin($url) ?: 'invalid URL', $error), false, 'POLLER');

		return 'U';
	}

	if (trim($body) === '') {
		return 'U';
	}

	return telemetry_select_metric(telemetry_parse_openmetrics($body), $metricName, $labelMatch);
}

/**
 * Write telemetry samples to poller_output.
 *
 * Nothing in Cacti calls this yet. Each sample needs a positive local_data_id,
 * an rrd_name of at most 19 characters, a non-empty output of at most 512
 * characters and a time as a positive Unix timestamp no later than 2038-01-19,
 * the end of the TIMESTAMP column. A sample that does not qualify is skipped on
 * its own. The time is written with FROM_UNIXTIME(), so the time zone of the
 * database session does not shift it, except within the repeated hour when a
 * session zone with daylight saving time falls back.
 *
 * @param list<array<string, mixed>> $samples each with local_data_id, rrd_name, time and output
 *
 * @return int the number of samples written
 */
function telemetry_ingest_samples(array $samples, mixed $dbConn = false) : int {
	$rows = [];

	foreach ($samples as $sample) {
		// the ranges of the unsigned INT and TIMESTAMP columns, so one bad row cannot fail its batch
		$localDataId = filter_var($sample['local_data_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
		$time        = filter_var($sample['time'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
		$rrdName     = is_string($sample['rrd_name'] ?? null) ? trim($sample['rrd_name']) : '';
		$output      = is_scalar($sample['output'] ?? null) ? trim((string) $sample['output']) : '';

		if ($localDataId === false || $time === false) {
			continue;
		}

		if ($rrdName === '' || strlen($rrdName) > TELEMETRY_RRD_NAME_MAX_LENGTH) {
			continue;
		}

		if ($output === '' || strlen($output) > TELEMETRY_OUTPUT_MAX_LENGTH) {
			continue;
		}

		$rows[] = [$localDataId, $rrdName, $time, $output];
	}

	$written = 0;

	foreach (array_chunk($rows, 200) as $chunk) {
		$sql = 'REPLACE INTO poller_output (local_data_id, rrd_name, time, output) VALUES '
			. implode(', ', array_fill(0, count($chunk), '(?, ?, FROM_UNIXTIME(?), ?)'));

		if (db_execute_prepared($sql, array_merge(...$chunk), true, $dbConn)) {
			$written += count($chunk);
		}
	}

	return $written;
}
