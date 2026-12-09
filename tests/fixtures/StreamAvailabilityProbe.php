<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/include/global_constants.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

function __($text) {
	return $text;
}

/*
 * A Device's Stream Availability combines its own check with whether its
 * Stream data arrives.  The checked-in host_stream_availability() runs on its
 * own, so the cases need no database.
 */
cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/functions.php', 'host_stream_availability', '');

$cases = array();

foreach (json_decode($argv[1], true) as $name => $case) {
	list($status, $error) = host_stream_availability(constant($case[0]), $case[1]);

	$cases[$name] = array($status == HOST_UP ? 'up' : 'down', $error != '');
}

print json_encode($cases, JSON_THROW_ON_ERROR);