<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * add_device.php hands the address to the SNMP and ping commands as their
 * target. An address those commands could read as an option, or one with
 * whitespace or a control character, ends the script with status 1 before
 * anything is written; an ordinary address still adds the device.
 */

/**
 * @return array{status: int, output: string}
 */
function add_device_cli_run(string ...$arguments) : array {
	$command = [PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/Cli/AddDeviceHostname.php', ...$arguments];
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);

	fclose($pipes[1]);

	return ['status' => proc_close($process), 'output' => rtrim($output)];
}

test('an address the commands could read as an option is refused and nothing is written', function (string $address) {
	foreach (['New', 'Existing'] as $description) {
		$result = add_device_cli_run('--description=' . $description, '--ip=' . $address, '--template=1');

		expect($result['status'])->toBe(1, $description)
			->and($result['output'])->toContain('ERROR: Invalid IP or hostname')
			->and($result['output'])->not->toContain('WRITE')
			->and($result['output'])->not->toContain('SAVE');
	}
})->with([
	'leading dash'      => ['-router.example'],
	'after a transport' => ['udp:-router.example'],
	'in brackets'       => ['[-router.example]'],
	'whitespace'        => ['router example'],
	'control character' => ["router.example\x01"],
]);

test('an ordinary address still adds the device', function (string $address) {
	$result = add_device_cli_run('--description=New', '--ip=' . $address, '--template=1');

	expect($result['status'])->toBe(0)
		->and($result['output'])->toContain('SAVE ["New","' . $address . '"]')
		->and($result['output'])->toContain('Success - new device-id: (9)')
		->and($result['output'])->not->toContain('WRITE');
})->with([
	'name'       => ['router.example'],
	'inner dash' => ['router-1.example'],
	'IPv4'       => ['192.0.2.1'],
	'IPv6'       => ['2001:db8::1'],
]);

test('an existing device is still updated with an ordinary address', function () {
	$result = add_device_cli_run('--description=Existing', '--ip=router.example', '--template=1');

	expect($result['status'])->toBe(1)
		->and($result['output'])->toContain('WRITE UPDATE host SET hostname = ?')
		->and($result['output'])->toContain('already exists');
});
