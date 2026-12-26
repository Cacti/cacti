#!/usr/bin/env php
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

/*
 * Run Pest test files in parallel with one PHP process per file so files that
 * declare global stubs or mutate process state stay isolated from each other.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$testsDir = dirname(__DIR__);
$suite    = 'Unit';
$jobs     = 0;
$extra    = [];

for ($i = 1; $i < $argc; $i++) {
	$arg = $argv[$i];
	if (str_starts_with($arg, '--suite=')) {
		$suite = substr($arg, 8);
	} elseif ($arg === '--suite' && isset($argv[$i + 1])) {
		$suite = $argv[++$i];
	} elseif (str_starts_with($arg, '--jobs=')) {
		$jobs = max(1, (int) substr($arg, 7));
	} elseif ($arg === '--jobs' && isset($argv[$i + 1])) {
		$jobs = max(1, (int) $argv[++$i]);
	} else {
		$extra[] = $arg;
	}
}

if ($jobs === 0) {
	$jobs = 8;
	if (is_readable('/proc/cpuinfo')) {
		$matches = [];
		preg_match_all('/^processor\s*:/m', (string) file_get_contents('/proc/cpuinfo'), $matches);
		if (!empty($matches[0])) {
			$jobs = count($matches[0]);
		}
	} elseif (PHP_OS_FAMILY === 'Darwin') {
		$ncpu = (int) trim((string) shell_exec('sysctl -n hw.ncpu 2>/dev/null'));
		if ($ncpu > 0) {
			$jobs = $ncpu;
		}
	}
}

$suiteDir = $testsDir . '/' . $suite;
if (!is_dir($suiteDir)) {
	fwrite(STDERR, "Suite directory not found: $suiteDir\n");
	exit(1);
}

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($suiteDir, FilesystemIterator::SKIP_DOTS));
$files    = [];
foreach ($iterator as $file) {
	if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
		$files[] = substr($file->getPathname(), strlen($testsDir) + 1);
	}
}

if ($files === []) {
	fwrite(STDERR, "No test files found in $suiteDir\n");
	exit(1);
}

sort($files, SORT_STRING);

$total   = count($files);
$pestBin = $testsDir . '/vendor/bin/pest';
$start   = microtime(true);
$running = [];
$failed  = [];
$passed  = 0;
$index   = 0;

$launch = static function (string $file) use ($testsDir, $pestBin, $extra) : array {
	$cmd = array_merge(
		[PHP_BINARY, $pestBin, '--configuration=phpunit.xml', '--colors=never', $file],
		$extra
	);
	$process = proc_open(
		$cmd,
		[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
		$pipes,
		$testsDir
	);
	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);

	return [
		'file'    => $file,
		'process' => $process,
		'stdout'  => $pipes[1],
		'stderr'  => $pipes[2],
		'out'     => '',
		'err'     => '',
	];
};

while ($index < $total || !empty($running)) {
	while ($index < $total && count($running) < $jobs) {
		$running[] = $launch($files[$index++]);
	}

	foreach ($running as $key => &$job) {
		$job['out'] .= stream_get_contents($job['stdout']);
		$job['err'] .= stream_get_contents($job['stderr']);
		$status      = proc_get_status($job['process']);

		if (!$status['running']) {
			$job['out'] .= stream_get_contents($job['stdout']);
			$job['err'] .= stream_get_contents($job['stderr']);
			fclose($job['stdout']);
			fclose($job['stderr']);

			// On PHP 8.2 proc_get_status() can reap the child, leaving
			// proc_close() with -1 even when the worker exited normally.
			$closed = proc_close($job['process']);
			$code   = $status['exitcode'] >= 0 ? $status['exitcode'] : $closed;

			if ($code === 0) {
				$passed++;
			} else {
				$failed[] = [$job['file'], $code, $job['out'] . $job['err']];
				fwrite(STDOUT, "FAIL {$job['file']} (exit $code)\n");
			}
			unset($running[$key]);
		}
	}
	unset($job);

	if (!empty($running)) {
		usleep(10000);
	}
}

$elapsed = round(microtime(true) - $start, 2);
fwrite(STDOUT, sprintf("\nFiles: %d passed, %d failed (%d total) in %.2fs (%d workers)\n", $passed, count($failed), $total, $elapsed, $jobs));

if (!empty($failed)) {
	foreach ($failed as [$file, $code, $output]) {
		fwrite(STDOUT, "\n=== $file (exit $code) ===\n$output\n");
	}
	exit(1);
}

exit(0);
