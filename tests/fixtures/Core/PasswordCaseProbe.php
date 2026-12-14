<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Prints the password rule's answer for each password, as JSON.
 *
 * argv: JSON list of passwords.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function read_config_option(string $name) : string {
	return ['secpass_minlen' => '8', 'secpass_reqmixcase' => 'on'][$name] ?? '';
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

$root = dirname(__DIR__, 3);

cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_strtolower', '');
cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_strtoupper', '');
cacti_fixture_source_function($root . '/lib/auth.php', 'secpass_check_pass', '');

print json_encode(array_map('secpass_check_pass', json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
