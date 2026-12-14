<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Checks one set of spike removal settings and prints the errors as JSON. */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return __($text, ...$args);
}

function read_config_option($name, $force = false) {
	return array('spikekill_method' => 'stddev', 'spikekill_number' => 5, 'spikekill_deviations' => 10, 'spikekill_percent' => 1000, 'spikekill_outliers' => 5, 'spikekill_avgnan' => 'last')[$name];
}

function read_user_setting($name, $default = '', $force = false) {
	return $default;
}

function get_execution_user() {
	return 'user';
}

cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', '');
cacti_fixture_source_function($root . '/include/global_languages.php', 'number_format_i18n', '');
require_once $root . '/lib/spikekill.php';

$cacti_locale  = 'en';
$cacti_country = 'US';
$settings      = json_decode($argv[1], true) + array('method' => 'stddev', 'start' => '', 'end' => '', 'outliers' => '', 'number' => '');
$file          = tempnam(sys_get_temp_dir(), 'spikekill-');
$spiker        = new spikekill($file, $settings['method'], '', '', $settings['start'], $settings['end'], $settings['outliers'], '', $settings['number']);

$spiker->html = false;

(new ReflectionMethod(spikekill::class, 'initialize_spikekill'))->invoke($spiker);

unlink($file);

print json_encode(explode("\n", $spiker->get_errors()));
