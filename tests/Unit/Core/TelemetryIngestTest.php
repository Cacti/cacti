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

declare(strict_types = 1);

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/lib/telemetry_ingest.php';

/**
 * Run $callback with cacti_log() writing to a temporary file and return what it logged.
 */
function telemetry_test_capture_log(callable $callback) : string {
	global $config;

	$logfile = tempnam(sys_get_temp_dir(), 'telemetry-log-');
	$options = $config[OPTIONS_CLI] ?? null;

	$config[OPTIONS_CLI]['path_cactilog']          = $logfile;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;

	try {
		$callback();

		return (string) file_get_contents($logfile);
	} finally {
		$config[OPTIONS_CLI] = $options;
		unlink($logfile);
	}
}

function telemetry_test_poller_output() : FakeMySQLPDO {
	$conn = new FakeMySQLPDO();
	$conn->exec('CREATE TABLE poller_output (
		local_data_id INTEGER NOT NULL,
		rrd_name TEXT NOT NULL,
		time TEXT NOT NULL,
		output TEXT NOT NULL,
		PRIMARY KEY (local_data_id, rrd_name, time)
	)');

	return $conn;
}

test('telemetry_parse_openmetrics and telemetry_select_metric extract labeled values and return U on NaN', function () : void {
	$exposition = <<<'TXT'
# HELP http_requests_total Total HTTP requests
# TYPE http_requests_total counter
http_requests_total{method="GET",code="200"} 1027 1734640000
http_requests_total{method="POST",code="500"} 3
node_temp_celsius{sensor="core\"0"} NaN
# EOF
TXT;

	$samples = [...telemetry_parse_openmetrics($exposition)];
	expect($samples)->toHaveCount(3);
	expect(telemetry_select_metric($samples, 'http_requests_total', ['method' => 'GET', 'code' => '200']))->toBe('1027')
		->and(telemetry_select_metric($samples, 'http_requests_total', ['method' => 'POST']))->toBe('3')
		->and(telemetry_select_metric($samples, 'node_temp_celsius', ['sensor' => 'core"0']))->toBe('U')
		->and(telemetry_select_metric($samples, 'missing_metric'))->toBe('U');
});

test('label values may hold braces, commas and escapes, and only backslash, quote and newline are unescaped', function () : void {
	$exposition = <<<'TXT'
http_path_total{path="/a}b,c",method="GET"} 7
quoted_total{v="say \"hi\"\\ok\nnext",raw="a\tb"} 2
trailing_comma_total{a="1",} 3
TXT;

	$samples = [...telemetry_parse_openmetrics($exposition)];

	expect($samples)->toHaveCount(3)
		->and($samples[0]['labels'])->toBe(['path' => '/a}b,c', 'method' => 'GET'])
		->and($samples[0]['value'])->toBe('7')
		->and($samples[1]['labels'])->toBe(['v' => "say \"hi\"\\ok\nnext", 'raw' => 'a\tb'])
		->and($samples[2]['labels'])->toBe(['a' => '1']);
});

test('a sample with an exemplar keeps its value and timestamp', function () : void {
	$exposition = <<<'TXT'
rpc_seconds_bucket{le="0.5"} 17 # {trace_id="KOO5S4vxi0o"} 0.67
rpc_seconds_count 23 1520879607.789 # {trace_id="x"} 1.0
TXT;

	$samples = [...telemetry_parse_openmetrics($exposition)];

	expect($samples)->toHaveCount(2)
		->and($samples[0])->toBe(['name' => 'rpc_seconds_bucket', 'labels' => ['le' => '0.5'], 'value' => '17', 'timestamp' => null])
		->and($samples[1])->toBe(['name' => 'rpc_seconds_count', 'labels' => [], 'value' => '23', 'timestamp' => '1520879607.789']);
});

test('malformed label sets are skipped', function (string $line) : void {
	expect([...telemetry_parse_openmetrics($line)])->toBe([]);
})->with([
	'unterminated value'  => ['m{a="1} 5'],
	'missing quote'       => ['m{a=1} 5'],
	'missing close'       => ['m{a="1" 5'],
	'no value'            => ['m{a="1"}'],
	'no separator'        => ['m{a="1"}5'],
	'bad timestamp'       => ['m 1 abc'],
	'space before labels' => ['m {a="1"} 1'],
]);

test('more than one matching series is ambiguous and logged', function () : void {
	$samples = [...telemetry_parse_openmetrics("up{job=\"a\"} 1\nup{job=\"b\"} 0\n")];
	$result  = null;

	$logged = telemetry_test_capture_log(function () use ($samples, &$result) : void {
		$result = telemetry_select_metric($samples, 'up');
	});

	expect($result)->toBe('U')
		->and($logged)->toContain("OpenMetrics metric 'up' matches 2 series")
		->and(telemetry_select_metric($samples, 'up', ['job' => 'b']))->toBe('0');
});

test('lines may end in LF, CRLF or CR and the last line needs no ending', function () : void {
	$samples = [...telemetry_parse_openmetrics("a 1\nb 2\r\nc 3\rd 4")];

	expect(array_column($samples, 'value', 'name'))->toBe(['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4']);
});

test('parsing the largest accepted response does not hold it all in memory', function (string $line) : void {
	$body    = str_repeat($line, intdiv(TELEMETRY_OPENMETRICS_MAX_BYTES, strlen($line)) - 2) . "\ngood 5\n";
	$fetcher = static fn () : array => ['success' => true, 'status' => 200, 'body' => $body, 'error' => ''];

	memory_reset_peak_usage();
	$before = memory_get_usage();

	expect(strlen($body))->toBeLessThanOrEqual(TELEMETRY_OPENMETRICS_MAX_BYTES)
		->and(telemetry_scrape_openmetrics('https://exporter.example/metrics', 'good', [], [], $fetcher))->toBe('5')
		->and(memory_get_peak_usage() - $before)->toBeLessThan(64 * 1024 * 1024);
})->with([
	'many samples'    => ["a 1\n"],
	'one long line'   => ['a 1 '],
	'matching series' => ["bad{a=\"1\"} 1\n"],
]);

test('the scrape goes through cacti_http with a body cap and the caller\'s private origins', function () : void {
	$calls   = [];
	$fetcher = function (string $method, string $url, array $options) use (&$calls) : array {
		$calls[] = [$method, $url, $options];

		return ['success' => true, 'status' => 200, 'body' => "up{job=\"spine\"} 1\n", 'error' => ''];
	};

	$val = telemetry_scrape_openmetrics('http://127.0.0.1:9100/metrics', 'up', ['job' => 'spine'],
		['private_network_origins' => ['http://127.0.0.1:9100'], 'timeout' => 90], $fetcher);

	expect($val)->toBe('1')
		->and($calls)->toBe([['GET', 'http://127.0.0.1:9100/metrics', [
			'timeout'                 => 30,
			'max_bytes'               => TELEMETRY_OPENMETRICS_MAX_BYTES,
			'private_network_origins' => ['http://127.0.0.1:9100'],
		]]])
		->and(TELEMETRY_OPENMETRICS_MAX_BYTES)->toBe(8 * 1024 * 1024);
});

test('refused and failed scrapes return U and are logged', function (string $url, string $error) : void {
	$result = null;

	$logged = telemetry_test_capture_log(function () use ($url, &$result) : void {
		$result = telemetry_scrape_openmetrics($url, 'up');
	});

	expect($result)->toBe('U')
		->and($logged)->toContain('OpenMetrics scrape failed')
		->and($logged)->toContain($error);
})->with([
	'unsupported scheme' => ['ftp://93.184.216.34/metrics', 'Unsupported URL scheme'],
	'loopback'           => ['http://127.0.0.1:9100/metrics', 'Target host resolves to a disallowed address'],
	'private network'    => ['http://10.0.0.1/metrics', 'Target host resolves to a disallowed address'],
]);

test('a body over the cap is not parsed', function () : void {
	$result = null;
	$body   = "up 1\n" . str_repeat('#', TELEMETRY_OPENMETRICS_MAX_BYTES);

	$logged = telemetry_test_capture_log(function () use ($body, &$result) : void {
		$result = telemetry_scrape_openmetrics('https://metrics.example.test/metrics', 'up', [], [],
			fn () : array => ['success' => true, 'status' => 200, 'body' => $body, 'error' => '']);
	});

	expect($result)->toBe('U')
		->and($logged)->toContain('Response exceeds ' . TELEMETRY_OPENMETRICS_MAX_BYTES . ' bytes');
});

test('telemetry_ingest_samples writes valid rows as UTC epochs and skips invalid rows one by one', function () : void {
	$conn = telemetry_test_poller_output();

	$count = telemetry_ingest_samples([
		['local_data_id' => 101, 'rrd_name' => 'traffic_in', 'time' => 1766152800, 'output' => '12345'],
		['local_data_id' => 0, 'rrd_name' => 'bad', 'time' => 1766152800, 'output' => '0'],
		['local_data_id' => 103, 'rrd_name' => str_repeat('r', 20), 'time' => 1766152800, 'output' => '1'],
		['local_data_id' => 104, 'rrd_name' => 'long', 'time' => 1766152800, 'output' => str_repeat('9', 513)],
		['local_data_id' => 105, 'rrd_name' => 'date', 'time' => '2026-12-19 14:00:00', 'output' => '1'],
		['local_data_id' => 106, 'rrd_name' => 'zero', 'time' => 0, 'output' => '1'],
		['local_data_id' => 108, 'rrd_name' => 'late', 'time' => 2147483648, 'output' => '1'],
		['local_data_id' => 4294967296, 'rrd_name' => 'big', 'time' => 1766152800, 'output' => '1'],
		['local_data_id' => 107, 'rrd_name' => 'missing'],
		['local_data_id' => 102, 'rrd_name' => str_repeat('c', 19), 'time' => '1766152800', 'output' => '42.5'],
	], $conn);

	expect($count)->toBe(2);

	$rows = db_fetch_assoc('SELECT local_data_id, rrd_name, time, output FROM poller_output ORDER BY local_data_id ASC', false, $conn);

	expect($rows)->toBe([
		['local_data_id' => 101, 'rrd_name' => 'traffic_in', 'time' => '2025-12-19 14:00:00', 'output' => '12345'],
		['local_data_id' => 102, 'rrd_name' => str_repeat('c', 19), 'time' => '2025-12-19 14:00:00', 'output' => '42.5'],
	]);
});

test('telemetry_ingest_samples writes more than one batch', function () : void {
	$conn    = telemetry_test_poller_output();
	$samples = [];

	for ($i = 1; $i <= 450; $i++) {
		$samples[] = ['local_data_id' => $i, 'rrd_name' => 'ds', 'time' => 1766152800, 'output' => (string) $i];
	}

	expect(telemetry_ingest_samples($samples, $conn))->toBe(450)
		->and((int) db_fetch_cell('SELECT COUNT(*) FROM poller_output', '', false, $conn))->toBe(450);
});
