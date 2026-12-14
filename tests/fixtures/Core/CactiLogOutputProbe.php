<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CactiLogOutputProbe;

/*
 * Changed-line coverage probe for the standard-output branch of cacti_log().
 * The function is loaded unchanged with its configuration and filesystem
 * boundaries stubbed.  Run from the command line it must print the message;
 * served by the built-in web server (also a non-CLI SAPI, with
 * register_argc_argv enabled) it must not.
 */

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function get_selective_log_level() {
	return -1;
}
function read_config_option($name) {
	return '';
}
function cacti_system_zone_set() {
}
function cacti_browser_zone_set() {
}
function cacti_log_file() {
	return '/dev/null';
}
function clean_up_lines($string) {
	return $string;
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'cacti_log', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'cacti_log_write', __NAMESPACE__);

if (PHP_SAPI === 'cli') {
	ob_start();
	cacti_log('probe-line', true, 'PROBE');
	cacti_log('quiet-line', false, 'PROBE');
	// An empty message must leave the recursion depth as found, so a later line still logs
	cacti_log('', true, 'PROBE');
	cacti_log('   ', true, 'PROBE');
	cacti_log('after-empty-line', true, 'PROBE');
	$printed = ob_get_clean();

	if (!str_contains($printed, 'PROBE after-empty-line') || str_contains($printed, 'Recursion Loop')) {
		throw new \RuntimeException('cacti_log() did not log after an empty message');
	}

	if (!str_contains($printed, 'PROBE probe-line') || str_contains($printed, 'quiet-line')) {
		throw new \RuntimeException('cacti_log() did not print exactly the requested line under the CLI');
	}

	print json_encode(['passed' => 1], JSON_THROW_ON_ERROR) . "\n";

	return;
}

// Router script for the built-in web server.
cacti_log('probe-line', true, 'PROBE');
print 'done';
