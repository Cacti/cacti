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

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

define('CACTI_WEB', true);
$root = dirname(__DIR__, 3);
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/functions.php';
require_once $root . '/lib/rrd.php';

// Simulate a signed-in request with no saved site settings in the database.
$settings['general'] = [
	'default_date_format'     => ['default' => '2'],
	'default_datechar'        => ['default' => '2'],
	'client_timezone_support' => ['default' => '1'],
];
$_SESSION[SESS_USER_ID]   = 1;
$_SESSION[OPTIONS_USER]   = ['default_date_format' => '0', 'default_datechar' => '0', 'client_timezone_support' => '1'];
$_SESSION[SESS_PHP_TZ]    = 'UTC';
$_COOKIE['CactiTimeZone'] = '345';

$state  = [date_default_timezone_get(), getenv('TZ')];
$range  = ['graph_start' => 1709168523, 'graph_end' => 1709172123];
$legend = rrdtool_function_format_graph_date($range);

if (!str_contains($legend, 'From 02-29-2024 06\:47\:03 To 02-29-2024 07\:47\:03') || $state !== [date_default_timezone_get(), getenv('TZ')]) {
	throw new RuntimeException('Graph times must follow the viewer and leave both timezones unchanged.');
}

if (cacti_datetime(1709168523, user: false) !== '29.02.2024 01:02:03' || cacti_datetime(1709168523, 'UTC') !== '02-29-2024 01:02:03') {
	throw new RuntimeException('Site and explicit timezone overrides must ignore the cookie.');
}

foreach (['-210' => '21:32:03', '0' => '01:02:03', 'invalid' => '01:02:03', '841' => '01:02:03'] as $offset => $expected) {
	$_COOKIE['CactiTimeZone'] = (string) $offset;

	if (cacti_time(1709168523) !== $expected) {
		throw new RuntimeException('Incorrect time for browser offset ' . $offset);
	}
}
