<?php

// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Prepended to every PHP process of tests/tools/run_console_coverage.sh: Pest,
 * the bin/cacti and legacy script children of the CLI tests, and the scripts
 * the console integration tests run. Each process records the console
 * component and the scripts that use it, and writes its own report.
 */
if (PHP_SAPI === 'cli' && getenv('CACTI_CONSOLE_COVERAGE')) {
	if (!function_exists('xdebug_set_filter')) {
		throw new RuntimeException('Console coverage needs Xdebug; set CACTI_PR_XDEBUG_EXTENSION or load it in php.ini.');
	}

	$root = dirname(__DIR__, 2);
	xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [
		$root . '/lib/Console/',
		$root . '/lib/Process/',
		$root . '/lib/CactiFinder.php',
		$root . '/lib/CactiFilesystem.php',
		$root . '/lib/CactiMd5FileFinder.php',
		$root . '/lib/CactiPath.php',
		$root . '/bin/cacti',
		$root . '/cli/',
		$root . '/poller.php',
	]);
	$directory = getenv('CACTI_CONSOLE_NATIVE_COVERAGE');

	if ($directory !== false && $directory !== '') {
		putenv('CACTI_COVERAGE_FILE=' . $directory . '/console-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.json');
	}
	require __DIR__ . '/FixtureCoverage.php';
}
