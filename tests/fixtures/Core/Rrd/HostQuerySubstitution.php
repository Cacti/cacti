<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function substitute_host_data(string $text, string $left, string $right, int $host_id) : string {
	return str_replace('|host_description|', 'router', $text);
}

function substitute_data_input_data(string $text, array $graph, int $local_data_id) : string {
	return str_replace('|input_name|', 'input', $text);
}

function substitute_poller_data(string $text, array $graph, int $local_data_id) : string {
	return str_replace('|poller_name|', 'poller', $text);
}

function substitute_site_data(string $text, array $graph, int $local_data_id) : string {
	return str_replace('|site_name|', 'site', $text);
}

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrd_substitute_host_query_data', '');

$verdict = [];

foreach (['|input_name|', '|host_description| |input_name| |poller_name| |site_name|', '|host_description| |stream_x|', 'plain'] as $text) {
	$verdict[] = rrd_substitute_host_query_data($text, ['host_id' => 1], ['local_data_id' => 1]);
}

$verdict[] = rrd_substitute_host_query_data('|host_description| |input_name|', ['host_id' => 1], []);

print json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";
