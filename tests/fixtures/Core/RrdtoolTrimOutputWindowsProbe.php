<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | Licensed under the GNU General Public License, version 2 or later.     |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the Windows branch of rrdtool_trim_output() in its own process, since
 * CACTI_SERVER_OS is a constant that cannot change inside the test run.
 */

define('CACTI_SERVER_OS', 'win32');

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/rrd.php', 'rrdtool_trim_output', '');

$results = [];

foreach (['value 1.5e+0K', 'PNG data ending KO', 'plain'] as $data) {
	foreach (["\nOK\n", "\r\nOK \r\n", ''] as $status) {
		$output = $data . $status;

		rrdtool_trim_output($output);

		$results[] = [$data, $status, $output];
	}
}

print json_encode($results, JSON_THROW_ON_ERROR);
