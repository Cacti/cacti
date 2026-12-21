<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);
require_once dirname(__DIR__, 4) . '/lib/infiniband_sysfs.php';
require_once dirname(__DIR__, 4) . '/lib/infiniband_exporter.php';

function ib_fixture_tree(): string {
	$root = sys_get_temp_dir() . '/cacti-ib-' . bin2hex(random_bytes(8));
	mkdir($root . '/mlx5_0/ports/1/counters', 0700, true);

	foreach (['node_guid' => '0011:2233:4455:6677', 'node_type' => '1: CA'] as $key => $value) {
		file_put_contents($root . '/mlx5_0/' . $key, $value);
	}

	foreach (['link_layer' => 'InfiniBand', 'state' => '4: ACTIVE', 'phys_state' => '5: LinkUp', 'counters/port_xmit_data' => '100', 'counters/port_rcv_data' => '0', 'counters/port_xmit_wait' => '12'] as $key => $value) {
		file_put_contents($root . '/mlx5_0/ports/1/' . $key, $value);
	}

	return $root;
}
function ib_fixture_remove(string $root): void {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}
	rmdir($root);
}

test('InfiniBand sysfs snapshots bind GUID plus port and convert octet quarters once', function () {
	$root = ib_fixture_tree();

	try {
		$text = infiniband_sysfs_collect($root, 2000);
		$rows = infiniband_exporter_parse($text, 'local_ib', 2000);
		expect(count($rows))->toBe(1);
		$row = array_values($rows)[0];
		expect($row['identity'])->toBe('0011223344556677:1');
		expect($row['state'])->toBe('4');
		expect($row['physical_state'])->toBe('5');
		expect($row['tx_bytes'])->toBe('400');
		expect($row['rx_bytes'])->toBe('0');
		expect($row['tx_wait'])->toBe('12');
		expect($row['rx_errors'])->toBe('U');
		rename($root . '/mlx5_0', $root . '/mlx5_9');
		expect(array_keys(infiniband_exporter_parse(infiniband_sysfs_collect($root, 2000), 'local_ib', 2000)))->toBe(array_keys($rows));
		file_put_contents($root . '/mlx5_9/node_guid', '0011:2233:4455:6688');
		expect(array_keys(infiniband_exporter_parse(infiniband_sysfs_collect($root, 2000), 'local_ib', 2000)))->not->toBe(array_keys($rows));
	} finally {
		ib_fixture_remove($root);
	}
});

test('InfiniBand counters preserve large integers and reject malformed or unavailable values', function () {
	$root = ib_fixture_tree();

	try {
		$path = $root . '/mlx5_0/ports/1/counters/port_xmit_data';
		file_put_contents($path, '18446744073709551615');
		$row = array_values(infiniband_exporter_parse(infiniband_sysfs_collect($root, 2000), 'local_ib', 2000))[0];
		expect($row['tx_bytes'])->toBe('73786976294838206460');
		$text = infiniband_sysfs_collect($root, 2000);
		$text = str_replace('73786976294838206460', '7.378697629483820646e19', $text);
		expect(array_values(infiniband_exporter_parse($text, 'local_ib', 2000))[0]['tx_bytes'])->toBe('73786976294838206460');
		$text = str_replace('7.378697629483820646e19', '73786976294838206461', $text);
		expect(array_values(infiniband_exporter_parse($text, 'local_ib', 2000))[0]['tx_bytes'])->toBe('U');

		foreach (['-1', 'NaN', '1.5', '18446744073709551616', ''] as $bad) {
			file_put_contents($path, $bad);
			$row = array_values(infiniband_exporter_parse(infiniband_sysfs_collect($root, 2000), 'local_ib', 2000))[0];
			expect($row['tx_bytes'])->toBe('U');
		}
	} finally {
		ib_fixture_remove($root);
	}
});

test('InfiniBand collection excludes RoCE switch nodes missing identities and duplicate GUIDs', function () {
	$root = ib_fixture_tree();

	try {
		foreach ([['ports/1/link_layer', 'Ethernet'], ['node_type', '2: switch'], ['node_guid', '0000:0000:0000:0000']] as [$path, $value]) {
			$old = file_get_contents($root . '/mlx5_0/' . $path);
			file_put_contents($root . '/mlx5_0/' . $path, $value);
			expect(infiniband_sysfs_collect($root, 2000))->toBe('');
			file_put_contents($root . '/mlx5_0/' . $path, $old);
		}
		$text = infiniband_sysfs_collect($root, 2000);
		expect(infiniband_exporter_parse($text . $text, 'local_ib', 2000))->toBe([]);
		expect(infiniband_exporter_parse(str_replace('mlx5_0', 'mlx5_9', $text) . $text, 'local_ib', 2000))->toBe([]);
	} finally {
		ib_fixture_remove($root);
	}
});

test('InfiniBand stale future partial and duplicate snapshots fail closed without zero fill', function () {
	$root = ib_fixture_tree();

	try {
		$text = infiniband_sysfs_collect($root, 2000);
		expect(infiniband_exporter_parse($text, 'local_ib', 2061))->toBe([]);
		expect(infiniband_exporter_parse($text, 'local_ib', 1994))->toBe([]);
		expect(infiniband_exporter_parse(preg_replace('/^cacti_infiniband_collected_seconds.*\n/m', '', $text), 'local_ib', 2000))->toBe([]);
		$bad = preg_replace('/(cacti_infiniband_state\{[^\n]+\}) 4/', '$1 0', $text);
		$row = array_values(infiniband_exporter_parse($bad, 'local_ib', 2000))[0];
		expect($row['state'])->toBe('U');
		$line = array_values(preg_grep('/^cacti_infiniband_tx_bytes_total/', explode("\n", $text)))[0];
		$row  = array_values(infiniband_exporter_parse($text . $line . "\n", 'local_ib', 2000))[0];
		expect($row['tx_bytes'])->toBe('U');
		expect(infiniband_exporter_parse('', 'local_ib', 2000))->toBe([]);
	} finally {
		ib_fixture_remove($root);
	}
});

test('InfiniBand discovery keeps distinct ports and rejects duplicate GUID mappings', function () {
	$root = ib_fixture_tree();

	try {
		mkdir($root . '/mlx5_0/ports/2/counters', 0700, true);
		file_put_contents($root . '/mlx5_0/ports/2/link_layer', 'InfiniBand');
		file_put_contents($root . '/mlx5_0/ports/2/state', '1: DOWN');
		$rows = infiniband_exporter_parse(infiniband_sysfs_collect($root, 2000), 'local_ib', 2000);
		expect(count($rows))->toBe(2);
		expect(array_column($rows, 'identity'))->toContain('0011223344556677:1', '0011223344556677:2');
		symlink($root . '/mlx5_0', $root . '/mlx5_9');
		expect(infiniband_sysfs_collect($root, 2000))->toBe('');
		unlink($root . '/mlx5_9');
		unlink($root . '/mlx5_0/ports/2/state');
		unlink($root . '/mlx5_0/ports/2/link_layer');
		rmdir($root . '/mlx5_0/ports/2/counters');
		rmdir($root . '/mlx5_0/ports/2');
		expect(count(infiniband_exporter_parse(infiniband_sysfs_collect($root, 2000), 'local_ib', 2000)))->toBe(1);
	} finally {
		ib_fixture_remove($root);
	}
});

test('InfiniBand device replacement during collection discards the incomplete snapshot', function () {
	$root = ib_fixture_tree();

	try {
		$calls = 0;
		$read  = static function (string $path) use ($root, &$calls): ?string {
			$calls++;
			$value = infiniband_sysfs_scalar($path);

			if (str_ends_with($path, '/counters/port_xmit_data')) {
				file_put_contents($root . '/mlx5_0/node_guid', '0011:2233:4455:6688');
			}

			return $value;
		};
		expect(infiniband_sysfs_collect($root, 2000, $read))->toBe('');
		expect($calls)->toBeGreaterThan(10)->toBeLessThanOrEqual(22);
	} finally {
		ib_fixture_remove($root);
	}
});

test('InfiniBand script-server dispatch preserves zeros and rejects malformed indices before I/O', function () {
	$called_by_script_server = true;
	require_once dirname(__DIR__, 4) . '/scripts/ss_infiniband_exporter.php';
	$root = ib_fixture_tree();

	try {
		$rows   = infiniband_exporter_parse(infiniband_sysfs_collect($root, 2000), 'local_ib', 2000);
		$index  = array_key_first($rows);
		$calls  = 0;
		$reader = static function () use ($rows, &$calls): array {
			$calls++;

			return $rows;
		};
		expect(ss_infiniband_exporter(1, 'local_ib', 'get', 'rx_bytes', $index, $reader))->toBe('0');
		expect(ss_infiniband_exporter(1, 'local_ib', 'get', 'rx_errors', $index, $reader))->toBe('U');
		expect(ss_infiniband_exporter(1, 'local_ib', 'num_indexes', '', '', $reader))->toBe(1);
		$before = $calls;
		expect(ss_infiniband_exporter(1, 'local_ib', 'get', 'rx_bytes', 'mlx5_0:1', $reader))->toBe('U');
		expect(ss_infiniband_exporter(1, 'local_ib', 'get', 'not_a_field', $index, $reader))->toBe('U');
		expect($calls)->toBe($before);
		expect(infiniband_exporter_parse("node_infiniband_state_id{device=\"mlx5_0\",port=\"1\"} 4\n", 'local_ib', 2000))->toBe([]);
	} finally {
		ib_fixture_remove($root);
	}
});

test('InfiniBand endpoint setup polling and native acceptance use collector-local path settings', function () {
	$root = dirname(__DIR__, 4);

	foreach (['cli/configure_infiniband_exporter.php', 'scripts/ss_infiniband_exporter.php', 'tests/fixtures/infiniband_native_acceptance.php'] as $file) {
		$source = file_get_contents($root . '/' . $file);
		expect($source)->toContain("'path_ib_exporter_'");
		expect($source)->not->toContain("'ib_exporter_'");
	}
	$keys   = [];
	$lookup = static function (string $key, int $id) use (&$keys): array {
		$keys[] = [$key, $id];

		return ['poller_id' => 3, 'value' => '{"url":"https://fixture.invalid/metrics"}'];
	};
	expect(cacti_exporter_configuration(42, 'local_ib', 3, 'path_ib_exporter_', $lookup))->toBe(['url' => 'https://fixture.invalid/metrics']);
	expect($keys)->toBe([['path_ib_exporter_42_local_ib', 42]]);
	expect(cacti_exporter_configuration(42, 'local_ib', 2, 'path_ib_exporter_', $lookup))->toBeNull();
});

test('the InfiniBand collector answers every spelling of version and help without Cacti', function (string $flag, string $expected) {
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 4) . '/cli/collect_infiniband.php') . ' ' . $flag, $output, $status);

	expect($status)->toBe(0)
		->and($output[0])->toStartWith($expected);
})->with([
	['--version', 'Cacti InfiniBand Collector, Version '], ['-v', 'Cacti InfiniBand Collector, Version '], ['-V', 'Cacti InfiniBand Collector, Version '],
	['--help', 'Read the InfiniBand counters'], ['-h', 'Read the InfiniBand counters'], ['-H', 'Read the InfiniBand counters'],
]);

test('cli/collect_infiniband.php names development, beta and release versions as Cacti does', function (string $stored, string $shown) {
	$root = sys_get_temp_dir() . '/cacti-version-' . bin2hex(random_bytes(6));
	mkdir($root . '/cli', 0700, true);
	mkdir($root . '/include');

	try {
		copy(dirname(__DIR__, 4) . '/cli/collect_infiniband.php', $root . '/cli/collect_infiniband.php');
		file_put_contents($root . '/include/cacti_version', $stored . "\n");
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/cli/collect_infiniband.php') . ' --version', $output, $status);
	} finally {
		array_map(unlink(...), glob($root . '/*/*') ?: []);
		rmdir($root . '/cli');
		rmdir($root . '/include');
		rmdir($root);
	}

	expect($status)->toBe(0)
		->and($output)->toBe(['Cacti InfiniBand Collector, Version ' . $shown]);
})->with([['1.3.0.-1', '1.3.0 - Dev'], ['1.3.0.2', '1.3.0 - Beta 2'], ['1.3.0', '1.3.0']]);
