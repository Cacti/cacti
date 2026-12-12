<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Prepended to Pest and to every PHP process it starts by
// tests/tools/run_rate_limiter_coverage.sh, so that the line coverage of
// lib/RateLimiter and of the sign-in throttling in lib/auth.php from each
// process reaches the changed-line gates.
if (PHP_SAPI === 'cli' && getenv('CACTI_RATELIMIT_COVERAGE')) {
	xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [dirname(__DIR__, 3) . '/lib/RateLimiter/', dirname(__DIR__, 3) . '/lib/auth.php']);
	$directory = getenv('CACTI_RATELIMIT_NATIVE_COVERAGE');

	if ($directory !== false && $directory !== '') {
		putenv('CACTI_COVERAGE_FILE=' . $directory . '/process-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.json');
	}

	require dirname(__DIR__) . '/FixtureCoverage.php';
}
