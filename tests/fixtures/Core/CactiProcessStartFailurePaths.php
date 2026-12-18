<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\ProcessStartProbe;

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['cacti_process_start_probe'] = [];

function function_exists(string $function) : bool {
	return $GLOBALS['cacti_process_start_probe']['functions'][$function] ?? \function_exists($function);
}

function tempnam(string $directory, string $prefix) : string|false {
	return array_key_exists('tempnam', $GLOBALS['cacti_process_start_probe'])
		? $GLOBALS['cacti_process_start_probe']['tempnam']
		: \tempnam($directory, $prefix);
}

function fopen(string $filename, string $mode) : mixed {
	return array_key_exists('fopen', $GLOBALS['cacti_process_start_probe'])
		? $GLOBALS['cacti_process_start_probe']['fopen']
		: \fopen($filename, $mode);
}

\cacti_fixture_source_method(dirname(__DIR__, 3) . '/lib/CactiProcess.php', 'start', __NAMESPACE__, 'CactiProcessStartProbe', 'public static bool $use_files = false;');

function cacti_process_start_attempt(string $failure) : array {
	CactiProcessStartProbe::$use_files = $failure !== 'proc_open';
	$temporary                         = null;
	$GLOBALS['cacti_process_start_probe'] = [];

	switch ($failure) {
		case 'proc_open':
			$GLOBALS['cacti_process_start_probe']['functions'] = ['proc_open' => false];

			break;
		case 'tempnam':
			$GLOBALS['cacti_process_start_probe']['tempnam'] = false;

			break;
		case 'fopen':
			$temporary = \tempnam(sys_get_temp_dir(), 'cacti-process-start-probe-');

			if ($temporary === false) {
				throw new \RuntimeException('Cannot create a disposable output file');
			}

			$GLOBALS['cacti_process_start_probe'] = ['tempnam' => $temporary, 'fopen' => false];

			break;
		default:
			throw new \InvalidArgumentException('Unknown process start failure');
	}

	$pipes = [];
	$files = [];
	$result = CactiProcessStartProbe::start([], [], null, false, $pipes, $files);

	if ($temporary !== null && is_file($temporary)) {
		\unlink($temporary);
	}

	return [$result, $pipes, $files];
}

function cacti_process_start_failures() : void {
	foreach ([
		'proc_open' => [null, [], []],
		'tempnam'   => [null, [], []],
	] as $failure => $expected) {
		if (cacti_process_start_attempt($failure) !== $expected) {
			throw new \RuntimeException('CactiProcess did not refuse the ' . $failure . ' failure');
		}
	}

	[$result, $pipes, $files] = cacti_process_start_attempt('fopen');

	if ($result !== null || $pipes !== [] || count($files) !== 1 || !str_starts_with(basename($files[0]), 'cacti-process-start-probe-')) {
		throw new \RuntimeException('CactiProcess did not report the failed output stream');
	}

	print "PASS: CactiProcess refuses process and output stream setup failures\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	cacti_process_start_failures();
}
