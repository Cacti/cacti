<?php
/*
 * Copyright (C) 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Symfony\Component\Process\Process;

test('quiet removal deletes only confirmed device IDs from the preview', function () {
	if (getenv('CACTI_DEVICE_REMOVE_TEST') !== '1') {
		$this->markTestSkipped('Requires a disposable Cacti installation and CACTI_DEVICE_REMOVE_TEST=1.');
	}

	$root = dirname(__DIR__, 2);
	$run  = static function (string $script, string ...$args) use ($root) : Process {
		$process = new Process([PHP_BINARY, "$root/cli/$script.php", ...$args], $root, ['CACTI_TEST_BOOTSTRAP' => '0']);
		$process->run();

		return $process;
	};

	$label = 'test-remove-' . bin2hex(random_bytes(8));
	$ids   = [];

	try {
		foreach (['one', 'two', 'control'] as $suffix) {
			$name   = "$label-$suffix";
			$result = $run('add_device', "--description=$name", "--ip=$name.invalid", '--template=0', '--version=0', '--avail=none', '--disable=1');
			expect($result->getExitCode())->toBe(0);
			expect(preg_match('/new device-id: \((\d+)\)/', $result->getOutput(), $matches))->toBe(1);
			$ids[$suffix] = $matches[1];
		}

		$selector = '--id=' . $ids['one'] . ',' . $ids['two'];
		$preview  = $run('remove_device', $selector);
		expect($preview->getExitCode())->toBe(0);
		expect($preview->getOutput())->toContain("$label-one", "$label-two")->not->toContain("$label-control");

		$invalid = $run('remove_device', $selector . ',bad', '--quiet', '--confirm');
		expect($invalid->getExitCode())->toBe(1);
		expect($run('remove_device', $selector)->getOutput())->toContain("$label-one", "$label-two");

		$removed = $run('remove_device', $selector, '--quiet', '--confirm');
		expect($removed->getExitCode())->toBe(0);
		expect($removed->getOutput())->toContain('Success - removed device-ids:');
		$remaining = $run('remove_device', "--description=$label");
		expect($remaining->getOutput())->toContain("$label-control")->not->toContain("$label-one", "$label-two");
	} finally {
		if ($ids) {
			$run('remove_device', '--id=' . implode(',', $ids), '--quiet', '--confirm');
		}
	}
});
