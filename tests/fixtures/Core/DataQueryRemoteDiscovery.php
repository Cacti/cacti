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
/*
 * Child process for DataQueryReindexTest: runs a Script data query as an
 * online remote data collector, so run_data_query() answers the main poller.
 * Modes: 'empty' (the index script cleanly returns nothing), 'complete', and
 * 'session' (complete, answered from a web session debug log). Prints the
 * response line, then a line with the function result and whether the session
 * debug log is still set.
 */

namespace Cacti\Test\DataQuery;

putenv('CACTI_COVERAGE_FILE');

define(__NAMESPACE__ . '\POLLER_ID', 2);
define(__NAMESPACE__ . '\CACTI_CONNECTION', 'online');

require dirname(__DIR__, 2) . '/Helpers/DataQueryHarness.php';

$mode = $argv[1] ?? 'empty';

reset_fixture();

sql('UPDATE host SET poller_id=2');

if ($mode === 'empty') {
	$GLOBALS['script']['index'] = [];
} elseif ($mode === 'session') {
	$_SESSION = ['debug_log' => ['data_query' => 'fixture log']];
}

ob_start();
$result = run_data_query(1, 1);
$output = (string) ob_get_clean();

print trim($output) . "\n";
print json_encode(['result' => $result, 'session' => isset($_SESSION['debug_log'])], JSON_THROW_ON_ERROR) . "\n";
