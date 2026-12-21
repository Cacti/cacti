<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$mode = getenv('CACTI_AMD_SMI_FIXTURE_MODE') ?: 'success';
$log  = getenv('CACTI_AMD_SMI_FIXTURE_LOG');

if (is_string($log) && preg_match('~^/tmp/cacti-amd-smi-test-[a-f0-9]+/commands[.]jsonl$~D', $log)) {
	file_put_contents($log, json_encode(array_slice($argv, 1), JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
}

if ($mode === 'timeout') {
	usleep(1000000);
}

if ($mode === 'interrupt') {
	// Signal the collector repeatedly, so that one lands while it waits on the pipes.
	for ($i = 0; $i < 40; $i++) {
		posix_kill(posix_getppid(), SIGUSR1);
		usleep(5000);
	}
}

if ($mode === 'stderr') {
	fwrite(STDERR,str_repeat('diagnostic',8192));
}

if ($mode === 'oversized') {
	print str_repeat('x',1048577);
	exit(0);
}

if (($argv[1] ?? '') === 'list') {
	$count   = (int)(getenv('CACTI_AMD_SMI_FIXTURE_GPUS') ?: 1);
	$devices = [];

	for ($i = 0; $i < $count; $i++) {
		$devices[] = ['gpu'=>$i, 'uuid'=>sprintf('a%07d-1111-1111-1111-111111111111',$i), 'bdf'=>sprintf('0000:%02x:00.0',$i + 1), 'kfd_id'=>$i + 1, 'node_id'=>$i, 'partition_id'=>0];
	}
	print json_encode($devices,JSON_THROW_ON_ERROR);
} elseif (($argv[1] ?? '') === 'metric' && ($argv[2] ?? '') === '--gpu' && preg_match('/^a[0-9]{7}-1111-1111-1111-111111111111$/D',$argv[3] ?? '')) {
	// gpu=7 deliberately differs from discovery; argv UUID, not ordinal, binds the sample.
	$metric = ['gpu'=>7, 'usage'=>['gfx_activity'=>['value'=>0, 'unit'=>'%'], 'umc_activity'=>['value'=>25, 'unit'=>'%']], 'power'=>['socket_power'=>['value'=>180, 'unit'=>'W'], 'throttle_status'=>'UNTHROTTLED'], 'temperature'=>['edge'=>'N/A', 'hotspot'=>['value'=>60, 'unit'=>'C'], 'mem'=>['value'=>65, 'unit'=>'C']], 'mem_usage'=>['total_vram'=>['value'=>65536, 'unit'=>'MB'], 'used_vram'=>['value'=>1024, 'unit'=>'MB'], 'free_vram'=>['value'=>64512, 'unit'=>'MB']], 'pcie'=>['width'=>16, 'speed'=>['value'=>16, 'unit'=>'GT/s'], 'replay_count'=>0], 'ecc'=>['total_correctable_count'=>0, 'total_uncorrectable_count'=>'N/A'], 'fan'=>['rpm'=>'N/A']];
	print json_encode(['gpu_data'=>[$metric]],JSON_THROW_ON_ERROR);
} else {
	exit(2);
}
exit($mode === 'exit' ? 7 : 0);
