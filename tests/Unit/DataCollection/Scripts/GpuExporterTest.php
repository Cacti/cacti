<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

require_once dirname(__DIR__, 4) . '/lib/gpu_exporter.php';

function gpu_exporter_sample(string $metric, string $value, string $labels = 'UUID="GPU-a",Hostname="node-a",modelName="NVIDIA H100"'): string {
	return $metric . '{' . $labels . '} ' . $value . "\n";
}

test('GPU discovery keeps stable UUID identity across device-number changes', function () {
	$one = gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '0', 'UUID="GPU-a",Hostname="node-a",gpu="0",modelName="NVIDIA H100"'), 'nvidia');
	$two = gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '19', 'UUID="GPU-a",Hostname="node-a",gpu="7",modelName="NVIDIA H100"'), 'nvidia');
	expect(count($one))->toBe(1);
	expect(array_keys($one))->toBe(array_keys($two));
	expect(array_values($one)[0]['utilization'])->toBe('0');
	expect(array_values($two)[0]['utilization'])->toBe('19');
});

test('GPU parser preserves large counters and does not derive existing PCIe rates', function () {
	$text = gpu_exporter_sample('DCGM_FI_DEV_ECC_SBE_AGG_TOTAL', '9007199254740993') . gpu_exporter_sample('DCGM_FI_PROF_PCIE_TX_BYTES', '12500000000');
	$row  = array_values(gpu_exporter_parse($text, 'nvidia'))[0];
	expect($row['ecc_corrected'])->toBe('9007199254740993');
	$edge = array_values(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_ECC_SBE_AGG_TOTAL', '9223372036854775791'), 'nvidia'))[0];
	expect($edge['ecc_corrected'])->toBe('9223372036854775791');
	expect($row['pcie_tx'])->toBe('12500000000');
	expect($row['memory_used'])->toBe('U');
});

test('GPU missing nonfinite and vendor sentinel readings stay unknown', function () {
	foreach (['NaN', '+Inf', '-Inf', '9223372036854775794', '140737488355330', '-1', '101'] as $value) {
		$row = array_values(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', $value), 'nvidia'))[0];
		expect($row['utilization'])->toBe('U');
	}
	expect(gpu_exporter_parse('', 'nvidia'))->toBe([]);
});

test('GPU parser rejects identity-free duplicated and ambiguous partition samples', function () {
	expect(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '3', 'gpu="0",Hostname="node-a"'), 'nvidia'))->toBe([]);
	expect(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '3', 'UUID="GPU-a",Hostname="node-a",GPU_I_ID="0"'), 'nvidia'))->toBe([]);
	$row = array_values(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '3') . gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '4'), 'nvidia'))[0];
	expect($row['utilization'])->toBe('U');
});

test('GPU AMD exporter is deferred rather than accepting indistinguishable unavailable zeros', function () {
	expect(gpu_exporter_parse(gpu_exporter_sample('gpu_gfx_activity', '0', 'serial_number="SN123",hostname="amd-a"'), 'amd'))->toBe([]);
	expect(gpu_exporter_profiles())->not->toHaveKey('amd');
});

test('GPU text parser handles escaped labels and fails closed on malformed supported samples', function () {
	$text = gpu_exporter_sample('DCGM_FI_DEV_GPU_TEMP', '35', 'UUID="GPU-a",Hostname="node-a",modelName="GPU \"quoted\""');
	$row  = array_values(gpu_exporter_parse($text, 'nvidia'))[0];
	expect($row['name'])->toBe('GPU "quoted"');

	foreach (['DCGM_FI_DEV_GPU_UTIL{UUID="GPU-a",UUID="GPU-b"} 2\n', 'DCGM_FI_DEV_GPU_UTIL{UUID="GPU-a"} broken\n'] as $bad) {
		expect(gpu_exporter_parse($bad, 'nvidia'))->toBe([]);
	}
});

test('GPU parser bounds response size line length and entity cardinality', function () {
	expect(gpu_exporter_parse(str_repeat('x', 4194305), 'nvidia'))->toBe([]);
	expect(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '3', 'UUID="GPU-a",Hostname="node-a",modelName="' . str_repeat('a', 17000) . '"'), 'nvidia'))->toBe([]);
	$text = '';

	for ($n = 0; $n < 257; $n++) {
		$text .= gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '0', 'UUID="GPU-' . $n . '",Hostname="node-a"');
	}
	expect(gpu_exporter_parse($text, 'nvidia'))->toBe([]);
});

test('GPU endpoint configuration rejects redirects credentials and implicit cleartext', function () {
	expect(cacti_exporter_validate_config(['url' => 'https://node-a:9400/metrics']))->toBeTrue();
	expect(cacti_exporter_validate_config(['url' => 'http://127.0.0.1:9400/metrics', 'allow_http' => true]))->toBeTrue();

	foreach (['http://node-a/metrics', 'file:///etc/passwd', 'https://user:pass@node-a/metrics', 'https://node-a/metrics?token=secret', "https://node-a/metrics\r\nX: bad"] as $url) {
		expect(cacti_exporter_validate_config(['url' => $url]))->toBeFalse();
	}
	expect(cacti_exporter_validate_config(['url' => 'http://node-a/metrics', 'allow_http' => true, 'bearer_env' => 'TOKEN']))->toBeFalse();
});

test('GPU snapshots share bounded work refresh configuration and discard failed renewals', function () {
	$calls       = 0;
	$configCalls = 0;
	$config      = static function () use (&$configCalls): array {
		$configCalls++;

		return ['url' => 'https://node-a/metrics'];
	};
	$fetch = static function () use (&$calls): ?string {
		$calls++;

		return $calls === 1 ? gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '0') : null;
	};
	$cache = new CactiGpuExporterSnapshots($config, $fetch);
	$first = $cache->read(1, 'nvidia', 0.0);

	for ($n = 0; $n < 200; $n++) {
		expect($cache->read(1, 'nvidia', 4.0))->toBe($first);
	}
	expect($calls)->toBe(1);
	expect($configCalls)->toBe(1);
	expect($cache->read(1, 'nvidia', 5.0))->toBe([]);
	expect($cache->read(1, 'nvidia', 6.0))->toBe([]);
	expect($calls)->toBe(2);
	expect($configCalls)->toBe(2);
});

test('GPU conflicting UUID ownership is not merged into a single component', function () {
	$text = gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '3', 'UUID="GPU-a",Hostname="node-a",gpu="0"') . gpu_exporter_sample('DCGM_FI_DEV_GPU_TEMP', '40', 'UUID="GPU-a",Hostname="node-a",gpu="1"');
	expect(gpu_exporter_parse($text, 'nvidia'))->toBe([]);
});

test('GPU script-server query exposes stable metadata and unknown values without extra reads for invalid requests', function () {
	$called_by_script_server = true;
	require_once dirname(__DIR__, 4) . '/scripts/ss_gpu_exporter.php';
	$rows   = gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '0'), 'nvidia');
	$index  = array_key_first($rows);
	$calls  = 0;
	$reader = static function () use (&$calls, $rows): array {
		$calls++;

		return $rows;
	};
	expect(ss_gpu_exporter(1, 'nvidia', 'get', 'utilization', $index, $reader))->toBe('0');
	expect(ss_gpu_exporter(1, 'nvidia', 'get', 'memory_used', $index, $reader))->toBe('U');
	expect(ss_gpu_exporter(1, 'nvidia', 'num_indexes', '', '', $reader))->toBe(1);
	ob_start();
	ss_gpu_exporter(1, 'nvidia', 'index', '', '', $reader);
	expect(ob_get_clean())->toBe($index . "\n");
	ob_start();
	ss_gpu_exporter(1, 'nvidia', 'query', 'uuid', '', $reader);
	expect(ob_get_clean())->toBe($index . "!GPU-a\n");
	expect($calls)->toBe(5);
	expect(ss_gpu_exporter(1, 'nvidia', 'get', 'bad', $index, $reader))->toBe('U');
	expect(ss_gpu_exporter(1, 'nvidia', 'get', 'utilization', '0', $reader))->toBe('U');
	expect(ss_gpu_exporter(1, 'amd', 'get', 'utilization', $index, $reader))->toBe('U');
	expect($calls)->toBe(5);
});

test('GPU explicit timestamps cannot make old readings look current', function () {
	$text = rtrim(gpu_exporter_sample('DCGM_FI_DEV_GPU_UTIL', '30')) . " 1395066363000\n";
	expect(gpu_exporter_parse($text, 'nvidia'))->toBe([]);
});

test('GPU scalar sentinel handling follows field types instead of discarding legitimate integer counts', function () {
	foreach (['2147483632', '140737488355330'] as $value) {
		$row = array_values(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_ECC_SBE_AGG_TOTAL', $value), 'nvidia'))[0];
		expect($row['ecc_corrected'])->toBe($value);
	}
	$row = array_values(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_POWER_USAGE', '140737488355330'), 'nvidia'))[0];
	expect($row['power'])->toBe('U');
});

test('GPU endpoint lookup rejects settings for another collector and malformed persisted settings', function () {
	$lookup = static fn (): array => ['poller_id' => '2', 'value' => '{"url":"https://node-a/metrics"}'];
	expect(gpu_exporter_configuration(1, 'nvidia', 1, $lookup))->toBeNull();
	expect(gpu_exporter_configuration(1, 'nvidia', 2, $lookup))->toBe(['url' => 'https://node-a/metrics']);

	foreach (['', 'null', '[]', '{"url":"http://node-a/metrics"}'] as $value) {
		expect(gpu_exporter_configuration(1, 'nvidia', 2, static fn (): array => ['poller_id' => '2', 'value' => $value]))->toBeNull();
	}
});

test('GPU snapshot cache bounds endpoint cardinality and caches empty successful responses', function () {
	$calls = 0;
	$cache = new CactiGpuExporterSnapshots(static fn (): array => ['url' => 'https://node-a/metrics'], static function () use (&$calls): string {
		$calls++;

		return '';
	});

	for ($id = 1; $id <= 9; $id++) {
		expect($cache->read($id, 'nvidia', 0.0))->toBe([]);
	}
	expect($cache->read(9, 'nvidia', 1.0))->toBe([]);
	expect($calls)->toBe(9);
	expect($cache->read(1, 'nvidia', 1.0))->toBe([]);
	expect($calls)->toBe(10);
});

test('GPU INT64 scalar validation rejects fractions without rounding near double precision boundaries', function () {
	foreach (['1.5', '9007199254740993.5', '9.0071992547409935e15'] as $value) {
		$row = array_values(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_ECC_SBE_AGG_TOTAL', $value), 'nvidia'))[0];
		expect($row['ecc_corrected'])->toBe('U');
	}

	foreach (['1e3' => '1000', '1.5e1' => '15', '9007199254740993' => '9007199254740993', '9.007199254740993e15' => '9007199254740993', '9.223372036854775791e18' => '9223372036854775791'] as $value => $canonical) {
		$row = array_values(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_ECC_SBE_AGG_TOTAL', (string) $value), 'nvidia'))[0];
		expect($row['ecc_corrected'])->toBe($canonical);
	}
});

test('GPU endpoint lookup uses the existing collector-local settings namespace', function () {
	$key    = null;
	$config = gpu_exporter_configuration(42, 'nvidia', 2, static function (string $name) use (&$key): array {
		$key = $name;

		return ['poller_id' => 2, 'value' => '{"url":"https://remote-node.example/metrics"}'];
	});
	expect($config)->toBe(['url' => 'https://remote-node.example/metrics']);
	expect($key)->toBe('path_gpu_exporter_42_nvidia');
});

test('GPU fractional readings in scientific notation become plain decimals', function () {
	foreach (['7e-05' => '0.00007', '6.5e+02' => '650', '301.25' => '301.25'] as $sample => $expected) {
		$row = array_values(gpu_exporter_parse(gpu_exporter_sample('DCGM_FI_DEV_POWER_USAGE', (string) $sample), 'nvidia'))[0];
		expect($row['power'], (string) $sample)->toBe($expected);
	}
});
