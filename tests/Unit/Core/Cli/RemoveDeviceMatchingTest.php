<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

function runRemoveDeviceCommand(array $arguments) : array {
	$fixture = <<<'PHP'
$source = file_get_contents($argv[1]);
$_SERVER['argv'] = array_merge(array('remove_device.php'), array_slice($argv, 2));
$config = array('poller_id' => 1);
function cacti_sizeof($value) { return count($value); }
function db_fetch_assoc($sql) {
	return array(
		array('id' => 1, 'hostname' => '1.2.3.4', 'description' => 'router.1'),
		array('id' => 2, 'hostname' => '1.2.3.5', 'description' => 'routerX1'),
		array('id' => 3, 'hostname' => '1x2x3x4', 'description' => 'router.10'),
		array('id' => 4, 'hostname' => '11.2.3.4', 'description' => 'site/router'),
		array('id' => 5, 'hostname' => '1.2.3.40', 'description' => 'edge'),
		array('id' => 8, 'hostname' => 'dup.example.net', 'description' => 'dup-router'),
		array('id' => 7, 'hostname' => 'dup.example.net', 'description' => 'dup-router'),
	);
}
function db_fetch_assoc_prepared($sql, $params = array()) {
	return array_values(array_filter(db_fetch_assoc($sql), function ($device) use ($params) {
		return in_array($device['id'], $params);
	}));
}
function api_device_remove_multi($ids) { print 'REMOVED:' . json_encode($ids) . PHP_EOL; }
function is_error_message() { return false; }
function cacti_log($message, $echo, $subsystem) {}
function get_cacti_cli_version() { return 'test'; }
define('COPYRIGHT_YEARS', 'test');
eval(substr($source, strpos($source, '/* switch to main database for cli')));
PHP;

	$command = array_merge(
		[PHP_BINARY, '-r', $fixture, dirname(__DIR__, 4) . '/cli/remove_device.php'],
		$arguments
	);
	$process = proc_open($command, [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	], $pipes);
	expect($process)->toBeResource();
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);
	expect($errors)->toBe('');

	return [$status, $output];
}

test('literal IP and description match exact devices', function (string $argument, string $expected) {
	[$status, $output] = runRemoveDeviceCommand([$argument, '--confirm']);

	expect($status)->toBe(0)
		->and($output)->toContain($expected);
})->with([
	'ip'                    => ['--ip=1.2.3.4', 'REMOVED:[1]'],
	'description with dot'  => ['--description=router.1', 'REMOVED:[1]'],
	'description with slash'=> ['--description=site/router', 'REMOVED:[4]'],
]);

test('literal substring does not match', function () {
	[$status, $output] = runRemoveDeviceCommand(['--description=router', '--confirm']);

	expect($status)->toBe(1)
		->and($output)->toContain('ERROR: Unable to find host')
		->and($output)->not->toContain('REMOVED:');
});

test('regex mode matches patterns for both selectors', function (array $arguments) {
	[$status, $output] = runRemoveDeviceCommand($arguments);

	expect($status)->toBe(0)
		->and($output)->toContain('REMOVED:[1,2]');
})->with([
	'ip regex'          => [['--regex', '--ip=^1\.2\.3\.[45]$', '--confirm']],
	'description regex' => [['--description=^router[.X]1$', '--regex', '--confirm']],
]);

test('multiple selectors retain their union', function () {
	[$status, $output] = runRemoveDeviceCommand(['--ip=1.2.3.4', '--description=routerX1', '--id=3', '--confirm']);

	expect($status)->toBe(0)
		->and($output)->toContain('REMOVED:[2,1,"3"]');
});

test('invalid regex stops before removal', function () {
	[$status, $output] = runRemoveDeviceCommand(['--regex', '--description=[', '--id=1', '--confirm']);

	expect($status)->toBe(1)
		->and($output)->toContain('ERROR: Invalid regular expression')
		->and($output)->not->toContain('REMOVED:');
});

test('duplicate exact labels list every device and require --id', function (array $arguments) {
	[$status, $output] = runRemoveDeviceCommand($arguments);

	expect($status)->toBe(1)
		->and($output)->toContain('matches 2 devices, use --id')
		->and($output)->toMatch('/^\s+7 \|/m')
		->and($output)->toMatch('/^\s+8 \|/m')
		->and($output)->not->toContain('REMOVED:');
})->with([
	'description preview' => [['--description=dup-router']],
	'description confirm' => [['--description=dup-router', '--confirm']],
	'ip preview'          => [['--ip=dup.example.net']],
	'ip confirm'          => [['--ip=dup.example.net', '--confirm']],
]);

test('explicit --id removes a single duplicate device', function () {
	[$status, $output] = runRemoveDeviceCommand(['--id=7', '--confirm']);

	expect($status)->toBe(0)
		->and($output)->toContain('REMOVED:["7"]');
});

test('preview does not remove devices', function () {
	[$status, $output] = runRemoveDeviceCommand(['--ip=1.2.3.4']);

	expect($status)->toBe(0)
		->and($output)->toContain('Please use --confirm')
		->and($output)->not->toContain('REMOVED:');
});

test('non-numeric --id is rejected', function (string $argument) {
	[$status, $output] = runRemoveDeviceCommand([$argument, '--confirm']);

	expect($status)->toBe(1)
		->and($output)->toContain('ERROR: Invalid device id')
		->and($output)->not->toContain('REMOVED:');
})->with([
	'semicolon' => ['--id=1;2'],
	'decimal'   => ['--id=7,1.5'],
]);
