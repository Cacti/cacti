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

require_once dirname(__DIR__, 2) . '/lib/gpu_exporter.php';

$http  = getenv('CACTI_GPU_FIXTURE_HTTP');
$https = getenv('CACTI_GPU_FIXTURE_HTTPS');

if (!is_string($http) || !is_string($https) || !str_starts_with($http, 'http://127.0.0.1:') || !str_starts_with($https, 'https://127.0.0.1:')) {
	throw new RuntimeException('Disposable localhost fixture endpoints are required.');
}
$assertions = 0;
$assert     = static function (bool $condition, string $message) use (&$assertions): void {
	$assertions++;

	if (!$condition) {
		throw new RuntimeException($message);
	}
};
$started = hrtime(true);
$raw     = gpu_exporter_fetch(['url' => $http . '/metrics', 'allow_http' => true]);
$assert(is_string($raw), 'Explicit unauthenticated cleartext fixture must collect.');
$rows = gpu_exporter_parse($raw, 'nvidia');
$assert(count($rows) === 2, 'Both H100/A100 synthetic devices must be discovered.');
$assert(in_array('0', array_column($rows, 'utilization'), true), 'An idle GPU is a legitimate zero.');

foreach (['redirect', 'unauthorized', 'oversize', 'oversize-stream', 'short', 'gzip'] as $path) {
	$assert(gpu_exporter_fetch(['url' => $http . '/' . $path, 'allow_http' => true]) === null, 'Unsafe or incomplete response must be unknown: ' . $path);
}
$assert(gpu_exporter_fetch(['url' => $https . '/metrics']) === null, 'Untrusted TLS certificate must be rejected.');
$slow_started = hrtime(true);
$assert(gpu_exporter_fetch(['url' => $http . '/slow', 'allow_http' => true]) === null, 'A slowly streaming outage must not return a partial successful snapshot.');
$slow_seconds = (hrtime(true) - $slow_started) / 1000000000;
$assert($slow_seconds < 4.0, 'Streaming response must honor total deadline.');
$assert(gpu_exporter_fetch(['url' => $http . '/metrics']) === null, 'Implicit cleartext must be rejected.');
print json_encode(['assertions' => $assertions, 'elapsed_seconds' => (hrtime(true) - $started) / 1000000000, 'stream_timeout_seconds' => $slow_seconds], JSON_THROW_ON_ERROR) . PHP_EOL;
