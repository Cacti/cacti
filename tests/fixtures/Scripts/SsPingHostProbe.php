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

/* Runs the checked-in ss_ping_host() of scripts/ss_ping.php for the hosts in
 * the JSON argument and prints what it pings, or null for a rejected host. */

namespace Cacti\Test\SsPingHost;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/scripts/ss_ping.php', 'ss_ping_host', __NAMESPACE__);

$result = array();

foreach (json_decode($argv[1], true) as $host) {
	$result[$host] = ss_ping_host($host);
}

print json_encode($result, JSON_THROW_ON_ERROR);
