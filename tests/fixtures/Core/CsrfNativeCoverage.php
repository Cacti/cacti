<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Coverage runner for the native CSRF guard.  The guard's availability
 * branches exit, so every scenario runs in its own probe process; this runner
 * checks each outcome and merges the per-process coverage into one file.
 */

$arguments = ['-d', 'display_errors=stderr'];

if (getenv('CACTI_PR_XDEBUG_EXTENSION')) {
	$arguments = array_merge($arguments, ['-d', 'zend_extension=' . getenv('CACTI_PR_XDEBUG_EXTENSION')]);
}

$fixtures  = dirname(__DIR__);
$scenarios = [
	['CsrfNativeLibraryProbe.php', 'library', 0, 'PASS: csrf library'],
	['CsrfNativeLibraryProbe.php', 'auth-transition', 0, 'PASS: csrf auth transition'],
	['CsrfGuardAvailabilityProbe.php', 'deployed', 1, 'FATAL: CSRF protection is unavailable'],
	['CsrfGuardAvailabilityProbe.php', 'installer', 0, 'enabled:false'],
	['CsrfGuardAvailabilityProbe.php', 'session', 0, 'valid:true'],
	['CsrfGuardAvailabilityProbe.php', 'started', 0, 'valid:true'],
];

$coverageFile  = getenv('CACTI_COVERAGE_FILE');
$coverageParts = [];
$environment   = null;

if ($coverageFile !== false && $coverageFile !== '') {
	$environment                = getenv();
	$environment['XDEBUG_MODE'] = 'coverage';
}

foreach ($scenarios as $index => [$probe, $mode, $exitCode, $marker]) {
	if ($environment !== null) {
		$coverageParts[]                    = $coverageFile . '.' . $index;
		$environment['CACTI_COVERAGE_FILE'] = $coverageFile . '.' . $index;
	}
	$process = proc_open(array_merge([PHP_BINARY], $arguments, [$fixtures . '/' . $probe, $mode]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
	$output  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	if (proc_close($process) !== $exitCode || !str_contains($output, $marker)) {
		throw new RuntimeException($probe . ' ' . $mode . ': ' . $output);
	}
}

if ($environment !== null) {
	$merged = [];

	foreach ($coverageParts as $part) {
		foreach (json_decode((string) file_get_contents($part), true, 512, JSON_THROW_ON_ERROR) as $file => $entry) {
			$merged[$file]['functions'] = array_merge($merged[$file]['functions'] ?? [], $entry['functions'] ?? []);

			foreach ($entry['lines'] as $line => $hits) {
				$merged[$file]['lines'][$line] = max($hits, $merged[$file]['lines'][$line] ?? -2);
			}
		}
		unlink($part);
	}
	file_put_contents($coverageFile, json_encode($merged, JSON_THROW_ON_ERROR));
}
print "PASS: native CSRF guard scenarios\n";
