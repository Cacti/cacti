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
