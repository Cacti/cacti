<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

/**
 * Run one exporter command line script through tests/fixtures/Core/ExporterCommands.php, which gives it a small in-memory database.
 *
 * @param string[]              $words       the script and its arguments
 * @param array<string, string> $environment the scenario, see the fixture
 * @param string|null           $stdout      a file that receives the standard output instead of the returned output
 *
 * @return array{0: int, 1: string, 2: string} exit status, output and error output
 */
function exporter_command(array $words, array $environment = [], ?string $stdout = null) : array {
	// The request coverage run keeps Xdebug on, so the script's lines are credited to the script.
	$xdebug  = getenv('CACTI_PR_RAW_COVERAGE') === false || getenv('CACTI_PR_RAW_COVERAGE') === '' ? ['-d', 'xdebug.mode=off'] : [];
	$process = proc_open([PHP_BINARY, ...$xdebug, ...($stdout === null ? [] : ['-d', 'display_errors=stderr']), dirname(__DIR__, 3) . '/fixtures/Core/ExporterCommands.php', ...$words], [1 => $stdout === null ? ['pipe', 'w'] : ['file', $stdout, 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['CACTI_FIXTURE_DUMP' => '1'], $environment));
	$output  = isset($pipes[1]) ? (string) stream_get_contents($pipes[1]) : '';
	$error   = (string) stream_get_contents($pipes[2]);

	if (isset($pipes[1])) {
		fclose($pipes[1]);
	}
	fclose($pipes[2]);

	return [proc_close($process), $output, $error];
}

/** The settings table that the fixture printed after the script ended. */
function exporter_command_settings(string $output) : array {
	$lines = explode("\n", trim($output));

	return json_decode((string) array_pop($lines), true, 512, JSON_THROW_ON_ERROR);
}

test('the exporter configuration commands save, replace and remove the endpoint of a device', function (string $script, string $profile, string $key) {
	$url = 'https://exporter.example:9400/metrics';

	[$status, $output, $error] = exporter_command([$script, '--host-id=7', "--profile=$profile", "--url=$url", '--bearer-env=EXPORTER_TOKEN']);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and($output)->toContain('Exporter configuration saved.')
		->and(exporter_command_settings($output))->toBe([['name' => $key, 'value' => json_encode(['url' => $url, 'allow_http' => false, 'bearer_env' => 'EXPORTER_TOKEN'], JSON_UNESCAPED_SLASHES)]]);

	[$status, $output, $error] = exporter_command([$script, '--host-id=7', "--profile=$profile", '--url=http://exporter.example:9100/metrics', '--allow-http']);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and(json_decode(exporter_command_settings($output)[0]['value'], true))->toBe(['url' => 'http://exporter.example:9100/metrics', 'allow_http' => true]);

	[$status, $output, $error] = exporter_command([$script, '--host-id=7', "--profile=$profile", '--remove']);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and($output)->toContain('Exporter configuration removed;')
		->and(exporter_command_settings($output))->toBe([]);
})->with([
	'gpu'        => ['cli/configure_gpu_exporter.php', 'nvidia', 'path_gpu_exporter_7_nvidia'],
	'host'       => ['cli/configure_host_exporter.php', 'node_disk', 'path_host_exporter_7_node_disk'],
	'infiniband' => ['cli/configure_infiniband_exporter.php', 'local_ib', 'path_ib_exporter_7_local_ib'],
]);

test('the exporter configuration commands answer version and help, and refuse what they cannot use', function (array $words, array $environment, int $status, string $out, string $err) {
	[$code, $output, $error] = exporter_command(['cli/configure_host_exporter.php', ...$words], $environment);

	expect($code)->toBe($status)
		->and(str_starts_with($output, $out))->toBeTrue()
		->and($error)->toBe($err);
})->with([
	'version'                 => [['--version'], [], 0, 'Cacti Exporter Configuration Utility, Version 1.3.0, 2004-2026', ''],
	'no arguments'            => [[], [], 0, 'Configure an exporter on the data collector', ''],
	'help beside an option'   => [['--host-id=7', '-h'], [], 0, 'Configure an exporter on the data collector', ''],
	'an unknown option'       => [['--bogus'], [], 1, '', "Unknown or duplicate option. Use --help.\n"],
	'a repeated option'       => [['--host-id=7', '--host-id=7'], [], 1, '', "Unknown or duplicate option. Use --help.\n"],
	'no host'                 => [['--profile=node_disk', '--remove'], [], 1, '', "A valid host ID and supported profile are required.\n"],
	'a host ID too large'     => [['--host-id=2147483648', '--profile=node_disk', '--remove'], [], 1, '', "A valid host ID and supported profile are required.\n"],
	'an unknown profile'      => [['--host-id=7', '--profile=nvidia', '--remove'], [], 1, '', "A valid host ID and supported profile are required.\n"],
	'no collector identity'   => [['--host-id=7', '--profile=node_disk', '--remove'], ['CACTI_FIXTURE_POLLER' => 'none'], 1, '', "A valid local data collector identity is required.\n"],
	'a device elsewhere'      => [['--host-id=8', '--profile=node_disk', '--remove'], [], 1, '', "Device missing or assigned to another data collector. Run this command on its assigned collector.\n"],
	'a device that is absent' => [['--host-id=9', '--profile=node_disk', '--remove'], [], 1, '', "Device missing or assigned to another data collector. Run this command on its assigned collector.\n"],
	'remove and an endpoint'  => [['--host-id=7', '--profile=node_disk', '--remove', '--url=https://exporter.example/metrics'], [], 1, '', "--remove cannot be combined with endpoint options.\n"],
	'remove given a value'    => [['--host-id=7', '--profile=node_disk', '--remove=yes', '--allow-http'], [], 1, '', "--remove cannot be combined with endpoint options.\n"],
	'remove not saved'        => [['--host-id=7', '--profile=node_disk', '--remove'], ['CACTI_FIXTURE_DB' => 'none'], 1, '', "Exporter configuration removal failed.\n"],
	'no DDERIVE'              => [['--host-id=7', '--profile=node_disk', '--url=https://exporter.example/metrics'], ['CACTI_FIXTURE_DST' => 'old'], 1, '', "Fractional cumulative exporter metrics require configured RRDtool 1.5+ with DDERIVE.\n"],
	'no endpoint'             => [['--host-id=7', '--profile=node_disk'], [], 1, '', "Invalid endpoint. Use HTTPS without credentials or query strings; cleartext requires --allow-http and forbids bearer authentication.\n"],
	'cleartext'               => [['--host-id=7', '--profile=node_disk', '--url=http://exporter.example/metrics'], [], 1, '', "Invalid endpoint. Use HTTPS without credentials or query strings; cleartext requires --allow-http and forbids bearer authentication.\n"],
	'--allow-http with value' => [['--host-id=7', '--profile=node_disk', '--url=http://exporter.example/metrics', '--allow-http=yes'], [], 1, '', "Invalid endpoint. Use HTTPS without credentials or query strings; cleartext requires --allow-http and forbids bearer authentication.\n"],
	'a bad token variable'    => [['--host-id=7', '--profile=node_disk', '--url=https://exporter.example/metrics', '--bearer-env=lower'], [], 1, '', "Invalid endpoint. Use HTTPS without credentials or query strings; cleartext requires --allow-http and forbids bearer authentication.\n"],
	'save not confirmed'      => [['--host-id=7', '--profile=node_disk', '--url=https://exporter.example/metrics'], ['CACTI_FIXTURE_DB' => 'none'], 1, '', "Exporter configuration save failed; transactional local settings are required.\n"],
	'settings unreadable'     => [['--host-id=7', '--profile=node_disk', '--url=https://exporter.example/metrics'], ['CACTI_FIXTURE_DB' => 'broken'], 1, '', "Exporter configuration save failed; transactional local settings are required.\n"],
]);

test('configure_amd_smi.php configures and removes the local AMD-SMI provider of a device', function () {
	$node   = (string) gethostname();
	$binary = (string) realpath(PHP_BINARY);

	[$status, $output, $error] = exporter_command(['cli/configure_amd_smi.php', '--host-id=7', "--binary=$binary", "--node=$node", '--schema=rocm-7.1.0', '--max-devices=4', '--timeout-ms=500']);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and($output)->toContain('AMD-SMI local provider configured.')
		->and(json_decode(exporter_command_settings($output)[0]['value'], true))->toBe(['binary' => $binary, 'node' => $node, 'schema' => 'rocm-7.1.0', 'max_devices' => 4, 'timeout_ms' => 500]);

	[$status, $output, $error] = exporter_command(['cli/configure_amd_smi.php', '--host-id=7', '--remove']);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and($output)->toContain('AMD-SMI configuration removed;')
		->and(exporter_command_settings($output))->toBe([]);
});

test('configure_amd_smi.php answers version and help, and refuses what it cannot use', function (array $words, array $environment, int $status, string $out, string $err) {
	$node   = (string) gethostname();
	$binary = (string) realpath(PHP_BINARY);
	$words  = array_map(static fn (string $word) : string => str_replace(['{binary}', '{node}'], [$binary, $node], $word), $words);

	[$code, $output, $error] = exporter_command(['cli/configure_amd_smi.php', ...$words], $environment);

	expect($code)->toBe($status)
		->and(str_starts_with($output, $out))->toBeTrue()
		->and($error)->toBe($err);
})->with([
	'version'              => [['-V'], [], 0, 'Cacti AMD-SMI Configuration Utility, Version 1.3.0, 2004-2026', ''],
	'help'                 => [['--help'], [], 0, 'Configure read-only AMD-SMI on this collector node only.', ''],
	'an unknown option'    => [['--bogus'], [], 1, '', "Invalid or repeated option. Use --help.\n"],
	'remove twice'         => [['--remove', '--remove'], [], 1, '', "Invalid or repeated option. Use --help.\n"],
	'a repeated option'    => [['--host-id=7', '--host-id=7'], [], 1, '', "Repeated option.\n"],
	'no host'              => [['--remove'], [], 1, '', "A valid --host-id is required.\n"],
	'a host ID too large'  => [['--host-id=2147483648', '--remove'], [], 1, '', "A valid --host-id is required.\n"],
	'no collector'         => [['--host-id=7', '--remove'], ['CACTI_FIXTURE_POLLER' => 'none'], 1, '', "Collector identity is unavailable.\n"],
	'a device elsewhere'   => [['--host-id=8', '--remove'], [], 1, '', "Device must belong to this collector.\n"],
	'remove and an option' => [['--host-id=7', '--remove', '--node={node}'], [], 1, '', "--remove accepts only --host-id.\n"],
	'remove not saved'     => [['--host-id=7', '--remove'], ['CACTI_FIXTURE_DB' => 'none'], 1, '', "AMD-SMI configuration removal failed.\n"],
	'a relative binary'    => [['--host-id=7', '--binary=amd-smi', '--node={node}', '--schema=rocm-7.1.0'], [], 1, '', "Invalid executable path, device limit, or command timeout.\n"],
	'too many devices'     => [['--host-id=7', '--binary={binary}', '--max-devices=9', '--node={node}', '--schema=rocm-7.1.0'], [], 1, '', "Invalid executable path, device limit, or command timeout.\n"],
	'a timeout too long'   => [['--host-id=7', '--binary={binary}', '--timeout-ms=800', '--node={node}', '--schema=rocm-7.1.0'], [], 1, '', "Invalid executable path, device limit, or command timeout.\n"],
	'another schema'       => [['--host-id=7', '--binary={binary}', '--node={node}', '--schema=rocm-6.0.0'], [], 1, '', "Device hostname and --node must exactly match this machine's hostname; use an absolute executable and the supported schema.\n"],
	'another node'         => [['--host-id=7', '--binary={binary}', '--node=other', '--schema=rocm-7.1.0'], [], 1, '', "Device hostname and --node must exactly match this machine's hostname; use an absolute executable and the supported schema.\n"],
	'save not confirmed'   => [['--host-id=7', '--binary={binary}', '--node={node}', '--schema=rocm-7.1.0'], ['CACTI_FIXTURE_DB' => 'none'], 1, '', "AMD-SMI configuration save was not confirmed.\n"],
]);

test('the exporter script-server scripts answer from the command line, with nothing to report for a device without an endpoint', function (string $script, array $arguments, string $answer) {
	[$status, $output, $error] = exporter_command([$script, ...$arguments]);

	// there is no endpoint to read for the device, so the script has no index to print
	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and(explode("\n", $output)[0])->toBe($answer);
})->with([
	'gpu'                  => ['scripts/ss_gpu_exporter.php', ['7', 'nvidia', 'index'], ''],
	'host'                 => ['scripts/ss_host_exporter.php', ['7', 'node_disk', 'num_indexes'], '0'],
	'infiniband'           => ['scripts/ss_infiniband_exporter.php', ['7', 'local_ib', 'num_indexes'], '0'],
	'amd-smi'              => ['scripts/ss_amd_smi.php', ['7', 'index'], ''],
	'a host that is no ID' => ['scripts/ss_gpu_exporter.php', ['seven', 'nvidia', 'num_indexes'], '0'],
]);

test('the InfiniBand collector prints the snapshot it read, and fails without printing a partial one', function () {
	[$status, $output, $error] = exporter_command(['cli/collect_infiniband.php'], ['CACTI_FIXTURE_INFINIBAND' => 'ok']);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and(str_starts_with($output, "# TYPE fixture gauge\n"))->toBeTrue()
		->and(str_contains($output, "# EOF\n"))->toBeTrue();

	[$status, $output, $error] = exporter_command(['cli/collect_infiniband.php'], ['CACTI_FIXTURE_INFINIBAND' => 'fail']);

	expect($status)->toBe(1)
		->and($error)->toBe("InfiniBand collection failed; do not publish this snapshot.\n")
		->and(str_contains($output, '# TYPE'))->toBeFalse();

	[$status, $output, $error] = exporter_command(['cli/collect_infiniband.php', '--unknown']);

	expect($status)->toBe(1)
		->and($error)->toBe("Usage: php collect_infiniband.php > snapshot.prom\n");
});

test('the InfiniBand collector answers version and help on a node without Cacti', function (string $flag, string $expected) {
	[$status, $output, $error] = exporter_command(['cli/collect_infiniband.php', $flag]);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and(str_starts_with($output, $expected))->toBeTrue();
})->with([
	['--version', 'Cacti InfiniBand Collector, Version '],
	['-h', 'Read the InfiniBand counters of this Linux node'],
]);

/**
 * Serve one metrics body to up to three requests on a loopback port.
 *
 * @return array{0: resource, 1: string} the server process and the URL of its endpoint
 */
function exporter_command_endpoint(string $body) : array {
	$code = '$s = stream_socket_server("tcp://127.0.0.1:0"); print stream_socket_get_name($s, false) . "\n";'
		. 'for ($i = 0; $i < 3; $i++) { $c = @stream_socket_accept($s, 10); if (!$c) { break; }'
		. 'while (($l = fgets($c)) !== false && trim($l) !== "") {}'
		. 'fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen(' . var_export($body, true) . ') . "\r\n\r\n" . ' . var_export($body, true) . '); fclose($c); }';
	$process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
	$address = trim((string) fgets($pipes[1]));
	// the pipe stays open for the life of the process, which the caller ends
	$GLOBALS['exporter_command_pipes'][(int) $process] = $pipes[1];

	return [$process, 'http://' . $address . '/metrics'];
}

function exporter_command_endpoint_stop($process) : void {
	proc_terminate($process, 9);
	fclose($GLOBALS['exporter_command_pipes'][(int) $process]);
	proc_close($process);
}

test('the exporter script-server scripts read the endpoint saved for the device and answer from what it serves', function (string $script, array $arguments, string $setting, string $body, string $expected) {
	[$server, $url] = exporter_command_endpoint($body);

	try {
		$saved                     = [$setting => json_encode(['url' => $url, 'allow_http' => true], JSON_UNESCAPED_SLASHES)];
		[$status, $output, $error] = exporter_command([$script, ...$arguments], ['CACTI_FIXTURE_SETTINGS' => json_encode($saved, JSON_THROW_ON_ERROR)]);
	} finally {
		exporter_command_endpoint_stop($server);
	}

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and(explode("\n", $output)[0])->toBe($expected);
})->with(function () {
	$gpu  = hash('sha256', "node-a\0GPU-a");
	$disk = hash('sha256', 'node_disk:eui.0123456789abcdef');
	$ib   = hash('sha256', 'infiniband:0011223344556677:1');
	$port = '{guid="0011223344556677",port="1"}';

	return [
		'gpu'        => ['scripts/ss_gpu_exporter.php', ['7', 'nvidia', 'query', 'utilization'], 'path_gpu_exporter_7_nvidia', "DCGM_FI_DEV_GPU_UTIL{UUID=\"GPU-a\",Hostname=\"node-a\",modelName=\"NVIDIA H100\"} 42\n", $gpu . '!42'],
		'host'       => ['scripts/ss_host_exporter.php', ['7', 'node_disk', 'query', 'read_ops'], 'path_host_exporter_7_node_disk', "node_disk_info{device=\"nvme0n1\",wwn=\"eui.0123456789abcdef\",model=\"m\",serial=\"s\"} 1\nnode_disk_reads_completed_total{device=\"nvme0n1\"} 1000\n", $disk . '!1000'],
		'infiniband' => ['scripts/ss_infiniband_exporter.php', ['7', 'local_ib', 'query', 'tx_packets'], 'path_ib_exporter_7_local_ib', 'cacti_infiniband_port_info{guid="0011223344556677",port="1",device="mlx5_0",link_layer="InfiniBand",node_type="CA"} 1' . "\ncacti_infiniband_collected_seconds$port " . time() . "\ncacti_infiniband_tx_packets_total$port 7\n", $ib . '!7'],
	];
});

test('the exporter script-server scripts do not fetch the endpoint saved for a device that another collector owns', function (string $script, array $arguments, string $setting) {
	[$server, $url] = exporter_command_endpoint("DCGM_FI_DEV_GPU_UTIL{UUID=\"GPU-a\",Hostname=\"node-a\"} 42\n");

	try {
		// host 8 belongs to collector 2 in the fixture, and a copied setting does not change that
		$saved                     = [$setting => json_encode(['url' => $url, 'allow_http' => true], JSON_UNESCAPED_SLASHES)];
		[$status, $output, $error] = exporter_command([$script, ...$arguments], ['CACTI_FIXTURE_SETTINGS' => json_encode($saved, JSON_THROW_ON_ERROR)]);
		// the first connection that the server accepts would be the script, if it had fetched
		$marker = stream_socket_client(substr($url, 7, -8), $code, $message, 5);
		fwrite($marker, "GET / HTTP/1.1\r\n\r\n");
		$served = fread($marker, 8192);
		fclose($marker);
	} finally {
		exporter_command_endpoint_stop($server);
	}

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and(explode("\n", $output)[0])->toBe('0')
		// only the marker connection was served: the body was not fetched earlier and is whole here
		->and($served)->toContain('42');
})->with([
	'gpu' => ['scripts/ss_gpu_exporter.php', ['8', 'nvidia', 'num_indexes'], 'path_gpu_exporter_8_nvidia'],
]);

test('the InfiniBand collector refuses to run outside the command line without printing a snapshot', function () {
	[$status, $output, $error] = exporter_command(['cli/collect_infiniband.php'], ['CACTI_FIXTURE_SAPI' => 'web', 'CACTI_FIXTURE_INFINIBAND' => 'ok']);

	expect($status)->toBe(1)
		->and(explode("\n", $output)[0])->toBe('HTTP 403')
		->and($error)->toBe('');
});

test('the InfiniBand collector fails when its output cannot be written, rather than ending with a partial snapshot', function () {
	if (!file_exists('/dev/full')) {
		$this->markTestSkipped('A device that refuses every write is needed.');
	}
	[$status, , $error] = exporter_command(['cli/collect_infiniband.php'], ['CACTI_FIXTURE_INFINIBAND' => 'ok', 'CACTI_FIXTURE_DUMP' => '0'], '/dev/full');

	expect($status)->toBe(1)
		->and($error)->toContain("InfiniBand collection failed; do not publish this snapshot.\n");
});

test('the exporter configuration command refuses an endpoint that cannot be stored as JSON and saves nothing', function () {
	[$status, $output, $error] = exporter_command(['cli/configure_host_exporter.php', '--host-id=7', '--profile=node_disk', "--url=https://exporter.example/metrics/\xFF"]);

	expect($status)->toBe(1)
		->and($error)->toBe("Serialized exporter configuration exceeds the supported size or encoding.\n")
		->and(exporter_command_settings($output))->toBe([]);
});

test('the exporter configuration command reports a save that could not be committed, and that the rollback also failed', function () {
	[$status, $output, $error] = exporter_command(['cli/configure_host_exporter.php', '--host-id=7', '--profile=node_disk', '--url=https://exporter.example/metrics'], ['CACTI_FIXTURE_DB' => 'failing']);

	expect($status)->toBe(1)
		->and($error)->toBe("LOG: ERROR: Exporter setting rollback failed; check local database state.\nExporter configuration save failed; transactional local settings are required.\n");
});
