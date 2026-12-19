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

test('telemetry_parse_openmetrics and telemetry_select_metric extract labeled values and return U on NaN', function () : void {
	$exposition = <<<'TXT'
# HELP http_requests_total Total HTTP requests
# TYPE http_requests_total counter
http_requests_total{method="GET",code="200"} 1027 1734640000
http_requests_total{method="POST",code="500"} 3
node_temp_celsius{sensor="core\"0"} NaN
# EOF
TXT;

	$samples = telemetry_parse_openmetrics($exposition);
	expect($samples)->toHaveCount(3);
	expect(telemetry_select_metric($samples, 'http_requests_total', ['method' => 'GET', 'code' => '200']))->toBe('1027')
		->and(telemetry_select_metric($samples, 'http_requests_total', ['method' => 'POST']))->toBe('3')
		->and(telemetry_select_metric($samples, 'node_temp_celsius', ['sensor' => 'core"0']))->toBe('U')
		->and(telemetry_select_metric($samples, 'missing_metric'))->toBe('U');
});

test('telemetry_scrape_openmetrics enforces SSRF guards and scrapes valid responses', function () : void {
	expect(fn () => telemetry_scrape_openmetrics('ftp://93.184.216.34/metrics', 'up'))
		->toThrow(InvalidArgumentException::class, 'Invalid OpenMetrics')
		->and(fn () => telemetry_scrape_openmetrics('http://127.0.0.1:9100/metrics', 'up'))
		->toThrow(InvalidArgumentException::class, 'private or reserved');

	$val = telemetry_scrape_openmetrics(
		'http://127.0.0.1:9100/metrics',
		'up',
		['job' => 'spine'],
		['allow_private' => true],
		fn () : string => "up{job=\"spine\"} 1\n"
	);
	expect($val)->toBe('1');
});

test('telemetry_ingest_samples writes normalized batches to poller_output', function () : void {
	$conn = new FakeMySQLPDO();
	$conn->exec('CREATE TABLE poller_output (
		local_data_id INTEGER NOT NULL,
		rrd_name TEXT NOT NULL,
		time TEXT NOT NULL,
		output TEXT NOT NULL,
		PRIMARY KEY (local_data_id, rrd_name, time)
	)');

	$count = telemetry_ingest_samples([
		['local_data_id' => 101, 'rrd_name' => 'traffic_in', 'time' => '2026-12-19 14:00:00', 'output' => '12345'],
		['local_data_id' => 0, 'rrd_name' => 'bad', 'time' => '2026-12-19 14:00:00', 'output' => '0'],
		['local_data_id' => 102, 'rrd_name' => 'cpu', 'time' => '2026-12-19 14:00:00', 'output' => '42.5'],
	], $conn);

	expect($count)->toBe(2);
	$rows = db_fetch_assoc('SELECT local_data_id, rrd_name, output FROM poller_output ORDER BY local_data_id ASC', false, $conn);
	expect($rows)->toHaveCount(2)
		->and((int) $rows[0]['local_data_id'])->toBe(101)
		->and($rows[1]['output'])->toBe('42.5');
});
