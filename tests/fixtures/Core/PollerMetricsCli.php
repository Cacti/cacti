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
*/

/*
 * Run cli/poller_metrics.php against a small in-memory database.
 *
 *   php PollerMetricsCli.php --poller-id=2 --format=json
 *
 * The script runs at its own line numbers, so Xdebug credits them to the
 * checked-in file. Only three things are replaced: cli_check.php (it opens the
 * database), the already loaded library, and the collection call, which gets
 * the in-memory connection. The script's options, output and exit status are
 * its own.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';

define('CACTI_PATH_LIBRARY', $root . '/lib');

// The three queries of poller_metrics_collect(), run on the connection it is given.
function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true, mixed $conn = false) : array|false {
	$statement = $conn->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_assoc(string $sql, bool $log = true, mixed $conn = false) : array|false {
	return db_fetch_assoc_prepared($sql, [], $log, $conn);
}

function db_fetch_cell(string $sql, string $col = '', bool $log = true, mixed $conn = false) : mixed {
	return $conn->query($sql)->fetchColumn();
}

function poller_metrics_fixture_db() : FakeMySQLPDO {
	$conn = new FakeMySQLPDO();

	$conn->exec('CREATE TABLE poller (id INTEGER PRIMARY KEY, disabled TEXT, name TEXT, status INTEGER, total_time REAL, avg_time REAL, max_time REAL, total_polls INTEGER)');
	$conn->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, poller_id INTEGER, disabled TEXT, status INTEGER)');
	$conn->exec('CREATE TABLE poller_output (local_data_id INTEGER, rrd_name TEXT)');
	$conn->exec("ATTACH DATABASE ':memory:' AS information_schema");
	$conn->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, TABLE_ROWS INTEGER)');
	$conn->exec("INSERT INTO poller VALUES (1, '', 'Main Poller', 2, 12.5, 11.2, 24.0, 100), (2, '', 'West', 2, 4.25, 4.0, 6.5, 50)");
	$conn->exec("INSERT INTO host VALUES (10, 1, '', 3), (11, 1, '', 1), (20, 2, '', 3)");
	$conn->exec("INSERT INTO poller_output VALUES (1, 'traffic_in')");
	$conn->exec("INSERT INTO information_schema.TABLES VALUES ('cacti', 'poller_output_boost', 7)");

	return $conn;
}

$script = $root . '/cli/poller_metrics.php';
$swap   = [];

foreach (file($script, FILE_IGNORE_NEW_LINES) as $number => $line) {
	// cli_check.php would load global.php and open the database
	if (str_contains($line, "include/cli_check.php'")) {
		$swap[$number + 1] = '$no_http_headers = true;';
	}

	// the library is already loaded
	if (str_contains($line, "CACTI_PATH_LIBRARY . '/poller_metrics.php'")) {
		$swap[$number + 1] = '$loaded = true;';
	}

	// the script reads the live database through the default connection
	if (str_contains($line, 'poller_metrics_collect($pollerId)')) {
		$swap[$number + 1] = str_replace('poller_metrics_collect($pollerId)', 'poller_metrics_collect($pollerId, poller_metrics_fixture_db(), 1)', $line);
	}

	// a copy of the script has no include/ beside it
	if (str_contains($line, "__DIR__ . '/../include/cacti_version'")) {
		$swap[$number + 1] = str_replace("__DIR__ . '/../include/cacti_version'", var_export($root . '/include/cacti_version', true), $line);
	}
}

if (count($swap) !== 4) {
	throw new RuntimeException('cli/poller_metrics.php no longer has the lines this fixture replaces');
}

require_once $root . '/lib/poller_metrics.php';

// The script can exit() before cacti_fixture_map_require()
// can remove its copy. Coverage is recorded by earlier shutdown functions, so remove it last.
register_shutdown_function(static function () : void {
	foreach (array_keys($GLOBALS['cacti_fixture_source_map'] ?? []) as $temporary) {
		if (is_file($temporary)) {
			unlink($temporary);
		}
	}
});

cacti_fixture_map_require($script, $swap);
