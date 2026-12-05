<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Changed-line evidence for lib/HtmlSanitizer from its Pest suites: record only
// that directory, so the run is not slowed by instrumenting Pest and PHPUnit.
if (PHP_SAPI === 'cli' && getenv('CACTI_COVERAGE_FILE')) {
	xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [dirname(__DIR__, 2) . '/lib/HtmlSanitizer/']);
	require __DIR__ . '/FixtureCoverage.php';
}
