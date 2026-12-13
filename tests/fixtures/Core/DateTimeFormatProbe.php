<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Builds the log date format for unsaved, saved and invalid date settings and
 * prints each format as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require_once $root . '/include/global_constants.php';

function read_config_option($name) {
	return $GLOBALS['probe_settings'][$name] ?? null;
}

cacti_fixture_source_function($root . '/lib/functions.php', 'date_time_format', '');

$cases = array(
	'unsaved'      => array(),
	'empty'        => array('default_date_format' => '', 'default_datechar' => ''),
	'month_first'  => array('default_date_format' => (string) GD_MO_D_Y, 'default_datechar' => (string) GDC_SLASH),
	'day_dot'      => array('default_date_format' => (string) GD_D_MO_Y, 'default_datechar' => (string) GDC_DOT),
	'bad_char'     => array('default_date_format' => (string) GD_Y_MO_D, 'default_datechar' => '9'),
);

$result = array();

foreach ($cases as $case => $settings) {
	$GLOBALS['probe_settings'] = $settings;
	$result[$case]             = date_time_format();
}

print json_encode($result);
