<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);
require_once dirname(__DIR__, 4) . '/lib/host_exporter.php';

function host_exporter_disk_fixture(string $device = 'nvme0n1', string $wwn = 'eui.0123456789abcdef', string $read_ops = '1000', string $read_time = '2.5'): string {
	return 'node_disk_info{device="' . $device . '",serial="SERIAL1",wwn="' . $wwn . '",model="NVMe fixture"} 1' . "\n" .
		'node_disk_reads_completed_total{device="' . $device . '"} ' . $read_ops . "\n" .
		'node_disk_read_time_seconds_total{device="' . $device . '"} ' . $read_time . "\n";
}

test('NVMe identity follows namespace WWN across Linux device-number changes', function () {
	$one = host_exporter_parse(host_exporter_disk_fixture(), 'node_disk');
	$two = host_exporter_parse(host_exporter_disk_fixture('nvme7n2'), 'node_disk');
	expect(count($one))->toBe(1);
	expect(array_keys($one))->toBe(array_keys($two));
	$row = array_values($one)[0];
	expect($row['read_ops'])->toBe('1000');
	expect($row['read_time'])->toBe('2.5');
	expect($row['write_ops'])->toBe('U');
});

test('NVMe missing and duplicate WWN cannot associate history with another namespace', function () {
	expect(host_exporter_parse(host_exporter_disk_fixture('nvme0n1', ''), 'node_disk'))->toBe([]);
	expect(host_exporter_parse(host_exporter_disk_fixture() . host_exporter_disk_fixture('nvme1n1'), 'node_disk'))->toBe([]);
});

test('NVMe missing nonfinite and negative counters stay unknown while zero is valid', function () {
	foreach (['NaN', '-1', 'Inf'] as $value) {
		$row = array_values(host_exporter_parse(host_exporter_disk_fixture('nvme0n1', 'eui.0123456789abcdef', $value), 'node_disk'))[0];
		expect($row['read_ops'])->toBe('U');
	}
	$row = array_values(host_exporter_parse(host_exporter_disk_fixture('nvme0n1', 'eui.0123456789abcdef', '0', '0'), 'node_disk'))[0];
	expect($row['read_ops'])->toBe('0');
	expect($row['read_time'])->toBe('0');
});

test('host CPU time is averaged per CPU and the current CPU count is reported separately', function () {
	$text = "node_cpu_seconds_total{cpu=\"0\",mode=\"idle\"} 100\nnode_cpu_seconds_total{cpu=\"1\",mode=\"idle\"} 200\nnode_memory_MemTotal_bytes 1024\nnode_memory_MemAvailable_bytes 0\n";
	$row  = array_values(host_exporter_parse($text, 'node_host'))[0];
	expect($row['cpu_idle'])->toBe('150');
	expect($row['cpu_count'])->toBe('2');
	expect($row['memory_total'])->toBe('1024');
	expect($row['memory_available'])->toBe('0');
});

test('taking a CPU offline and back cannot add its whole history to one interval', function () {
	$sample = static function (array $cpus, float $idle) : float {
		$text = '';

		foreach ($cpus as $cpu) {
			$text .= "node_cpu_seconds_total{cpu=\"$cpu\",mode=\"idle\"} $idle\n";
		}

		return (float) array_values(host_exporter_parse($text, 'node_host'))[0]['cpu_idle'];
	};
	$offline = $sample([0], 2592000.5);
	$online  = $sample([0, 1], 2592299.5);
	expect(($online - $offline) / 300)->toBeLessThanOrEqual(1.0);

	foreach (['cpu_idle', 'cpu_user', 'cpu_system'] as $field) {
		expect(host_exporter_profiles()['node_host']['fields'][$field]['max'])->toBe(1.05);
	}
});

test('container identity uses immutable full container ID and start time rather than reused display name', function () {
	$id     = str_repeat('a', 64);
	$labels = 'id="/docker/' . $id . '",name="training",image="fixture:image"';
	$text   = 'container_start_time_seconds{' . $labels . '} 1000' . "\n" . 'container_memory_working_set_bytes{' . $labels . '} 0 2000000' . "\n";
	$one    = host_exporter_parse($text, 'cadvisor', 2000.0);
	expect(count($one))->toBe(1);
	expect(array_values($one)[0]['memory_working'])->toBe('0');
	$two = host_exporter_parse(str_replace($id, str_repeat('b', 64), $text), 'cadvisor', 2000.0);
	expect(array_keys($two))->not->toBe(array_keys($one));
	$restarted = host_exporter_parse(str_replace('} 1000', '} 1001', $text), 'cadvisor', 2000.0);
	expect(array_keys($restarted))->not->toBe(array_keys($one));
	expect(array_values($restarted)[0]['identity'])->not->toBe(array_values($one)[0]['identity']);
	expect(array_values($one)[0]['identity'])->toBe($id . ':1000.000000');
});

test('container stale and future timestamped samples are not presented as current', function () {
	$labels   = 'id="/docker/' . str_repeat('a', 64) . '",name="training",image="fixture:image"';
	$metadata = 'container_start_time_seconds{' . $labels . '} 1000' . "\n";

	foreach (['1900000', '2010000'] as $timestamp) {
		$row = array_values(host_exporter_parse($metadata . 'container_memory_working_set_bytes{' . $labels . '} 99 ' . $timestamp . "\n", 'cadvisor', 2000.0))[0];
		expect($row['memory_working'])->toBe('U');
	}
});

test('host partial CPU views never report omitted processors as idle zero', function () {
	$text = "node_cpu_seconds_total{cpu=\"0\",mode=\"idle\"} 100\nnode_cpu_seconds_total{cpu=\"1\",mode=\"system\"} 50\n";
	$row  = array_values(host_exporter_parse($text, 'node_host'))[0];
	expect($row['cpu_count'])->toBe('2');
	expect($row['cpu_idle'])->toBe('U');
	expect($row['cpu_user'])->toBe('U');
});

test('host duplicate samples stay unknown and node timestamps cannot hide stale forwarding', function () {
	$text = host_exporter_disk_fixture() . "node_disk_reads_completed_total{device=\"nvme0n1\"} 1001\n";
	expect(array_values(host_exporter_parse($text, 'node_disk'))[0]['read_ops'])->toBe('U');
	expect(host_exporter_parse(host_exporter_disk_fixture() . "node_disk_reads_completed_total{device=\"nvme0n1\"} 1001 1000\n", 'node_disk'))->toBe([]);
});

test('host script-server shares indexed unknown and malformed request behavior', function () {
	$called_by_script_server = true;
	require_once dirname(__DIR__, 4) . '/scripts/ss_host_exporter.php';
	$rows   = host_exporter_parse(host_exporter_disk_fixture(), 'node_disk');
	$index  = array_key_first($rows);
	$calls  = 0;
	$reader = static function () use (&$calls, $rows): array {
		$calls++;

		return $rows;
	};
	expect(ss_host_exporter(1, 'node_disk', 'get', 'read_ops', $index, $reader))->toBe('1000');
	expect(ss_host_exporter(1, 'node_disk', 'get', 'write_ops', $index, $reader))->toBe('U');
	expect(ss_host_exporter(1, 'node_disk', 'num_indexes', '', '', $reader))->toBe(1);
	expect(ss_host_exporter(1, 'node_disk', 'get', 'read_ops', 'nvme0n1', $reader))->toBe('U');
	expect($calls)->toBe(3);
});

test('exporter settings serialization rejects database-width expansion before persistence', function () {
	$config = ['url' => 'https://x/' . str_repeat('"', 2038), 'allow_http' => false];
	expect(strlen($config['url']))->toBe(2048);
	expect(cacti_exporter_validate_config($config))->toBeTrue();
	expect(cacti_exporter_serialize_config($config))->toBeNull();
	expect(cacti_exporter_serialize_config(['url' => 'https://x/metrics', 'allow_http' => false]))->toBe('{"url":"https://x/metrics","allow_http":false}');
});

test('host aggregate numeric output remains valid under a non-C numeric locale', function () {
	$before   = setlocale(LC_NUMERIC, '0');
	$selected = setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'fr_FR.UTF-8', 'de_DE', 'fr_FR');

	if ($selected === false) {
		$this->markTestSkipped('A non-C numeric locale is unavailable.');
	}

	try {
		$text  = "node_cpu_seconds_total{cpu=\"0\",mode=\"idle\"} 1.25\nnode_cpu_seconds_total{cpu=\"1\",mode=\"idle\"} 1.25\n";
		$value = array_values(host_exporter_parse($text, 'node_host'))[0]['cpu_idle'];
		expect($value)->toBe('1.25');
		expect(is_numeric($value))->toBeTrue();
	} finally {
		if (is_string($before)) {
			setlocale(LC_NUMERIC, $before);
		}
	}
});

test('legacy collector bootstrap identity fails closed without valid assignment', function () {
	global $config;

	if (defined('POLLER_ID')) {
		$this->markTestSkipped('POLLER_ID is already defined and cannot be changed in this process.');
	}
	$original = $config ?? null;

	try {
		foreach ([null, 0, -1, '1.5', '1e2', '2147483648', [], true] as $invalid) {
			$config = ['poller_id' => $invalid];
			expect(cacti_exporter_poller_id())->toBe(0);
		}
		$config = ['poller_id' => '2'];
		expect(cacti_exporter_poller_id())->toBe(2);
		$config = ['poller_id' => 1];
		expect(cacti_exporter_poller_id())->toBe(1);
	} finally {
		$config = $original;
	}
});

test('exporter CLI rejects unknown collector identity before device lookup or persistence', function () {
	$root = dirname(__DIR__, 4);
	$code = '$config = ["poller_id" => 0]; require ' . var_export($root . '/lib/exporter_cli.php', true) . ';' .
		'function db_fetch_row_prepared($sql, $args) { throw new RuntimeException("Forbidden device lookup"); }' .
		'$exit = cacti_exporter_configuration_cli(["fixture", "--host-id=1", "--profile=nvidia", "--url=https://fixture.invalid/metrics"], ["nvidia" => []], "path_gpu_exporter_"); exit($exit);';
	$pipes   = [];
	$process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();

	if (!is_resource($process)) {
		return;
	}
	$output = stream_get_contents($pipes[1]);
	$error  = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(1);
	expect($output)->toBe('');
	expect($error)->toBe("A valid local data collector identity is required.\n");
});

test('exporter integer protocol is exact plain decimal within counter widths', function () {
	foreach (['1e+06' => '1000000', '1.5e1' => '15', '9.007199254740993e15' => '9007199254740993', '18446744073709551615' => '18446744073709551615', '-9223372036854775808' => '-9223372036854775808', '-0e999999' => '0'] as $input => $expected) {
		expect(cacti_exporter_integer_string((string) $input))->toBe($expected);
	}

	foreach (['1.5', '9007199254740993.5', '18446744073709551616', '-9223372036854775809', '1e999999', '1e-999999', 'NaN'] as $input) {
		expect(cacti_exporter_integer_string($input))->toBeNull();
	}
	$row = array_values(host_exporter_parse(host_exporter_disk_fixture('nvme0n1', 'eui.0123456789abcdef', '1e+06', '2.5'), 'node_disk'))[0];
	expect($row['read_ops'])->toBe('1000000');
	expect($row['read_time'])->toBe('2.5');
});

test('actual RRDtool consecutive DERIVE updates preserve scientific integer counters and reset gaps', function () {
	$binary = getenv('CACTI_SNMP_RRDTOOL') ?: '/usr/bin/rrdtool';

	if (!is_executable($binary)) {
		$this->markTestSkipped('Set CACTI_SNMP_RRDTOOL to the installed RRDtool executable.');
	}
	$directory = sys_get_temp_dir() . '/cacti-exporter-integer-' . bin2hex(random_bytes(8));
	expect(mkdir($directory, 0700))->toBeTrue();
	$path = $directory . '/counter.rrd';
	$run  = static function (array $arguments) use ($binary): string {
		$pipes   = [];
		$process = proc_open(array_merge([$binary], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		expect(is_resource($process))->toBeTrue();

		if (!is_resource($process)) {
			throw new RuntimeException('RRDtool did not start');
		}
		$output = stream_get_contents($pipes[1]);
		$error  = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit = proc_close($process);
		expect($error)->toBe('');
		expect($exit)->toBe(0);

		return (string) $output;
	};

	try {
		$run(['create', $path, '--start', '1700000000', '--step', '1', 'DS:value:DERIVE:10:0:U', 'RRA:AVERAGE:0.5:1:20']);

		foreach (['0', '1e+06', '1.000001e6', '9.007199254740993e15', '9.007199254740994e15', '0', '1'] as $offset => $sample) {
			$row = array_values(host_exporter_parse(host_exporter_disk_fixture('nvme0n1', 'eui.0123456789abcdef', $sample), 'node_disk'))[0];
			$run(['update', $path, (string) (1700000001 + $offset) . ':' . $row['read_ops']]);
		}
		$result = $run(['fetch', $path, 'AVERAGE', '--start', '1700000002', '--end', '1700000007']);
		expect(preg_match('/1700000003:\s+1\.0000000000e\+00/', $result))->toBe(1);
		expect(preg_match('/1700000005:\s+1\.0000000000e\+00/', $result))->toBe(1);
		expect(preg_match('/1700000006:\s+-?nan/i', $result))->toBe(1);
		expect(preg_match('/1700000007:\s+1\.0000000000e\+00/', $result))->toBe(1);
		unlink($path);
		$run(['create', $path, '--start', '1700000000', '--step', '1', 'DS:value:DERIVE:10:0:U', 'RRA:AVERAGE:0.5:1:20']);

		foreach (['73786976294838206452', '73786976294838206456', '7.378697629483820646e19'] as $offset => $sample) {
			$canonical = cacti_exporter_integer_string($sample, '73786976294838206460');
			expect($canonical)->not->toBeNull();
			$run(['update', $path, (string) (1700000001 + $offset) . ':' . $canonical]);
		}
		$result = $run(['fetch', $path, 'AVERAGE', '--start', '1700000001', '--end', '1700000003']);
		expect(preg_match('/1700000003:\s+4\.0000000000e\+00/', $result))->toBe(1);
		expect(cacti_exporter_integer_string('73786976294838206461', '73786976294838206460'))->toBeNull();
	} finally {
		if (is_file($path)) {
			unlink($path);
		}
		rmdir($directory);
	}
});

test('fractional samples in scientific notation become plain decimals', function () {
	// Go exporters switch to an exponent from 1e+06; discovery rules and pollers need plain digits.
	$cases = ['1.23456789e+06' => '1234567.89', '1e+06' => '1000000', '7e-05' => '0.00007', '1.5E3' => '1500', '+2.50e0' => '2.50', '0e+10' => '0',
		'2.5' => '2.5', '.5' => '0.5', '5.' => '5', '+7' => '7', '18446744073709551615' => '18446744073709551615', '1e-400' => '0', '1e+300' => 'U', '1e400' => 'U',
		'1' . str_repeat('0', 60) . 'e-41' => '1' . str_repeat('0', 19) . '.' . str_repeat('0', 41), '.19E+41' => '19' . str_repeat('0', 39), '0.' . str_repeat('0', 50) . '1e45' => '0.000001', str_repeat('9', 340) => 'U', '1e99999999999999999999' => 'U',
		'-0' => '0', '-0.0e5' => '0', '-1' => 'U', '-0.5' => 'U'];

	foreach ($cases as $sample => $expected) {
		expect(cacti_exporter_nonnegative((string) $sample), (string) $sample)->toBe($expected);
	}
	$row = array_values(host_exporter_parse(host_exporter_disk_fixture('nvme0n1', 'eui.0123456789abcdef', '1000', '1.23456789e+06'), 'node_disk'))[0];
	expect($row['read_time'])->toBe('1234567.89');
});

test('a label value up to the line limit does not void the snapshot', function () {
	$value  = str_repeat('a', 16000);
	$text   = 'node_x{first="' . $value . '"} 1' . "\n" . 'node_x{first="' . str_repeat('\\\\', 8000) . '"} 2' . "\n";
	$sample = cacti_exporter_samples($text, ['node_x' => true]);

	expect($sample)->toBeArray()->toHaveCount(2)
		->and($sample[0]['labels']['first'])->toBe($value)
		->and($sample[1]['labels']['first'])->toBe(str_repeat('\\', 8000));
});

test('exporter CLI answers every spelling of version and help before it needs a collector', function (string $flag, string $expected) {
	$code = 'const COPYRIGHT_YEARS = "Copyright"; function get_cacti_cli_version() { return "1.3.0"; }' .
		'require ' . var_export(dirname(__DIR__, 4) . '/lib/exporter_cli.php', true) . ';' .
		'exit(cacti_exporter_configuration_cli(["fixture", ' . var_export($flag, true) . '], [], "path_gpu_exporter_"));';
	exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $output, $status);

	expect($status)->toBe(0)
		->and($output[0])->toStartWith($expected);
})->with([
	['--version', 'Cacti Exporter Configuration Utility, Version 1.3.0'], ['-v', 'Cacti Exporter'], ['-V', 'Cacti Exporter'],
	['--help', 'Configure an exporter'], ['-h', 'Configure an exporter'], ['-H', 'Configure an exporter'],
]);

test('a host profile that does not exist, or a snapshot with a malformed supported sample, yields no rows', function () {
	expect(host_exporter_parse(host_exporter_disk_fixture(), 'no_such_profile'))->toBe([])
		->and(host_exporter_parse(host_exporter_disk_fixture(), 'node_disk'))->toHaveCount(1)
		// the last line is cut off, so the whole snapshot is refused rather than read as complete
		->and(host_exporter_parse(rtrim(host_exporter_disk_fixture(), "\n"), 'node_disk'))->toBe([])
		->and(host_exporter_parse(host_exporter_disk_fixture() . "node_disk_io_now{device=\"nvme0n1\" 1\n", 'node_disk'))->toBe([]);
});

test('a container is listed only with an image, a full container ID and a start time that is real and not in the future', function (string $labels, string $start) {
	$text = 'container_start_time_seconds{' . $labels . '} ' . $start . "\n";

	expect(host_exporter_parse($text, 'cadvisor', 2000.0))->toBe([]);
})->with([
	'no image'                 => ['id="/docker/' . str_repeat('a', 64) . '",name="n"', '1000'],
	'an empty image'           => ['id="/docker/' . str_repeat('a', 64) . '",name="n",image=""', '1000'],
	'a short container ID'     => ['id="/docker/' . str_repeat('a', 63) . '",name="n",image="i"', '1000'],
	'no container ID'          => ['name="n",image="i"', '1000'],
	'a start time of zero'     => ['id="/docker/' . str_repeat('a', 64) . '",name="n",image="i"', '0'],
	'a negative start time'    => ['id="/docker/' . str_repeat('a', 64) . '",name="n",image="i"', '-5'],
	'a start time that is NaN' => ['id="/docker/' . str_repeat('a', 64) . '",name="n",image="i"', 'NaN'],
	'a start in the future'    => ['id="/docker/' . str_repeat('a', 64) . '",name="n",image="i"', '2006'],
]);

test('a host that lists more than 256 disks is refused rather than truncated', function () {
	$text = '';

	for ($i = 0; $i < 257; $i++) {
		$text .= sprintf('node_disk_info{device="nvme%dn1",wwn="eui.%016x"} 1' . "\n", $i, $i + 1);
	}
	$last = substr($text, 0, strrpos(rtrim($text, "\n"), "\n") + 1);

	expect(host_exporter_parse($last, 'node_disk'))->toHaveCount(256)
		->and(host_exporter_parse($text, 'node_disk'))->toBe([]);
});

test('host CPU samples with an unusable CPU or mode, or a host that reports nothing usable, yield no rows', function (string $text) {
	expect(host_exporter_parse($text, 'node_host'))->toBe([]);
})->with([
	'a CPU that is not a number'  => ["node_cpu_seconds_total{cpu=\"x\",mode=\"idle\"} 1\n"],
	'a CPU with a leading zero'   => ["node_cpu_seconds_total{cpu=\"01\",mode=\"idle\"} 1\n"],
	'a mode in upper case'        => ["node_cpu_seconds_total{cpu=\"0\",mode=\"IDLE\"} 1\n"],
	'an empty snapshot'           => [''],
	'memory that is negative'     => ["node_memory_MemTotal_bytes -1\n"],
	'memory that is not a number' => ["node_memory_MemTotal_bytes NaN\nnode_memory_MemAvailable_bytes Inf\n"],
]);
