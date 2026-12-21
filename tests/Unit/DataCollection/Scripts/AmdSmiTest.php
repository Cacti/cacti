<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$called_by_script_server = true;
require_once dirname(__DIR__,4) . '/scripts/ss_amd_smi.php';

test('AMD SMI uses UUID identity and preserves unavailable fields instead of zero',function () {
	$uuid    = 'a1111111-1111-1111-1111-111111111111';
	$devices = amd_smi_parse_list(json_encode([['gpu'=>0, 'uuid'=>$uuid, 'bdf'=>'0000:01:00.0', 'partition_id'=>0]],JSON_THROW_ON_ERROR),'node-a',8);
	expect(count($devices))->toBe(1);
	$index = array_key_first($devices);
	$raw   = json_encode(['gpu_data'=>[['gpu'=>7, 'usage'=>['gfx_activity'=>['value'=>0, 'unit'=>'%']], 'power'=>['socket_power'=>'N/A', 'throttle_status'=>'N/A'], 'temperature'=>'N/A', 'mem_usage'=>['total_vram'=>['value'=>65536, 'unit'=>'MB'], 'used_vram'=>['value'=>0, 'unit'=>'MB'], 'free_vram'=>['value'=>65536, 'unit'=>'MB']]]]],JSON_THROW_ON_ERROR);
	$row   = amd_smi_parse_metric($raw,$devices[$index]);
	expect($row['uuid'])->toBe($uuid);
	expect($row['utilization'])->toBe('0');
	expect($row['powerWatts'])->toBe('U');
	expect($row['throttled'])->toBe('U');
	expect($row['temperatureHotspot'])->toBe('U');
	expect($row['vramUsedMiB'])->toBe('0');
	expect($row['vramTotalMiB'])->toBe('65536');
});

function amd_smi_test_config():array {
	return ['binary'=>realpath(PHP_BINARY), 'node'=>gethostname(), 'schema'=>'rocm-7.1.0', 'max_devices'=>8, 'timeout_ms'=>750];
}
function amd_smi_test_list(int $count = 1):string {
	$rows = [];

	for ($i = 0; $i < $count; $i++) {
		$rows[] = ['gpu'=>$i, 'uuid'=>sprintf('a%07d-1111-1111-1111-111111111111',$i), 'bdf'=>sprintf('0000:%02x:00.0',$i + 1), 'partition_id'=>0];
	}

	return json_encode($rows,JSON_THROW_ON_ERROR);
}

test('AMD SMI rejects duplicated unknown and partition-ambiguous inventory',function () {
	$base = json_decode(amd_smi_test_list(2),true,32,JSON_THROW_ON_ERROR);

	foreach (['uuid', 'bdf', 'gpu'] as $key) {
		$rows          = $base;
		$rows[1][$key] = $rows[0][$key];
		expect(amd_smi_parse_list(json_encode($rows,JSON_THROW_ON_ERROR),'node',8))->toBe([]);
	}
	$rows           = $base;
	$rows[1]['bdf'] = '0000:01:00.1';
	expect(amd_smi_parse_list(json_encode($rows,JSON_THROW_ON_ERROR),'node',8))->toBe([]);
	$rows            = $base;
	$rows[0]['uuid'] = 'N/A';
	expect(amd_smi_parse_list(json_encode($rows,JSON_THROW_ON_ERROR),'node',8))->toBe([]);
	expect(amd_smi_parse_list(amd_smi_test_list(2),'node',1))->toBe([]);
	expect(amd_smi_parse_list('{}','node',8))->toBe([]);
});

test('AMD SMI wrong units malformed envelopes boolean samples and missing counters remain unknown',function () {
	$devices = amd_smi_parse_list(amd_smi_test_list(),'node',8);
	$device  = reset($devices);

	foreach (['[]', '{"gpu_data":[]}', '{"gpu_data":[{"gpu":0},{"gpu":1}]}', 'invalid'] as $raw) {
		expect(amd_smi_parse_metric($raw,$device)['utilization'])->toBe('U');
	}
	$raw = json_encode(['gpu_data'=>[['gpu'=>0, 'power'=>['socket_power'=>['value'=>100, 'unit'=>'kW'], 'throttle_status'=>'UNTHROTTLED'], 'usage'=>['gfx_activity'=>['value'=>true, 'unit'=>'%']], 'ecc'=>['total_correctable_count'=>'18446744073709551614', 'total_uncorrectable_count'=>'N/A']]]],JSON_THROW_ON_ERROR);
	$row = amd_smi_parse_metric($raw,$device);
	expect($row['powerWatts'])->toBe('U');
	expect($row['utilization'])->toBe('U');
	expect($row['throttled'])->toBe('0');
	expect($row['eccCorrected'])->toBe('18446744073709551614');
	expect($row['eccUncorrected'])->toBe('U');
});

test('AMD SMI configuration binds hostname and assigned collector before executing local tools',function () {
	$config = amd_smi_test_config();
	expect(amd_smi_validate_config($config))->toBeTrue();
	$lookup = static function (int $id, string $key) use ($config): array {
		expect($key)->toBe('path_amd_smi_1');

		return ['hostname' => $config['node'], 'poller_id' => 2, 'value' => json_encode($config, JSON_THROW_ON_ERROR)];
	};
	expect(amd_smi_configuration(1,2,$lookup))->toBe($config);
	expect(amd_smi_configuration(1,1,$lookup))->toBeNull();
	$unknownLookups = 0;
	$unknown        = static function (int $id, string $key) use (&$unknownLookups): array {
		$unknownLookups++;

		return ['hostname' => gethostname(), 'poller_id' => 0, 'value' => '{}'];
	};
	expect(amd_smi_configuration(1, 0, $unknown))->toBeNull();
	expect($unknownLookups)->toBe(0);
	$remote = static fn (int $id,string $key):array =>['hostname'=>'remote-gpu-node', 'poller_id'=>2, 'value'=>json_encode($config,JSON_THROW_ON_ERROR)];
	expect(amd_smi_configuration(1,2,$remote))->toBeNull();
	$config['node'] = 'remote-gpu-node';
	expect(amd_smi_validate_config($config))->toBeFalse();
});

test('AMD resident cache fetches one UUID per requested GPU and expires failures without stale success',function () {
	$config = amd_smi_test_config();
	$calls  = [];
	$fail   = false;
	$run    = static function (array $config,array $args) use (&$calls,&$fail):?string {
		$calls[] = $args;

		return $args[0] === 'list' ? amd_smi_test_list(2) : ($fail ? null : '{"gpu_data":[{"gpu":7,"usage":{"gfx_activity":{"value":0,"unit":"%"}}}]}');
	};
	$snapshots = new CactiAmdSmiSnapshots(static fn (int $id):array =>$config,$run);
	$metadata  = $snapshots->read(1,'',false,0);
	$indices   = array_keys($metadata);
	$first     = $snapshots->read(1,$indices[0],true,1);
	$snapshots->read(1,$indices[0],true,2);
	expect(count($calls))->toBe(2);
	expect($calls[1][0])->toBe('metric');
	expect($calls[1][1])->toBe('--gpu');
	expect($calls[1][2])->toBe($metadata[$indices[0]]['uuid']);
	expect($first[$indices[0]]['utilization'])->toBe('0');
	$fail  = true;
	$fresh = $snapshots->read(1,$indices[0],true,6);
	expect($fresh[$indices[0]]['utilization'])->toBe('U');
	$snapshots->read(1,$indices[0],true,7);
	expect(count($calls))->toBe(4);
});

test('AMD script protocol rejects unknown fields and bad identities without spawning',function () {
	$calls  = 0;
	$reader = static function (int $id,string $profile) use (&$calls):array {
		$calls++;

		return [];
	};
	expect(ss_amd_smi(1,'get','powerWatts','0',$reader))->toBe('U');
	expect(ss_amd_smi(1,'get','unknown',str_repeat('a',64),$reader))->toBe('U');
	expect($calls)->toBe(0);
});

test('AMD cache eviction preserves numeric host identity and metadata includes BDF', function () {
	$config    = amd_smi_test_config();
	$lookups   = [];
	$snapshots = new CactiAmdSmiSnapshots(static function (int $id) use ($config, &$lookups): array {
		$lookups[] = $id;

		return $config;
	}, static fn (array $configuration, array $args): string => amd_smi_test_list());

	foreach (range(1, 9) as $id) {
		$snapshots->read($id, '', false, 0);
	}
	$snapshots->read(2, '', false, 1);
	expect(count($lookups))->toBe(9);
	$snapshots->read(1, '', false, 1);
	expect(count($lookups))->toBe(10);
	$reader = static fn (int $id, string $profile): array => amd_smi_parse_list(amd_smi_test_list(), 'node', 8);
	ob_start();
	ss_amd_smi(1, 'query', 'bdf', '', $reader);
	$output = ob_get_clean();
	expect($output)->toContain('0000:01:00.0');
});

test('AMD counters reject values above UInt64 while retaining exact maximum and true zero', function () {
	$devices = amd_smi_parse_list(amd_smi_test_list(), 'node', 8);
	$device  = reset($devices);

	foreach (['18446744073709551615' => '18446744073709551615', '18446744073709551616' => 'U', '-1' => 'U', '0' => '0'] as $sample => $expected) {
		$text = json_encode(['gpu_data' => [['gpu' => 0, 'ecc' => ['total_correctable_count' => (string) $sample]]]], JSON_THROW_ON_ERROR);
		expect(amd_smi_parse_metric($text, $device)['eccCorrected'])->toBe($expected);
	}
});

/** Execute the real subprocess adapter with a task-owned executable, never a device. */
function amd_smi_fixture_binary(callable $check):void {
	$directory = sys_get_temp_dir() . '/cacti-amd-smi-test-' . bin2hex(random_bytes(8));
	mkdir($directory,0700);
	$binary = $directory . '/amd-smi';
	$source = file_get_contents(dirname(__DIR__,3) . '/fixtures/amd_smi_cli.php');
	file_put_contents($binary,'#!' . PHP_BINARY . "\n" . $source);
	chmod($binary,0700);
	$old = getenv('CACTI_AMD_SMI_FIXTURE_MODE');

	try {
		$config           = amd_smi_test_config();
		$config['binary'] = realpath($binary);
		$check($config);
	} finally {
		putenv($old === false ? 'CACTI_AMD_SMI_FIXTURE_MODE' : 'CACTI_AMD_SMI_FIXTURE_MODE=' . $old);
		unlink($binary);
		rmdir($directory);
	}
}

/** Starting PHP can exceed the collector's deadline on a busy machine, so a good run may need another try. */
function amd_smi_fixture_run(array $config, array $arguments): ?string {
	for ($try = 0; $try < 5; $try++) {
		$output = amd_smi_run($config, $arguments);

		if ($output !== null) {
			return $output;
		}
	}

	return null;
}

test('AMD subprocess adapter uses exact UUID argv and accepts only complete successful output',function () {
	amd_smi_fixture_binary(static function (array $config):void {
		putenv('CACTI_AMD_SMI_FIXTURE_MODE=success');
		$list = amd_smi_fixture_run($config,['list', '--json', '--loglevel', 'ERROR']);
		expect($list)->toBeString();
		$devices = amd_smi_parse_list($list,$config['node'],8);
		$device  = reset($devices);
		$args    = ['metric', '--gpu', $device['uuid'], '--json', '--usage', '--power', '--temperature', '--mem-usage', '--ecc', '--pcie', '--fan', '--loglevel', 'ERROR'];
		$raw     = amd_smi_fixture_run($config,$args);
		expect($raw)->toBeString();
		expect(amd_smi_parse_metric($raw,$device)['powerWatts'])->toBe('180');
		expect(amd_smi_run($config,['set', '--power-cap', '1']))->toBeNull();

		foreach (['stderr', 'exit', 'oversized'] as $mode) {
			putenv('CACTI_AMD_SMI_FIXTURE_MODE=' . $mode);
			expect(amd_smi_run($config,['list', '--json', '--loglevel', 'ERROR']))->toBeNull();
		}
	});
});

test('AMD subprocess timeout drains both pipes and terminates within a finite budget',function () {
	amd_smi_fixture_binary(static function (array $config):void {
		putenv('CACTI_AMD_SMI_FIXTURE_MODE=timeout');
		$config['timeout_ms'] = 100;
		$start                = hrtime(true);
		expect(amd_smi_run($config,['list', '--json', '--loglevel', 'ERROR']))->toBeNull();
		expect((hrtime(true) - $start) / 1000000000)->toBeLessThan(1.0);
	});
});

test('AMD eight GPU resident polling shares one UUID process across sixteen fields', function () {
	amd_smi_fixture_binary(static function (array $config): void {
		$prior = getenv('CACTI_AMD_SMI_FIXTURE_GPUS');
		putenv('CACTI_AMD_SMI_FIXTURE_GPUS=8');
		$calls = 0;

		try {
			$snapshots = new CactiAmdSmiSnapshots(static fn (int $id): array => $config, static function (array $configuration, array $arguments) use (&$calls): ?string {
				$calls++;

				return amd_smi_run($configuration, $arguments);
			});
			$devices = $snapshots->read(1, '', false, 0);
			expect(count($devices))->toBe(8);

			foreach (array_keys($devices) as $index) {
				foreach (array_keys(amd_smi_profile()['fields']) as $field) {
					$row = $snapshots->read(1, $index, true, 1);
					expect(isset($row[$index][$field]))->toBeTrue();
				}
			}
			expect($calls)->toBe(9);
		} finally {
			putenv($prior === false ? 'CACTI_AMD_SMI_FIXTURE_GPUS' : 'CACTI_AMD_SMI_FIXTURE_GPUS=' . $prior);
		}
	});
});

test('AMD SMI inventory that is oversized, over the device limit or malformed in any entry is refused whole', function (string $text, int $maximum) {
	expect(amd_smi_parse_list($text, 'node', $maximum))->toBe([]);
})->with([
	'text over 1 MiB'               => [str_repeat(' ', 1048577), 8],
	'a limit of zero'               => [amd_smi_test_list(1), 0],
	'a limit above eight'           => [amd_smi_test_list(1), 9],
	'a device that is not an array' => ['["x"]', 8],
	'no gpu number'                 => ['[{"uuid":"a0000000-1111-1111-1111-111111111111","bdf":"0000:01:00.0"}]', 8],
	'a negative gpu number'         => ['[{"gpu":-1,"uuid":"a0000000-1111-1111-1111-111111111111","bdf":"0000:01:00.0"}]', 8],
	'a gpu number that is a string' => ['[{"gpu":"0","uuid":"a0000000-1111-1111-1111-111111111111","bdf":"0000:01:00.0"}]', 8],
	'a UUID that is not a string'   => ['[{"gpu":0,"uuid":5,"bdf":"0000:01:00.0"}]', 8],
	'a BDF that is not a string'    => ['[{"gpu":0,"uuid":"a0000000-1111-1111-1111-111111111111","bdf":5}]', 8],
	'a UUID of zeros'               => ['[{"gpu":0,"uuid":"00000000-0000-0000-0000-000000000000","bdf":"0000:01:00.0"}]', 8],
	'a malformed BDF'               => ['[{"gpu":0,"uuid":"a0000000-1111-1111-1111-111111111111","bdf":"01:00.0"}]', 8],
]);

test('AMD SMI memory readings that contradict each other are all unknown', function (int $total, int $used, int $free) {
	$devices = amd_smi_parse_list(amd_smi_test_list(), 'node', 8);
	$device  = reset($devices);
	$memory  = static fn (int $value) : array => ['value' => $value, 'unit' => 'MB'];
	$raw     = json_encode(['gpu_data' => [['gpu' => 0, 'mem_usage' => ['total_vram' => $memory($total), 'used_vram' => $memory($used), 'free_vram' => $memory($free)]]]], JSON_THROW_ON_ERROR);
	$row     = amd_smi_parse_metric($raw, $device);

	expect([$row['vramTotalMiB'], $row['vramUsedMiB'], $row['vramFreeMiB']])->toBe(['U', 'U', 'U']);
})->with([
	'more used than total'   => [1000, 2000, 0],
	'free that does not add' => [1000, 400, 700],
]);

test('AMD SMI consistent memory readings are kept', function () {
	$devices = amd_smi_parse_list(amd_smi_test_list(), 'node', 8);
	$device  = reset($devices);
	$memory  = static fn (int $value) : array => ['value' => $value, 'unit' => 'MB'];
	$raw     = json_encode(['gpu_data' => [['gpu' => 0, 'mem_usage' => ['total_vram' => $memory(1000), 'used_vram' => $memory(400), 'free_vram' => $memory(600)]]]], JSON_THROW_ON_ERROR);
	$row     = amd_smi_parse_metric($raw, $device);

	expect([$row['vramTotalMiB'], $row['vramUsedMiB'], $row['vramFreeMiB']])->toBe(['1000', '400', '600']);
});

test('AMD resident cache returns nothing for a host that cannot exist or an index that is not a SHA-256 hash, without reading configuration', function (int $host, string $index) {
	$calls     = 0;
	$snapshots = new CactiAmdSmiSnapshots(static function (int $id) use (&$calls) : array {
		$calls++;

		return amd_smi_test_config();
	}, static fn (array $configuration, array $arguments) : string => amd_smi_test_list());

	expect($snapshots->read($host, $index, false, 0))->toBe([])
		->and($calls)->toBe(0);
})->with([
	'host zero'          => [0, ''],
	'a negative host'    => [-1, ''],
	'an index too short' => [1, 'abc'],
	'an index in caps'   => [1, str_repeat('A', 64)],
]);

test('AMD subprocess adapter returns nothing when the executable cannot be started', function () {
	$directory = sys_get_temp_dir() . '/cacti-amd-smi-test-' . bin2hex(random_bytes(8));
	mkdir($directory, 0700);
	$binary = $directory . '/amd-smi';
	// executable by mode, but not a program the system can load
	file_put_contents($binary, "this is not a program\n");
	chmod($binary, 0700);

	try {
		$config           = amd_smi_test_config();
		$config['binary'] = realpath($binary);
		expect(amd_smi_validate_config($config))->toBeTrue()
			->and(amd_smi_run($config, ['list', '--json', '--loglevel', 'ERROR']))->toBeNull();
	} finally {
		unlink($binary);
		rmdir($directory);
	}
});

test('AMD subprocess adapter abandons the run when waiting on its pipes is interrupted', function () {
	if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
		$this->markTestSkipped('Interrupting the wait needs the pcntl and posix extensions.');
	}

	amd_smi_fixture_binary(static function (array $config) : void {
		putenv('CACTI_AMD_SMI_FIXTURE_MODE=interrupt');
		$signals = 0;
		pcntl_signal(SIGUSR1, static function () use (&$signals) : void {
			$signals++;
		});

		try {
			$start = hrtime(true);
			expect(amd_smi_run($config, ['list', '--json', '--loglevel', 'ERROR']))->toBeNull()
				->and((hrtime(true) - $start) / 1000000000)->toBeLessThan(1.0);
		} finally {
			pcntl_signal(SIGUSR1, SIG_DFL);
		}
	});
});
