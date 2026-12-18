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

/*
 * Runs the unchanged block of an aggregate or graph page that lists the
 * Data Query fields a title or prefix can use, with the Data Query read
 * answered by the scenario, and prints the list it built. A warning stops
 * the block.
 */

namespace CactiDataQueryHelperStringFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
$root = dirname(__DIR__, 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

if (!in_array($scenario['file'], array('aggregate_templates.php', 'aggregate_graphs.php', 'graphs.php'), true)) {
	throw new \RuntimeException('Not a page that lists Data Query fields: ' . $scenario['file']);
}

function get_data_query_array($snmp_query_id) {
	return $GLOBALS['scenario']['data_query'];
}

set_error_handler(function ($severity, $message, $file, $line) {
	throw new \ErrorException($message, 0, $severity, $file, $line);
});

$result = array('error' => null, 'helper_string' => null);

try {
	$vars = \cacti_fixture_source_block($root . '/' . $scenario['file'], __NAMESPACE__, '/^((\t+)if \(\$data_query > 0\) \{\n.*?\n\2\})/ms', array('data_query' => 5, 'helper_string' => '|host_description|'));

	$result['helper_string'] = $vars['helper_string'];
} catch (\Throwable $e) {
	$result['error'] = get_class($e) . ': ' . $e->getMessage();
}

print json_encode($result, JSON_THROW_ON_ERROR);
