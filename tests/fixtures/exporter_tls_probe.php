<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);
require_once dirname(__DIR__, 2) . '/lib/gpu_exporter.php';
$endpoint = getenv('CACTI_GPU_FIXTURE_HTTPS');

if (!is_string($endpoint) || !preg_match('/^https:\/\/127[.]0[.]0[.]1:[0-9]+$/D', $endpoint)) {
	throw new RuntimeException('Local TLS fixture required.');
}
$config     = ['url' => $endpoint . '/auth', 'bearer_env' => 'CACTI_GPU_FIXTURE_TOKEN'];
$assertions = 0;
$assert     = static function (bool $value) use (&$assertions): void {
	$assertions++;

	if (!$value) {
		throw new RuntimeException('TLS/authentication fixture failed.');
	}
};
$raw = gpu_exporter_fetch($config);
$assert(is_string($raw) && count(gpu_exporter_parse($raw, 'nvidia')) === 2);
putenv('CACTI_GPU_FIXTURE_TOKEN=fixture-wrong');
$assert(gpu_exporter_fetch($config) === null);
putenv('CACTI_GPU_FIXTURE_TOKEN');
$assert(gpu_exporter_fetch($config) === null);
putenv("CACTI_GPU_FIXTURE_TOKEN=fixture\r\nInjected: bad");
$assert(gpu_exporter_fetch($config) === null);
print json_encode(['tls_assertions' => $assertions], JSON_THROW_ON_ERROR) . PHP_EOL;
